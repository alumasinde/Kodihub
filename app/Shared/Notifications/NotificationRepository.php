<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

use App\Shared\Lookups\LookupService;
use App\Shared\Lookups\LookupTable;
use App\Shared\Support\Time;
use App\Shared\Support\Transactional;
use Closure;
use DateTimeImmutable;
use PDO;

/**
 * notifications, notification_suppressions and inbound_messages.
 * Status changes are conditional (WHERE status_id = expected) so a retried job or a late
 * delivery report can never move a message backwards.
 */
final class NotificationRepository
{
    use Transactional;

    private const REASON_MAX = 255;

    /** @param PDO|Closure(): PDO $db */
    public function __construct(
        private PDO|Closure $db,
        private readonly LookupService $lookups,
    ) {
    }

    public function insert(
        ?int $userId,
        string $phone,
        string $channel,
        ?int $templateId,
        string $templateCode,
        string $status,
        ?string $reason,
        DateTimeImmutable $now,
        ?string $fallbackBody = null,
        ?int $fallbackOf = null,
    ): int {
        $this->db()->prepare(
            'INSERT INTO notifications
                (user_id, phone_e164, channel_id, template_id, template_code, status_id, failed_reason, fallback_of_id, fallback_body, queued_at, created_at)
             VALUES (:user_id, :phone, :channel_id, :template_id, :code, :status_id, :reason, :fallback_of, :fallback_body, :queued_at, :created_at)'
        )->execute([
            'fallback_of' => $fallbackOf,
            'fallback_body' => $fallbackBody,
            'user_id' => $userId,
            'phone' => $phone,
            'channel_id' => $this->channelId($channel),
            'template_id' => $templateId,
            'code' => $templateCode,
            'status_id' => $this->statusId($status),
            'reason' => $reason,
            'queued_at' => Time::toDb($now),
            'created_at' => Time::toDb($now),
        ]);

        return (int) $this->db()->lastInsertId();
    }

    /** @return array{id: int, user_id: int|null, phone: string, channel: string, template_code: string, status: string, provider_ref: string|null, has_fallback: bool}|null */
    public function find(int $id): ?array
    {
        $stmt = $this->db()->prepare(
            'SELECT id, user_id, phone_e164, channel_id, template_code, status_id, provider_ref, fallback_body IS NOT NULL AS has_fallback
             FROM notifications WHERE id = :id'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'user_id' => $row['user_id'] === null ? null : (int) $row['user_id'],
            'phone' => (string) $row['phone_e164'],
            'channel' => $this->lookups->code(LookupTable::NOTIFICATION_CHANNELS, (int) $row['channel_id']),
            'template_code' => (string) $row['template_code'],
            'status' => $this->lookups->code(LookupTable::NOTIFICATION_STATUSES, (int) $row['status_id']),
            'provider_ref' => $row['provider_ref'] === null ? null : (string) $row['provider_ref'],
            'has_fallback' => (bool) $row['has_fallback'],
        ];
    }

