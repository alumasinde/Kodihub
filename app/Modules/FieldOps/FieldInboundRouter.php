<?php

declare(strict_types=1);

namespace App\Modules\FieldOps;

use App\Modules\Listings\ListingRepository;
use App\Shared\Audit\AuditActor;
use App\Shared\Audit\AuditLogger;
use App\Shared\Lookups\LookupService;
use App\Shared\Lookups\LookupTable;
use App\Shared\Notifications\InboundRouter;
use App\Shared\Support\Clock;
use App\Shared\Support\Phone;
use App\Shared\Support\Time;
use PDO;

/**
 * The caretaker's answer to the consent SMS (design §10 flow A). A bare YES to
 * the phone's newest open ask grants consent, writes the `consents` row and the
 * listing goes live with the Field verified badge. NO declines it. Anything
 * else is not ours — the next router gets a turn.
 */
final class FieldInboundRouter implements InboundRouter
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

        $now = $this->clock->now();
        if ($isNo) {
            $this->onboardings->markDeclined($onboarding->id, $inboundId, $now);
            $this->audit->record('field.declined', 'field_onboarding', (string) $onboarding->id, [
                'phone' => $from->e164(),
            ], AuditActor::system('sms'));

            return true;
        }

        $this->onboardings->transaction(function () use ($onboarding, $inboundId, $from, $now): void {
            $consentId = $this->insertConsent($onboarding->caretakerUserId, $now);
            $this->onboardings->markConsented($onboarding->id, $consentId, $inboundId, $now);
            $this->listings->activateFieldVerified($onboarding->listingId, $now);
            $this->audit->record('field.consented', 'field_onboarding', (string) $onboarding->id, [
                'phone' => $from->e164(),
                'caretaker' => $onboarding->caretakerUserId,
                'listing_id' => $onboarding->listingId,
            ], AuditActor::system('sms'));
        });

        return true;
    }

    private function insertConsent(int $userId, \DateTimeImmutable $now): int
    {
        $this->db->prepare(
            'INSERT INTO consents (user_id, purpose, channel_id, given_at) VALUES (:user, :purpose, :channel, :at)'
        )->execute([
            'user' => $userId,
            'purpose' => 'listing',
            'channel' => $this->lookups->id(LookupTable::NOTIFICATION_CHANNELS, 'sms'),
            'at' => Time::toDb($now),
        ]);

        return (int) $this->db->lastInsertId();
    }
}
