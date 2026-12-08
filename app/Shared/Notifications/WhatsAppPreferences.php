<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

use App\Shared\Lookups\LookupService;
use App\Shared\Lookups\LookupTable;
use App\Shared\Support\Time;
use Closure;
use DateTimeImmutable;
use PDO;

/**
 * contact_preferences, WhatsApp side (design §18). WhatsApp is used only for an
 * account that chose it (opt-in time recorded) and whose number has not failed
 * `unreachableAfter` times in a row within the last `unreachableFor` seconds.
 */
final class WhatsAppPreferences
{
    /** @param PDO|Closure(): PDO $db */
    public function __construct(
        private PDO|Closure $db,
        private readonly LookupService $lookups,
        private readonly int $unreachableAfter = 3,
        private readonly int $unreachableFor = 2592000,
    ) {
    }

    public function wantsWhatsApp(int $userId, DateTimeImmutable $now): bool
    {
        $stmt = $this->db()->prepare(
            'SELECT whatsapp_unreachable_at FROM contact_preferences
             WHERE user_id = :user AND preferred_channel_id = :channel AND whatsapp_opt_in_at IS NOT NULL'
        );
        $stmt->execute(['user' => $userId, 'channel' => $this->whatsappId()]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return false;
        }
        $unreachable = $row['whatsapp_unreachable_at'];

        return $unreachable === null
            || Time::fromDb((string) $unreachable) < $now->modify("-{$this->unreachableFor} seconds");
    }

    /** The person chose WhatsApp: record when (the opt-in) and clear any past failures. */
    public function optIn(int $userId, DateTimeImmutable $now): void
    {
        $this->db()->prepare(
            'INSERT INTO contact_preferences (user_id, preferred_channel_id, whatsapp_opt_in_at, whatsapp_failures, whatsapp_unreachable_at, updated_at)
             VALUES (:user, :channel, :now, 0, NULL, :now2)
             ON DUPLICATE KEY UPDATE preferred_channel_id = VALUES(preferred_channel_id), whatsapp_opt_in_at = VALUES(whatsapp_opt_in_at),
                 whatsapp_failures = 0, whatsapp_unreachable_at = NULL, updated_at = VALUES(updated_at)'
        )->execute(['user' => $userId, 'channel' => $this->whatsappId(), 'now' => Time::toDb($now), 'now2' => Time::toDb($now)]);
    }

    /** Back to SMS. The opt-in time is cleared too: coming back needs a new choice. */
    public function optOut(int $userId, DateTimeImmutable $now): void
    {
        $this->db()->prepare(
            'UPDATE contact_preferences SET preferred_channel_id = :sms, whatsapp_opt_in_at = NULL, updated_at = :now WHERE user_id = :user'
        )->execute(['sms' => $this->lookups->id(LookupTable::NOTIFICATION_CHANNELS, 'sms'), 'now' => Time::toDb($now), 'user' => $userId]);
    }

    /** STOP on WhatsApp: whoever has an account on this phone goes back to SMS. */
    public function optOutByPhone(string $phoneE164, DateTimeImmutable $now): int
    {
        $stmt = $this->db()->prepare(
            'UPDATE contact_preferences cp JOIN users u ON u.id = cp.user_id
             SET cp.preferred_channel_id = :sms, cp.whatsapp_opt_in_at = NULL, cp.updated_at = :now
             WHERE u.phone_e164 = :phone AND cp.whatsapp_opt_in_at IS NOT NULL'
        );
        $stmt->execute(['sms' => $this->lookups->id(LookupTable::NOTIFICATION_CHANNELS, 'sms'), 'now' => Time::toDb($now), 'phone' => $phoneE164]);

        return $stmt->rowCount();
    }

    /**
     * For the account page: what the person chose, and whether WhatsApp is failing for them.
     *
     * @return array{channel: string, unreachable: bool}
     */
    public function status(int $userId, DateTimeImmutable $now): array
    {
        $stmt = $this->db()->prepare(
            'SELECT preferred_channel_id, whatsapp_opt_in_at, whatsapp_unreachable_at FROM contact_preferences WHERE user_id = :user'
        );
        $stmt->execute(['user' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || $row['whatsapp_opt_in_at'] === null || (int) $row['preferred_channel_id'] !== $this->whatsappId()) {
            return ['channel' => 'sms', 'unreachable' => false];
        }

        return ['channel' => 'whatsapp', 'unreachable' => !$this->wantsWhatsApp($userId, $now)];
    }

    /** One more failed WhatsApp send in a row; the last of `unreachableAfter` marks the number unreachable. */
    public function recordFailure(int $userId, DateTimeImmutable $now): void
    {
        $this->db()->prepare(
            'UPDATE contact_preferences
             SET whatsapp_unreachable_at = CASE WHEN whatsapp_failures + 1 >= :limit THEN :now ELSE whatsapp_unreachable_at END,
                 whatsapp_failures = LEAST(whatsapp_failures + 1, 255)
             WHERE user_id = :user'
            // MySQL applies assignments left to right: the mark reads the count before it is raised.
        )->execute(['limit' => $this->unreachableAfter, 'now' => Time::toDb($now), 'user' => $userId]);
    }

    /** A delivered message resets the count and lifts an unreachable mark. */
    public function recordSuccess(int $userId): void
    {
        $this->db()->prepare(
            'UPDATE contact_preferences SET whatsapp_failures = 0, whatsapp_unreachable_at = NULL
             WHERE user_id = :user AND (whatsapp_failures > 0 OR whatsapp_unreachable_at IS NOT NULL)'
        )->execute(['user' => $userId]);
    }

    private function whatsappId(): int
    {
        return $this->lookups->id(LookupTable::NOTIFICATION_CHANNELS, 'whatsapp');
    }

    private function db(): PDO
    {
        if ($this->db instanceof Closure) {
            $this->db = ($this->db)();
        }

        return $this->db;
    }
}
