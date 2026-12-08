<?php

declare(strict_types=1);

namespace App\Modules\Renewals;

use App\Modules\Accounts\UserRepository;
use App\Modules\Listings\Listing;
use App\Modules\Listings\ListingRepository;
use App\Modules\Reports\ReportRepository;
use App\Shared\Audit\AuditActor;
use App\Shared\Audit\AuditLogger;
use App\Shared\Notifications\NotificationService;
use App\Shared\Notifications\Recipient;
use App\Shared\Support\Clock;
use App\Shared\Support\Phone;
use DateTimeImmutable;

/**
 * The 7-day check (design §10 flow B). On day 6 the caretaker gets one SMS
 * per unit, one open question per phone: the next unit is asked only once the
 * last one is answered (or its window closes). "1"/vacant resets
 * last_verified_at, "2"/taken takes the listing off the map. No reply: the
 * listing drops off on day 7 by itself.
 */
final class RenewalService
{
    public const ANSWERED = 'answered';
    public const ALREADY = 'already_answered';
    public const INACTIVE = 'listing_inactive';
    public const EXPIRED = 'expired';

    public function __construct(
        private readonly RenewalRepository $renewals,
        private readonly ListingRepository $listings,
        private readonly ReportRepository $reports,
        private readonly UserRepository $users,
        private readonly NotificationService $notifications,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
        private readonly string $appUrl,
        private readonly int $askAfterDays = 6,
        private readonly int $giveUpAfterDays = 14,
        private readonly int $openHours = 72,
        private readonly int $linkTtlDays = 7,
    ) {
    }

    /** reminders:send — ask each caretaker with a due unit and nothing open. */
    public function sendDue(int $limit): int
    {
        $now = $this->clock->now();
        [$askBefore, $giveUp, $openSince] = $this->window($now);

        $asked = 0;
        foreach ($this->renewals->dueCaretakers($askBefore, $giveUp, $openSince, $limit) as $caretakerId) {
            if ($this->askNext($caretakerId) !== null) {
                ++$asked;
            }
        }

        return $asked;
    }

    /**
     * Opens a question about this caretaker's oldest due unit, unless one is
     * already open. Returns the renewal id, or null when nothing was asked.
     */
    public function askNext(int $caretakerId): ?int
    {
        $caretaker = $this->users->find($caretakerId);
        if ($caretaker === null || $caretaker->isSuspended()) {
            return null;
        }

        $now = $this->clock->now();
        [$askBefore, $giveUp, $openSince] = $this->window($now);
        $token = self::newToken();

        $renewalId = $this->renewals->transaction(function () use ($caretakerId, $askBefore, $giveUp, $openSince, $token, $now): ?int {
            $this->renewals->lockCaretaker($caretakerId);
            if ($this->renewals->hasOpen($caretakerId, $openSince)) {
                return null;
            }
            $listingId = $this->renewals->nextDueListing($caretakerId, $askBefore, $giveUp);

            return $listingId === null ? null : $this->renewals->create($listingId, self::hash($token), $now);
        });
        if ($renewalId === null) {
            return null;
        }

        // After commit: a rolled-back question must never have an SMS out.
        $renewal = $this->renewals->find($renewalId);
        assert($renewal instanceof Renewal);
        try {
            $outcome = $this->notifications->send(
                Recipient::user($caretakerId, $caretaker->phone),
                // A dispute (M14) asks the same 1/2 question, worded for the renters' reports.
                $renewal->isDispute() ? 'dispute_check' : 'renewal_check',
                // 'ref' names the renewal on the WhatsApp buttons (not in the SMS copy).
                ['unit' => $renewal->unit(), 'link' => $this->appUrl . '/r/' . $token, 'ref' => $renewalId],
            );
        } catch (\InvalidArgumentException $e) {
            // Unsendable copy (e.g. too many SMS parts): never leave a question open that nobody received.
            $this->renewals->delete($renewalId);
            $this->audit->record('renewal.unsendable', 'renewal', (string) $renewalId, [
                'listing' => $renewal->listingPublicId,
                'error' => $e->getMessage(),
            ], AuditActor::system('renewals'));

            return null;
        }

        if ($outcome->reason === 'daily_cap') {
            // Never reached the phone: forget it so a later run asks again.
            $this->renewals->delete($renewalId);
        }
        $this->audit->record('renewal.asked', 'renewal', (string) $renewalId, [
            'listing' => $renewal->listingPublicId,
            'sent' => $outcome->queued(),
            'reason' => $outcome->reason,
        ], AuditActor::system('renewals'));

        return $outcome->reason === 'daily_cap' ? null : $renewalId;
    }

    /** A "1" or "2" from a caretaker's phone. False when no question is open for it. */
    public function answerFromSms(Phone $from, string $answer, int $inboundId): bool
    {
        $renewal = $this->renewals->openForPhone($from->e164(), $this->window($this->clock->now())[2]);
        if ($renewal === null) {
            return false;
        }
        $this->renewals->linkInbound($inboundId, $renewal->id);
        $this->answer($renewal, $answer, 'sms', AuditActor::system('sms'));

        return true;
    }

    /**
     * A tap on the WhatsApp question's "Still vacant" / "Taken" button. The payload named the
     * renewal; it must have been asked of this phone's caretaker, and still be in its window.
     * True when the tap was ours (answered now, or already answered: no help text either way).
     */
    public function answerFromButton(Phone $from, int $renewalId, string $answer, int $inboundId): bool
    {
        $renewal = $this->renewals->find($renewalId);
        if ($renewal === null || !$this->renewals->isForPhone($renewalId, $from->e164())) {
            return false;
        }
        if ($renewal->linkExpired($this->clock->now(), $this->linkTtlDays)) {
            return false; // too old: the help text tells them how to answer
        }
        $this->renewals->linkInbound($inboundId, $renewal->id);
        $this->answer($renewal, $answer, 'whatsapp', AuditActor::system('whatsapp'));

        return true;
    }