    /**
     * Messages to a phone since $since that count toward the daily cap.
     *
     * @param list<string> $exemptCodes Critical template codes (login codes, opt-out replies).
     */
    public function countForCap(string $phone, DateTimeImmutable $since, array $exemptCodes): int
    {
        $params = [
            'phone' => $phone,
            'since' => Time::toDb($since),
            'suppressed' => $this->statusId('suppressed'),
            'fell_back' => $this->statusId('fell_back'),
        ];
        $exempt = '';
        foreach ($exemptCodes as $i => $code) {
            $exempt .= ($exempt === '' ? '' : ', ') . ':x' . $i;
            $params['x' . $i] = $code;
        }

        $stmt = $this->db()->prepare(
            'SELECT COUNT(*) FROM notifications
             WHERE phone_e164 = :phone AND queued_at > :since AND status_id NOT IN (:suppressed, :fell_back)'
            . ($exempt === '' ? '' : " AND template_code NOT IN ({$exempt})")
        );
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /** $fallbackDue: for a WhatsApp message with an SMS copy, when to send that copy if no delivery report came. */
    public function markSent(int $id, string $providerRef, ?string $cost, DateTimeImmutable $at, ?DateTimeImmutable $fallbackDue = null): bool
    {
        $fields = [
            'provider_ref' => mb_substr($providerRef, 0, 120),
            'cost' => $cost,
            'sent_at' => Time::toDb($at),
        ];
        if ($fallbackDue !== null) {
            $fields['fallback_due_at'] = Time::toDb($fallbackDue);
        }

        return $this->transition($id, 'queued', 'sent', $fields);
    }

    /**
     * A row about to fall back to SMS, locked FOR UPDATE inside the caller's transaction,
     * so a delivery report and the fallback sweep cannot both act on it.
     *
     * @return array{id: int, user_id: int|null, phone: string, channel: string, template_code: string, status: string, fallback_body: string|null}|null
     */
    public function lockForFallback(int $id): ?array
    {
        $stmt = $this->db()->prepare(
            'SELECT id, user_id, phone_e164, channel_id, template_code, status_id, fallback_body FROM notifications WHERE id = :id FOR UPDATE'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'user_id' => $row['user_id'] === null ? null : (int) $row['user_id'],
            'phone' => (string) $row['phone_e164'],
            'channel' => $this->lookups->code(LookupTable::NOTIFICATION_CHANNELS, (int) $row['channel_id']),
            'template_code' => (string) $row['template_code'],
            'status' => $this->lookups->code(LookupTable::NOTIFICATION_STATUSES, (int) $row['status_id']),
            'fallback_body' => $row['fallback_body'] === null ? null : (string) $row['fallback_body'],
        ];
    }

    /** $from -> fell_back (or failed when there is no SMS copy); the copy and the due time are cleared. */
    public function endWhatsApp(int $id, string $from, string $to, string $reason): bool
    {
        $stmt = $this->db()->prepare(
            'UPDATE notifications SET status_id = :to_status, failed_reason = :reason, fallback_due_at = NULL, fallback_body = NULL
             WHERE id = :id AND status_id = :from_status'
        );
        $stmt->execute([
            'to_status' => $this->statusId($to),
            'reason' => mb_substr($reason, 0, self::REASON_MAX),
            'id' => $id,
            'from_status' => $this->statusId($from),
        ]);

        return $stmt->rowCount() > 0;
    }

    /** @return list<int> WhatsApp messages still not delivered past their fallback time, oldest first. */
    public function dueFallbacks(DateTimeImmutable $now, int $limit): array
    {
        $stmt = $this->db()->prepare(
            'SELECT id FROM notifications WHERE fallback_due_at <= :now AND status_id = :sent
             ORDER BY fallback_due_at LIMIT ' . max(1, min($limit, 1000))
        );
        $stmt->execute(['now' => Time::toDb($now), 'sent' => $this->statusId('sent')]);

        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** @return array{id: int, user_id: int|null, channel: string, status: string}|null */
    public function findByRef(string $providerRef): ?array
    {
        $stmt = $this->db()->prepare('SELECT id, user_id, channel_id, status_id FROM notifications WHERE provider_ref = :ref');
        $stmt->execute(['ref' => $providerRef]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'user_id' => $row['user_id'] === null ? null : (int) $row['user_id'],
            'channel' => $this->lookups->code(LookupTable::NOTIFICATION_CHANNELS, (int) $row['channel_id']),
            'status' => $this->lookups->code(LookupTable::NOTIFICATION_STATUSES, (int) $row['status_id']),
        ];
    }

    /**
     * WhatsApp "delivered" or "read": the SMS copy is no longer needed. Only moves forward
     * (sent -> delivered -> read); a report for a message that already fell back changes nothing.
     */
    public function recordWhatsAppSeen(string $providerRef, bool $read, DateTimeImmutable $at): bool
    {
        $from = $read ? [$this->statusId('sent'), $this->statusId('delivered')] : [$this->statusId('sent')];
        $stmt = $this->db()->prepare(
            'UPDATE notifications
             SET status_id = :to_status, delivered_at = COALESCE(delivered_at, :at), read_at = ' . ($read ? 'COALESCE(read_at, :at2)' : 'read_at') . ',
                 fallback_due_at = NULL, fallback_body = NULL
             WHERE provider_ref = :ref AND status_id IN (' . implode(',', $from) . ')'
        );
        $params = ['to_status' => $this->statusId($read ? 'read' : 'delivered'), 'at' => Time::toDb($at), 'ref' => $providerRef];
        if ($read) {
            $params['at2'] = Time::toDb($at);
        }
        $stmt->execute($params);

        return $stmt->rowCount() > 0;
    }

    public function setProviderError(int $id, string $error): void
    {
        $this->db()->prepare('UPDATE notifications SET provider_error = :error WHERE id = :id')
            ->execute(['error' => mb_substr($error, 0, 120), 'id' => $id]);
    }

    /** queued -> failed or suppressed, with the reason. */
    public function close(int $id, string $status, string $reason): bool
    {
        return $this->transition($id, 'queued', $status, ['failed_reason' => mb_substr($reason, 0, self::REASON_MAX)]);
    }

    /** A delivery report: sent -> delivered or failed. Unknown or already-final refs change nothing. */
    public function recordDelivery(string $providerRef, bool $delivered, ?string $reason, DateTimeImmutable $at): bool
    {
        $stmt = $this->db()->prepare(
            'UPDATE notifications SET status_id = :to_status, delivered_at = :delivered_at, failed_reason = :reason
             WHERE provider_ref = :ref AND status_id = :from_status'
        );
        $stmt->execute([
            'to_status' => $this->statusId($delivered ? 'delivered' : 'failed'),
            'delivered_at' => $delivered ? Time::toDb($at) : null,
            'reason' => $delivered ? null : mb_substr($reason ?? 'Not delivered', 0, self::REASON_MAX),
            'ref' => $providerRef,
            'from_status' => $this->statusId('sent'),
        ]);

        return $stmt->rowCount() > 0;
    }

    public function isSuppressed(string $channel, string $recipient): bool
    {
        $stmt = $this->db()->prepare(
            'SELECT 1 FROM notification_suppressions WHERE channel_id = :channel_id AND recipient = :recipient'
        );
        $stmt->execute(['channel_id' => $this->channelId($channel), 'recipient' => $recipient]);

        return $stmt->fetchColumn() !== false;
    }

    public function suppress(string $channel, string $recipient, string $reason, DateTimeImmutable $at): void
    {
        $this->db()->prepare(
            'INSERT INTO notification_suppressions (channel_id, recipient, reason, created_at)
             VALUES (:channel_id, :recipient, :reason, :at)
             ON DUPLICATE KEY UPDATE reason = VALUES(reason)'
        )->execute([
            'channel_id' => $this->channelId($channel),
            'recipient' => $recipient,
            'reason' => $reason,
            'at' => Time::toDb($at),
        ]);
    }

    public function unsuppress(string $channel, string $recipient): void
    {
        $this->db()->prepare('DELETE FROM notification_suppressions WHERE channel_id = :channel_id AND recipient = :recipient')
            ->execute(['channel_id' => $this->channelId($channel), 'recipient' => $recipient]);
    }

    /**
     * STOP also withdraws any consent given on that channel (design §9): by the account that
     * owns the phone, or by the phone alone (a renter's alert sign-up, design §16).
     */
    public function withdrawConsents(string $phone, string $channel, DateTimeImmutable $at): int
    {
        $stmt = $this->db()->prepare(
            'UPDATE consents c
             SET c.withdrawn_at = :at
             WHERE c.channel_id = :channel_id AND c.withdrawn_at IS NULL
               AND (c.phone_e164 = :phone OR c.user_id IN (SELECT u.id FROM users u WHERE u.phone_e164 = :phone2))'
        );
        $stmt->execute(['at' => Time::toDb($at), 'phone' => $phone, 'phone2' => $phone, 'channel_id' => $this->channelId($channel)]);

        return $stmt->rowCount();
    }

    /** @return int|null The new row id, or null when this provider_ref was already stored (a redelivery). */
    /** @param string|null $payload A WhatsApp button's payload, or "media:{type}" for media we do not read. */
    public function insertInbound(string $channel, string $sender, string $body, string $providerRef, DateTimeImmutable $receivedAt, DateTimeImmutable $now, ?string $payload = null): ?int
    {
        $stmt = $this->db()->prepare(
            'INSERT INTO inbound_messages (channel_id, sender, body, payload, provider_ref, received_at, created_at)
             VALUES (:channel_id, :sender, :body, :payload, :ref, :received_at, :created_at)
             ON DUPLICATE KEY UPDATE id = id'
        );
        $stmt->execute([
            'payload' => $payload === null ? null : mb_substr($payload, 0, 160),
            'channel_id' => $this->channelId($channel),
            'sender' => $sender,
            'body' => $body,
            'ref' => $providerRef,
            'received_at' => Time::toDb($receivedAt),
            'created_at' => Time::toDb($now),
        ]);

        // MySQL and MariaDB report 1 for an insert and 0 for an untouched duplicate.
        return $stmt->rowCount() === 1 ? (int) $this->db()->lastInsertId() : null;
    }

    /** 'sms' or 'whatsapp': where one stored inbound message arrived. */
    public function inboundChannel(int $inboundId): ?string
    {
        $stmt = $this->db()->prepare('SELECT channel_id FROM inbound_messages WHERE id = :id');
        $stmt->execute(['id' => $inboundId]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : $this->lookups->code(LookupTable::NOTIFICATION_CHANNELS, (int) $id);
    }

    /** 'sms' or 'whatsapp': the channel of this phone's newest message to us since $since, or null. */
    public function lastInboundChannel(string $phone, DateTimeImmutable $since): ?string
    {
        $stmt = $this->db()->prepare(
            'SELECT channel_id FROM inbound_messages WHERE sender = :sender AND received_at >= :since
             ORDER BY received_at DESC, id DESC LIMIT 1'
        );
        $stmt->execute(['sender' => $phone, 'since' => Time::toDb($since)]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : $this->lookups->code(LookupTable::NOTIFICATION_CHANNELS, (int) $id);
    }

    /** @return array{id: int, channel: string, sender: string, body: string, payload: string|null}|null */
    public function findInbound(int $id): ?array
    {
        $stmt = $this->db()->prepare('SELECT id, channel_id, sender, body, payload FROM inbound_messages WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'channel' => $this->lookups->code(LookupTable::NOTIFICATION_CHANNELS, (int) $row['channel_id']),
            'sender' => (string) $row['sender'],
            'body' => (string) $row['body'],
            'payload' => $row['payload'] === null ? null : (string) $row['payload'],
        ];
    }

    /** @param array<string, string|null> $fields */
    private function transition(int $id, string $from, string $to, array $fields): bool
    {
        $set = 'status_id = :to_status';
        foreach (array_keys($fields) as $column) {
            $set .= ", {$column} = :{$column}";
        }

        $stmt = $this->db()->prepare("UPDATE notifications SET {$set} WHERE id = :id AND status_id = :from_status");
        $stmt->execute($fields + [
            'to_status' => $this->statusId($to),
            'from_status' => $this->statusId($from),
            'id' => $id,
        ]);

        return $stmt->rowCount() > 0;
    }

    private function statusId(string $code): int
    {
        return $this->lookups->id(LookupTable::NOTIFICATION_STATUSES, $code);
    }

    private function channelId(string $code): int
    {
        return $this->lookups->id(LookupTable::NOTIFICATION_CHANNELS, $code);
    }

    private function db(): PDO
    {
        if ($this->db instanceof Closure) {
            $this->db = ($this->db)();
        }

        return $this->db;
    }
}
