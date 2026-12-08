<?php

declare(strict_types=1);

namespace App\Modules\FieldOps;

use App\Modules\Listings\ListingRepository;
use App\Shared\Audit\AuditActor;
use App\Shared\Audit\AuditLogger;
use App\Shared\Lookups\LookupService;
use App\Shared\Lookups\LookupTable;
use App\Shared\Notifications\ButtonPayload;
use App\Shared\Notifications\InboundRouter;
use App\Shared\Notifications\PayloadRouter;
use App\Shared\Support\Clock;
use App\Shared\Support\Phone;
use App\Shared\Support\Time;
use PDO;

/**
 * The caretaker's answer to the consent SMS (design §10 flow A). A bare YES to
 * the phone's newest open ask grants consent, writes the `consents` row and the
 * listing goes live with the Field verified badge. NO declines it. Anything
 * else is not ours — the next router gets a turn.
 *
 * On WhatsApp the consent message has Yes/No buttons (payload kind "c", the onboarding id):
 * a tap answers that onboarding exactly, if it is still waiting and was sent to this phone.
 * The consent row records the channel the answer came on.
 */
final class FieldInboundRouter implements InboundRouter, PayloadRouter
{
    private const YES = ['YES', 'Y', 'NDIO', 'NDIYO', 'NIDO'];
    private const NO = ['NO', 'LAA', 'HAPANA', 'N'];

    public function __construct(
        private readonly OnboardingRepository $onboardings,
        private readonly ListingRepository $listings,
        private readonly LookupService $lookups,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
        private readonly PDO $db,
    ) {
    }

    public function route(int $inboundId, Phone $from, string $text): bool
    {
        $word = explode(' ', trim($text))[0];
        $isYes = in_array($word, self::YES, true);
        $isNo = in_array($word, self::NO, true);
        if (!$isYes && !$isNo) {
            return false;
        }

        $onboarding = $this->onboardings->latestAwaitingForPhone($from->e164());
        if ($onboarding === null) {
            return false;
        }
        $this->decide($onboarding, $inboundId, $from, $isYes);

        return true;
    }

    public function kind(): string
    {
        return ButtonPayload::CONSENT;
    }

    public function routePayload(int $inboundId, Phone $from, int $id, string $answer): bool
    {
        $onboarding = $this->onboardings->find($id);
        if ($onboarding === null || $onboarding->phoneE164 !== $from->e164() || !in_array($answer, ['y', 'n'], true)) {
            return false;
        }
        if ($onboarding->status === Onboarding::AWAITING) {
            $this->decide($onboarding, $inboundId, $from, $answer === 'y');
        }

        return true; // an old tap on an answered ask: nothing to do, and no help text
    }

    private function decide(Onboarding $onboarding, int $inboundId, Phone $from, bool $yes): void
    {
        $now = $this->clock->now();
        $channel = $this->channelOf($inboundId);
        if (!$yes) {
            $this->onboardings->markDeclined($onboarding->id, $inboundId, $now);
            $this->audit->record('field.declined', 'field_onboarding', (string) $onboarding->id, [
                'phone' => $from->e164(),
            ], AuditActor::system($channel));

            return;
        }

        $this->onboardings->transaction(function () use ($onboarding, $inboundId, $from, $now, $channel): void {
            $consentId = $this->insertConsent($onboarding->caretakerUserId, $channel, $now);
            $this->onboardings->markConsented($onboarding->id, $consentId, $inboundId, $now);
            $this->listings->activateFieldVerified($onboarding->listingId, $now);
            $this->audit->record('field.consented', 'field_onboarding', (string) $onboarding->id, [
                'phone' => $from->e164(),
                'caretaker' => $onboarding->caretakerUserId,
                'listing_id' => $onboarding->listingId,
            ], AuditActor::system($channel));
        });
    }

    /** 'sms' or 'whatsapp': where this answer arrived. */
    private function channelOf(int $inboundId): string
    {
        $stmt = $this->db->prepare('SELECT channel_id FROM inbound_messages WHERE id = :id');
        $stmt->execute(['id' => $inboundId]);
        $id = $stmt->fetchColumn();

        return $id === false ? 'sms' : $this->lookups->code(LookupTable::NOTIFICATION_CHANNELS, (int) $id);
    }

    private function insertConsent(int $userId, string $channel, \DateTimeImmutable $now): int
    {
        $this->db->prepare(
            'INSERT INTO consents (user_id, purpose, channel_id, given_at) VALUES (:user, :purpose, :channel, :at)'
        )->execute([
            'user' => $userId,
            'purpose' => 'listing',
            'channel' => $this->lookups->id(LookupTable::NOTIFICATION_CHANNELS, $channel),
            'at' => Time::toDb($now),
        ]);

        return (int) $this->db->lastInsertId();
    }
}