    /** The /r/{token} page's POST. */
    public function answerFromLink(Renewal $renewal, string $answer, AuditActor $actor): string
    {
        if ($renewal->linkExpired($this->clock->now(), $this->linkTtlDays)) {
            return self::EXPIRED;
        }

        return $this->answer($renewal, $answer, 'link', $actor);
    }

    /**
     * "Still vacant" / "Taken" pressed on the caretaker's own pages (design §17).
     * Counts exactly like an SMS reply: if a question is out for the unit it is
     * answered (so SMS and web never disagree, and the next unit gets asked);
     * otherwise the listing changes directly. The caller has already checked that
     * the caretaker owns the listing.
     *
     * @return self::ANSWERED|self::INACTIVE
     */
    public function answerFromWeb(Listing $listing, int $caretakerId, string $answer, AuditActor $actor): string
    {
        $listingId = $listing->id;
        if (!in_array($answer, Renewal::ANSWERS, true)) {
            throw new \InvalidArgumentException("Unknown renewal answer '{$answer}'.");
        }

        $open = $this->renewals->openForListing($listingId);
        if ($open !== null) {
            $result = $this->answer($open, $answer, 'web', $actor);
            if ($result === self::ANSWERED || $result === self::INACTIVE) {
                return $result;
            }
            // Answered elsewhere a moment ago: fall through and act on the listing as it is now.
        }

        $now = $this->clock->now();

        return $this->renewals->transaction(function () use ($listing, $listingId, $caretakerId, $answer, $actor, $now): string {
            $status = $this->renewals->lockListingStatus($listingId);
            if ($status !== 'active' && $status !== 'disputed') {
                return self::INACTIVE; // taken, in review, rejected…: pressing again changes nothing
            }
            $vacant = $answer === Renewal::VACANT;
            if ($status === 'disputed') {
                $this->listings->settleDispute($listingId, $vacant, $caretakerId, $now);
            } elseif ($vacant) {
                $this->listings->markVerified($listingId, $now);
            } else {
                $this->listings->setStatus($listingId, 'taken', $caretakerId, $now);
            }
            if ($status === 'disputed' || !$vacant) {
                $this->reports->resolveOpen($listingId, 'taken', $caretakerId, $now);
            }
            $this->audit->record($vacant ? 'listing.confirmed' : 'listing.taken', 'listing', $listing->publicId, [
                'channel' => 'web',
                'dispute' => $status === 'disputed',
            ], $actor);

            return self::ANSWERED;
        });
    }

    public function findByToken(string $token): ?Renewal
    {
        return $this->renewals->findByTokenHash(self::hash($token));
    }

    public function linkExpired(Renewal $renewal): bool
    {
        return $renewal->linkExpired($this->clock->now(), $this->linkTtlDays);
    }

    /** First answer wins; the listing changes only while it is still active or disputed. */
    private function answer(Renewal $renewal, string $answer, string $channel, AuditActor $actor): string
    {
        if (!in_array($answer, Renewal::ANSWERS, true)) {
            throw new \InvalidArgumentException("Unknown renewal answer '{$answer}'.");
        }
        $now = $this->clock->now();

        $result = $this->renewals->transaction(function () use ($renewal, $answer, $channel, $actor, $now): string {
            $this->renewals->lockForAnswer($renewal->id, $renewal->listingId);
            $fresh = $this->renewals->find($renewal->id);
            if ($fresh === null || $fresh->isAnswered()) {
                return self::ALREADY;
            }
            if (!$fresh->listingIsOpen()) {
                return self::INACTIVE;
            }
            if (!$this->renewals->markAnswered($fresh->id, $answer, $channel, $now)) {
                return self::ALREADY;
            }

            if ($fresh->isDispute()) {
                $this->listings->settleDispute($fresh->listingId, $answer === Renewal::VACANT, $fresh->caretakerUserId, $now);
            } elseif ($answer === Renewal::VACANT) {
                $this->listings->markVerified($fresh->listingId, $now);
            } else {
                $this->listings->setStatus($fresh->listingId, 'taken', (int) $fresh->caretakerUserId, $now);
            }
            // The renters' "taken" reports are answered: by the dispute, or by the caretaker agreeing.
            if ($fresh->isDispute() || $answer === Renewal::TAKEN) {
                $this->reports->resolveOpen($fresh->listingId, 'taken', $fresh->caretakerUserId, $now);
            }
            $this->audit->record('renewal.answered', 'renewal', (string) $fresh->id, [
                'listing' => $fresh->listingPublicId,
                'answer' => $answer,
                'channel' => $channel,
                'dispute' => $fresh->isDispute(),
            ], $actor);

            return self::ANSWERED;
        });

        // One open question per phone: answering frees the slot for the next unit.
        if ($result === self::ANSWERED && $renewal->caretakerUserId !== null) {
            $this->askNext($renewal->caretakerUserId);
        }

        return $result;
    }

    /** @return array{DateTimeImmutable, DateTimeImmutable, DateTimeImmutable} ask-before, give-up, open-since */
    private function window(DateTimeImmutable $now): array
    {
        return [
            $now->modify("-{$this->askAfterDays} days"),
            $now->modify("-{$this->giveUpAfterDays} days"),
            $now->modify("-{$this->openHours} hours"),
        ];
    }

    /** 256 random bits, base64url: 43 characters, the /r/{token} route's pattern. */
    private static function newToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
