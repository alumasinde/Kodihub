<?php

declare(strict_types=1);

namespace App\Modules\Moderation;

use App\Core\Http\HttpException;
use App\Modules\Accounts\User;
use App\Modules\Accounts\UserRepository;
use App\Modules\Listings\ListingRepository;
use App\Shared\Audit\AuditActor;
use App\Shared\Audit\AuditLogger;
use App\Shared\Notifications\NotificationService;
use App\Shared\Notifications\Recipient;
use App\Shared\Support\Clock;
use App\Shared\Support\Phone;

/**
 * The probation queue (design §8 anti-fraud #1 and #5): a moderator approves a
 * pending_review listing (goes live, poster earns trust) or rejects it (poster
 * loses trust; burning the last of it suspends the account and alerts staff).
 */
final class ModerationService
{
    public const APPROVE = 'approve';
    public const REJECT = 'reject';

    /** Earned trust never grows past this — a buffer, not armour (design §8 #5). */
    public const TRUST_CAP = 10;
    /** A rejection that lands the poster at this score suspends the account. */
    public const SUSPEND_AT = 0;
    /** The only status a review may touch. */
    private const REVIEWABLE = 'pending_review';

    public function __construct(
        private readonly ModerationRepository $flags,
        private readonly ListingRepository $listings,
        private readonly UserRepository $users,
        private readonly NotificationService $notifications,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * Approve or reject one pending_review listing (design §8 #1).
     *
     * @return 'approved'|'rejected'
     */
    public function review(User $moderator, string $listingPublicId, string $decision, ?string $note, AuditActor $actor): string
    {
        if (!in_array($decision, [self::APPROVE, self::REJECT], true)) {
            throw HttpException::badRequest('Unknown decision.');
        }
        $note = self::cleanNote($note);
        $now = $this->clock->now();

        /** @var array{poster: ?User, unit: string, suspended: bool} $result */
        $result = $this->flags->transaction(function () use ($moderator, $listingPublicId, $decision, $note, $actor, $now): array {
            $state = $this->flags->lockForReview($listingPublicId);
            if ($state === null || $state['status'] !== self::REVIEWABLE) {
                throw HttpException::notFound();
            }
            $listing = $this->listings->findByPublicId($listingPublicId);
            $unit = $listing !== null ? $listing->categoryLabel . ' at ' . $listing->buildingName : 'listing';

            $this->flags->resolveFlags($state['id'], $moderator->id, $now);

            if ($decision === self::APPROVE) {
                $this->listings->setStatus($state['id'], 'active', $moderator->id, $now);
                $this->listings->markVerified($state['id'], $now);
                if ($state['posted_by'] !== null) {
                    $this->users->raiseTrust($state['posted_by'], 1, self::TRUST_CAP, $now);
                    $this->audit->record('user.trust_raised', 'user', (string) $state['posted_by'], [
                        'by' => 1, 'why' => 'approved_listing', 'listing' => $listingPublicId,
                    ], $actor);
                }
                $this->audit->record('listing.approved', 'listing', $listingPublicId, [], $actor);

                return ['poster' => null, 'unit' => $unit, 'suspended' => false];
            }

            $this->listings->setStatus($state['id'], 'rejected', $moderator->id, $now);
            $this->audit->record('listing.rejected', 'listing', $listingPublicId, ['note' => $note], $actor);

            $poster = $state['posted_by'] !== null ? $this->users->find($state['posted_by']) : null;
            $suspended = false;
            if ($poster !== null) {
                $this->users->lowerTrust($poster->id, 1, $now);
                $this->audit->record('user.trust_lowered', 'user', (string) $poster->id, [
                    'by' => 1, 'why' => 'rejected_listing', 'listing' => $listingPublicId,
                ], $actor);

                // §8 #5: no trust left to lose — the account is suspended and staff are told.
                if (max(0, $poster->trustScore - 1) <= self::SUSPEND_AT && $poster->suspendedAt === null) {
                    $this->users->suspend($poster->id, $moderator->id, $now);
                    $this->audit->record('user.suspended', 'user', (string) $poster->id, [
                        'why' => 'trust_floor', 'listing' => $listingPublicId,
                    ], $actor);
                    $suspended = true;
                }
            }

            return ['poster' => $poster, 'unit' => $unit, 'suspended' => $suspended];
        });

        // After commit — a rolled-back review must never have an SMS out.
        if ($decision === self::REJECT && $result['poster'] !== null) {
            $this->notifications->send(
                Recipient::user($result['poster']->id, $result['poster']->phone),
                'listing_rejected',
                ['unit' => $result['unit'], 'reason' => $note !== null ? ': ' . mb_substr($note, 0, 80) : ''],
            );
        }
        if ($result['suspended'] && $result['poster'] !== null) {
            foreach ($this->users->staffWithPermission('listing.moderate') as $staff) {
                if ($staff['id'] === $result['poster']->id || $staff['id'] === $moderator->id) {
                    continue;
                }
                $phone = Phone::tryParse($staff['phone']);
                if ($phone === null) {
                    continue;
                }
                $this->notifications->send(Recipient::user($staff['id'], $phone), 'moderation_alert', [
                    'name' => $result['poster']->fullName(),
                    'phone' => $result['poster']->phone->e164(),
                ]);
            }
        }

        return $decision === self::APPROVE ? 'approved' : 'rejected';
    }

    /** Moderator free text: no control characters, single spaces, 500 chars. */
    private static function cleanNote(?string $note): ?string
    {
        if ($note === null) {
            return null;
        }
        $note = (string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $note);
        $note = trim((string) preg_replace('/\s+/u', ' ', $note));

        return $note === '' ? null : mb_substr($note, 0, 500);
    }
}
