<?php

declare(strict_types=1);

namespace App\Modules\Alerts;

use App\Modules\Listings\Listing;
use App\Shared\Lookups\LookupService;
use App\Shared\Lookups\LookupTable;
use App\Shared\Support\Geo\BoundingBox;
use App\Shared\Support\Geo\SpatialSql;
use App\Shared\Support\Time;
use Closure;
use DateTimeImmutable;
use PDO;

/**
 * Renter alerts (design §16): subscribers (one per phone), their alerts, deliveries and runs.
 * Prepared statements only; every code is turned into a lookup id before it gets here.
 */
final class AlertRepository
{
    private const MOVE_IN = '(l.rent * (1 + l.deposit_months) + l.water_deposit + l.power_deposit + l.agent_fee)';

    /** @param PDO|Closure(): PDO $db */
    public function __construct(
        private PDO|Closure $db,
        private readonly SpatialSql $spatial,
        private readonly LookupService $lookups,
    ) {
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public function transaction(callable $fn): mixed
    {
        $db = $this->db();
        if ($db->inTransaction()) {
            return $fn();
        }
        $db->beginTransaction();
        try {
            $result = $fn();
            $db->commit();

            return $result;
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    // ---- subscribers ---------------------------------------------------------------------

    public function subscriberByPhone(string $phoneE164, bool $lock = false): ?AlertSubscriber
    {
        $stmt = $this->db()->prepare(self::SUBSCRIBER . ' WHERE s.phone_e164 = :phone AND s.deleted_at IS NULL' . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute(['phone' => $phoneE164]);

        return $this->subscriber($stmt->fetch(PDO::FETCH_ASSOC));
    }

    public function subscriberByTokenHash(string $hash): ?AlertSubscriber
    {
        $stmt = $this->db()->prepare(self::SUBSCRIBER . ' WHERE s.token_hash = :hash AND s.deleted_at IS NULL');
        $stmt->execute(['hash' => $hash]);

        return $this->subscriber($stmt->fetch(PDO::FETCH_ASSOC));
    }

    public function subscriberById(int $id): ?AlertSubscriber
    {
        $stmt = $this->db()->prepare(self::SUBSCRIBER . ' WHERE s.id = :id AND s.deleted_at IS NULL');
        $stmt->execute(['id' => $id]);

        return $this->subscriber($stmt->fetch(PDO::FETCH_ASSOC));
    }

    /** New phone: a pending subscriber. Known phone: only the channel changes (names stay). */
    public function upsertSubscriber(string $first, string $last, string $phoneE164, string $channel, DateTimeImmutable $now): int
    {
        $this->db()->prepare(
            'INSERT INTO alert_subscribers (first_name, last_name, phone_e164, channel_id, created_at)
             VALUES (:first, :last, :phone, :channel, :now)
             ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id), channel_id = VALUES(channel_id), updated_at = VALUES(created_at)'
        )->execute([
            'first' => $first,
            'last' => $last,
            'phone' => $phoneE164,
            'channel' => $this->lookups->id(LookupTable::NOTIFICATION_CHANNELS, $channel),
            'now' => Time::toDb($now),
        ]);

        return (int) $this->db()->lastInsertId();
    }

    public function markConfirmSent(int $subscriberId, DateTimeImmutable $now): void
    {
        $this->db()->prepare('UPDATE alert_subscribers SET confirm_sent_at = :now WHERE id = :id')
            ->execute(['now' => Time::toDb($now), 'id' => $subscriberId]);
    }

    public function confirmSubscriber(int $subscriberId, int $consentId, string $tokenHash, DateTimeImmutable $now): void
    {
        $this->db()->prepare(
            'UPDATE alert_subscribers SET consent_id = :consent, token_hash = :hash,
                 confirmed_at = COALESCE(confirmed_at, :now), updated_at = :now2 WHERE id = :id'
        )->execute(['consent' => $consentId, 'hash' => $tokenHash, 'now' => Time::toDb($now), 'now2' => Time::toDb($now), 'id' => $subscriberId]);
    }

    /** The subscriber's consent, if given and not withdrawn (STOP withdraws it). */
    public function activeConsentId(int $subscriberId): ?int
    {
        $stmt = $this->db()->prepare(
            'SELECT c.id FROM alert_subscribers s JOIN consents c ON c.id = s.consent_id
             WHERE s.id = :id AND c.withdrawn_at IS NULL'
        );
        $stmt->execute(['id' => $subscriberId]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    public function insertConsent(string $phoneE164, string $channel, DateTimeImmutable $now): int
    {
        $this->db()->prepare(
            'INSERT INTO consents (user_id, phone_e164, purpose, channel_id, given_at) VALUES (NULL, :phone, :purpose, :channel, :at)'
        )->execute([
            'phone' => $phoneE164,
            'purpose' => 'alerts',
            'channel' => $this->lookups->id(LookupTable::NOTIFICATION_CHANNELS, $channel),
            'at' => Time::toDb($now),
        ]);

        return (int) $this->db()->lastInsertId();
    }

    public function markAlertSent(int $subscriberId, DateTimeImmutable $now): void
    {
        $this->db()->prepare('UPDATE alert_subscribers SET last_alert_sent_at = :now WHERE id = :id')
            ->execute(['now' => Time::toDb($now), 'id' => $subscriberId]);
    }

    // ---- alerts --------------------------------------------------------------------------

    public function createAlert(int $subscriberId, AlertCriteria $c, DateTimeImmutable $now): int
    {
        $this->db()->prepare(
            'INSERT INTO alerts (subscriber_id, min_lat, min_lng, max_lat, max_lng, kind_id, category_id, max_move_in,
                 label, area_id, landmark_id, source_path, created_at)
             VALUES (:sub, :s, :w, :n, :e, :kind, :category, :max_move_in, :label, :area, :landmark, :path, :now)'
        )->execute([
            'sub' => $subscriberId,
            's' => self::coord($c->box->south),
            'w' => self::coord($c->box->west),
            'n' => self::coord($c->box->north),
            'e' => self::coord($c->box->east),
            'kind' => $c->kindId,
            'category' => $c->categoryId,
            'max_move_in' => $c->maxMoveIn,
            'label' => $c->label,
            'area' => $c->areaId,
            'landmark' => $c->landmarkId,
            'path' => $c->sourcePath,
            'now' => Time::toDb($now),
        ]);

        return (int) $this->db()->lastInsertId();
    }

    /** The newest sign-up still waiting for YES, asked since $since. */
    public function pendingAlert(int $subscriberId, DateTimeImmutable $since): ?Alert
    {
        $stmt = $this->db()->prepare(
            self::ALERT . ' WHERE a.subscriber_id = :sub AND a.confirmed_at IS NULL AND a.ended_at IS NULL
               AND a.deleted_at IS NULL AND a.created_at >= :since ORDER BY a.id DESC LIMIT 1'
        );
        $stmt->execute(['sub' => $subscriberId, 'since' => Time::toDb($since)]);

        return $this->alert($stmt->fetch(PDO::FETCH_ASSOC));
    }

    /** A repeat sign-up within minutes changes the pending one instead of asking again. */
    public function replacePending(int $alertId, AlertCriteria $c, DateTimeImmutable $now): void
    {
        $this->db()->prepare(
            'UPDATE alerts SET min_lat = :s, min_lng = :w, max_lat = :n, max_lng = :e, kind_id = :kind, category_id = :category,
                 max_move_in = :max_move_in, label = :label, area_id = :area, landmark_id = :landmark, source_path = :path,
                 updated_at = :now WHERE id = :id AND confirmed_at IS NULL'
        )->execute([
            's' => self::coord($c->box->south), 'w' => self::coord($c->box->west),
            'n' => self::coord($c->box->north), 'e' => self::coord($c->box->east),
            'kind' => $c->kindId, 'category' => $c->categoryId, 'max_move_in' => $c->maxMoveIn,
            'label' => $c->label, 'area' => $c->areaId, 'landmark' => $c->landmarkId, 'path' => $c->sourcePath,
            'now' => Time::toDb($now), 'id' => $alertId,
        ]);
    }

    /** Older pending sign-ups end when a new one is asked: only one question is ever open. */
    public function endPending(int $subscriberId, DateTimeImmutable $now): void
    {
        $this->db()->prepare(
            'UPDATE alerts SET ended_at = :now WHERE subscriber_id = :sub AND confirmed_at IS NULL AND ended_at IS NULL'
        )->execute(['now' => Time::toDb($now), 'sub' => $subscriberId]);
    }

    /** Sign-ups never confirmed since $since: three in 30 days and we stop asking that number. */
    public function unansweredSince(int $subscriberId, DateTimeImmutable $since): int
    {
        $stmt = $this->db()->prepare(
            'SELECT COUNT(*) FROM alerts WHERE subscriber_id = :sub AND confirmed_at IS NULL AND created_at >= :since'
        );
        $stmt->execute(['sub' => $subscriberId, 'since' => Time::toDb($since)]);

        return (int) $stmt->fetchColumn();
    }

    public function activeCount(int $subscriberId, DateTimeImmutable $now): int
    {
        $stmt = $this->db()->prepare(
            'SELECT COUNT(*) FROM alerts WHERE subscriber_id = :sub AND confirmed_at IS NOT NULL AND ended_at IS NULL
               AND deleted_at IS NULL AND expires_at > :now'
        );
        $stmt->execute(['sub' => $subscriberId, 'now' => Time::toDb($now)]);

        return (int) $stmt->fetchColumn();
    }

    public function confirmAlert(int $alertId, DateTimeImmutable $now, DateTimeImmutable $expires): bool
    {
        $stmt = $this->db()->prepare(
            'UPDATE alerts SET confirmed_at = :now, expires_at = :expires, updated_at = :now2
             WHERE id = :id AND confirmed_at IS NULL AND ended_at IS NULL'
        );
        $stmt->execute(['now' => Time::toDb($now), 'now2' => Time::toDb($now), 'expires' => Time::toDb($expires), 'id' => $alertId]);

        return $stmt->rowCount() === 1;
    }

    public function findAlert(int $id): ?Alert
    {
        $stmt = $this->db()->prepare(self::ALERT . ' WHERE a.id = :id AND a.deleted_at IS NULL');
        $stmt->execute(['id' => $id]);

        return $this->alert($stmt->fetch(PDO::FETCH_ASSOC));
    }

    /** @return list<Alert> Confirmed alerts, newest first (pending ones are not shown). */
    public function alertsFor(int $subscriberId): array
    {
        $stmt = $this->db()->prepare(
            self::ALERT . ' WHERE a.subscriber_id = :sub AND a.confirmed_at IS NOT NULL AND a.deleted_at IS NULL ORDER BY a.id DESC LIMIT 20'
        );
        $stmt->execute(['sub' => $subscriberId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $alert = $this->alert($row);
            if ($alert !== null) {
                $out[] = $alert;
            }
        }

        return $out;
    }

    /** One manage-page action. Only the subscriber's own, confirmed, not-ended alert changes. */
    public function change(int $alertId, int $subscriberId, string $action, DateTimeImmutable $now, DateTimeImmutable $extendTo): bool
    {
        $set = match ($action) {
            'pause' => 'paused_at = COALESCE(paused_at, :now)',
            'resume' => 'paused_at = NULL',
            'extend' => 'expires_at = GREATEST(expires_at, :extend)',
            'stop' => 'ended_at = :now',
            default => throw new \InvalidArgumentException("Unknown alert action '{$action}'."),
        };
        $params = ['id' => $alertId, 'sub' => $subscriberId, 'now2' => Time::toDb($now)];
        if (str_contains($set, ':now')) {
            $params['now'] = Time::toDb($now);
        }
        if (str_contains($set, ':extend')) {
            $params['extend'] = Time::toDb($extendTo);
        }
        $stmt = $this->db()->prepare(
            "UPDATE alerts SET {$set}, updated_at = :now2
             WHERE id = :id AND subscriber_id = :sub AND confirmed_at IS NOT NULL AND ended_at IS NULL AND deleted_at IS NULL"
        );
        $stmt->execute($params);

        return $stmt->rowCount() === 1;
    }

    /** @return list<array{id: int, subscriber_id: int, label: string}> Confirmed alerts whose time is up. */
    public function dueToExpire(DateTimeImmutable $now, int $limit): array
    {
        $stmt = $this->db()->prepare(
            'SELECT id, subscriber_id, label FROM alerts
             WHERE confirmed_at IS NOT NULL AND ended_at IS NULL AND deleted_at IS NULL AND expires_at <= :now
             ORDER BY expires_at LIMIT ' . max(1, min($limit, 1000))
        );
        $stmt->execute(['now' => Time::toDb($now)]);

        return array_values(array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'subscriber_id' => (int) $r['subscriber_id'], 'label' => (string) $r['label'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    public function end(int $alertId, DateTimeImmutable $now): bool
    {
        $stmt = $this->db()->prepare('UPDATE alerts SET ended_at = :now WHERE id = :id AND ended_at IS NULL');
        $stmt->execute(['now' => Time::toDb($now), 'id' => $alertId]);

        return $stmt->rowCount() === 1;
    }

    // ---- matching ------------------------------------------------------------------------

    /**
     * Live listings that went live since $since and match an active alert they were not sent
     * to yet. Only listings that went live AFTER the alert was confirmed count (no old stock).
     *
     * @return list<array{alert_id: int, subscriber_id: int, label: string, listing_id: int}>
     */
    public function matches(DateTimeImmutable $since, DateTimeImmutable $now, DateTimeImmutable $liveCutoff, int $limit): array
    {
        $lat = $this->spatial->latitude('b.location');
        $lng = $this->spatial->longitude('b.location');
        $stmt = $this->db()->prepare(
            "SELECT a.id AS alert_id, a.subscriber_id, a.label, l.id AS listing_id
             FROM listings l
             JOIN buildings b ON b.id = l.building_id AND b.deleted_at IS NULL
             JOIN " . LookupTable::PROPERTY_CATEGORIES . ' c ON c.id = l.category_id
             JOIN ' . LookupTable::LISTING_STATUSES . " st ON st.id = l.status_id
             JOIN alerts a ON a.kind_id = c.kind_id AND (a.category_id IS NULL OR a.category_id = l.category_id)
                 AND {$lat} BETWEEN a.min_lat AND a.max_lat AND {$lng} BETWEEN a.min_lng AND a.max_lng
                 AND (a.max_move_in IS NULL OR " . self::MOVE_IN . " <= a.max_move_in)
             JOIN alert_subscribers sub ON sub.id = a.subscriber_id AND sub.deleted_at IS NULL
             JOIN consents co ON co.id = sub.consent_id AND co.withdrawn_at IS NULL
             WHERE l.went_live_at > :since AND l.went_live_at <= :now
               AND st.code = 'active' AND l.deleted_at IS NULL AND l.last_verified_at >= :live_cutoff
               AND NOT EXISTS (SELECT 1 FROM users su WHERE su.id = b.caretaker_user_id AND su.suspended_at IS NOT NULL)
               AND a.confirmed_at IS NOT NULL AND a.confirmed_at < l.went_live_at AND a.paused_at IS NULL
               AND a.ended_at IS NULL AND a.deleted_at IS NULL AND a.expires_at > :now2
               AND NOT EXISTS (SELECT 1 FROM alert_deliveries d WHERE d.alert_id = a.id AND d.listing_id = l.id)
             ORDER BY a.subscriber_id, l.went_live_at, a.id
             LIMIT " . max(1, min($limit, 5000))
        );
        $stmt->execute([
            'since' => Time::toDb($since),
            'now' => Time::toDb($now),
            'now2' => Time::toDb($now),
            'live_cutoff' => Time::toDb($liveCutoff),
        ]);

        return array_values(array_map(static fn (array $r): array => [
            'alert_id' => (int) $r['alert_id'],
            'subscriber_id' => (int) $r['subscriber_id'],
            'label' => (string) $r['label'],
            'listing_id' => (int) $r['listing_id'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** Alert messages (one per notification) sent to this subscriber since $since. */
    public function sentSince(int $subscriberId, DateTimeImmutable $since): int
    {
        $stmt = $this->db()->prepare(
            'SELECT COUNT(DISTINCT d.notification_id) FROM alert_deliveries d JOIN alerts a ON a.id = d.alert_id
             WHERE a.subscriber_id = :sub AND d.created_at >= :since AND d.notification_id IS NOT NULL'
        );
        $stmt->execute(['sub' => $subscriberId, 'since' => Time::toDb($since)]);

        return (int) $stmt->fetchColumn();
    }

    /** @return bool False when another run already delivered it (the unique key). */
    public function recordDelivery(int $alertId, int $listingId, ?int $notificationId, DateTimeImmutable $now): bool
    {
        $stmt = $this->db()->prepare(
            'INSERT IGNORE INTO alert_deliveries (alert_id, listing_id, notification_id, created_at) VALUES (:alert, :listing, :notification, :now)'
        );
        $stmt->execute(['alert' => $alertId, 'listing' => $listingId, 'notification' => $notificationId, 'now' => Time::toDb($now)]);

        return $stmt->rowCount() === 1;
    }

    /** @return list<int> Listing ids this subscriber was alerted to (newest first), for the manage page. */
    public function deliveredListingIds(int $subscriberId, int $limit = 30): array
    {
        $stmt = $this->db()->prepare(
            'SELECT d.listing_id FROM alert_deliveries d JOIN alerts a ON a.id = d.alert_id
             WHERE a.subscriber_id = :sub GROUP BY d.listing_id ORDER BY MAX(d.id) DESC LIMIT ' . max(1, min($limit, 100))
        );
        $stmt->execute(['sub' => $subscriberId]);

        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    public function startRun(DateTimeImmutable $now, DateTimeImmutable $watermark): int
    {
        $this->db()->prepare('INSERT INTO alert_runs (started_at, watermark) VALUES (:now, :mark)')
            ->execute(['now' => Time::toDb($now), 'mark' => Time::toDb($watermark)]);

        return (int) $this->db()->lastInsertId();
    }

    public function finishRun(int $runId, int $matched, int $sent, DateTimeImmutable $now): void
    {
        $this->db()->prepare('UPDATE alert_runs SET finished_at = :now, matched = :matched, sent = :sent WHERE id = :id')
            ->execute(['now' => Time::toDb($now), 'matched' => $matched, 'sent' => $sent, 'id' => $runId]);
    }

    // ---- clean-up ------------------------------------------------------------------------

    /**
     * Pending sign-ups older than $pendingBefore are removed; subscribers who never confirmed,
     * or whose consent was withdrawn, are deleted with everything of theirs after $goneBefore.
     *
     * @return array{pending: int, subscribers: int}
     */
    public function prune(DateTimeImmutable $pendingBefore, DateTimeImmutable $goneBefore): array
    {
        $db = $this->db();
        $pending = $db->prepare('DELETE FROM alerts WHERE confirmed_at IS NULL AND created_at < :before');
        $pending->execute(['before' => Time::toDb($pendingBefore)]);

        $ids = $db->prepare(
            'SELECT s.id FROM alert_subscribers s LEFT JOIN consents c ON c.id = s.consent_id
             WHERE (s.consent_id IS NULL AND s.created_at < :before)
                OR (c.withdrawn_at IS NOT NULL AND c.withdrawn_at < :before2)
             LIMIT 1000'
        );
        $ids->execute(['before' => Time::toDb($goneBefore), 'before2' => Time::toDb($goneBefore)]);
        $gone = array_map('intval', $ids->fetchAll(PDO::FETCH_COLUMN));
        foreach ($gone as $id) {
            $this->transaction(function () use ($db, $id): void {
                // Deliveries go with their alerts (ON DELETE CASCADE).
                $db->prepare('DELETE FROM alerts WHERE subscriber_id = :id')->execute(['id' => $id]);
                $db->prepare('DELETE FROM alert_subscribers WHERE id = :id')->execute(['id' => $id]);
            });
        }

        return ['pending' => $pending->rowCount(), 'subscribers' => count($gone)];
    }

    /**
     * For the back office: alerts on now, and alert messages in the last 7 days.
     *
     * @return array{active: int, sent_7d: int}
     */
    public function stats(DateTimeImmutable $now): array
    {
        $active = $this->db()->prepare(
            'SELECT COUNT(*) FROM alerts WHERE confirmed_at IS NOT NULL AND ended_at IS NULL AND deleted_at IS NULL AND expires_at > :now'
        );
        $active->execute(['now' => Time::toDb($now)]);
        $sent = $this->db()->prepare('SELECT COUNT(DISTINCT notification_id) FROM alert_deliveries WHERE created_at >= :since');
        $sent->execute(['since' => Time::toDb($now->modify('-7 days'))]);

        return ['active' => (int) $active->fetchColumn(), 'sent_7d' => (int) $sent->fetchColumn()];
    }

    // ---- hydration -----------------------------------------------------------------------

    private const SUBSCRIBER = 'SELECT s.id, s.first_name, s.last_name, s.phone_e164, ch.code AS channel, s.token_hash,
            s.consent_id, s.confirmed_at, s.confirm_sent_at, s.last_alert_sent_at
        FROM alert_subscribers s LEFT JOIN ' . LookupTable::NOTIFICATION_CHANNELS . ' ch ON ch.id = s.channel_id';

    private const ALERT = 'SELECT a.id, a.subscriber_id, a.min_lat, a.min_lng, a.max_lat, a.max_lng, a.kind_id, a.category_id,
            a.max_move_in, a.label, a.area_id, a.landmark_id, a.source_path, a.created_at, a.confirmed_at, a.expires_at,
            a.paused_at, a.ended_at
        FROM alerts a';

    private function subscriber(mixed $row): ?AlertSubscriber
    {
        if (!is_array($row)) {
            return null;
        }

        return new AlertSubscriber(
            (int) $row['id'],
            (string) $row['first_name'],
            (string) $row['last_name'],
            (string) $row['phone_e164'],
            $row['channel'] === 'whatsapp' ? 'whatsapp' : 'sms',
            $row['token_hash'] === null ? null : (string) $row['token_hash'],
            $row['consent_id'] === null ? null : (int) $row['consent_id'],
            self::time($row['confirmed_at']),
            self::time($row['confirm_sent_at']),
            self::time($row['last_alert_sent_at']),
        );
    }

    private function alert(mixed $row): ?Alert
    {
        if (!is_array($row)) {
            return null;
        }

        return new Alert(
            (int) $row['id'],
            (int) $row['subscriber_id'],
            new BoundingBox((float) $row['min_lat'], (float) $row['min_lng'], (float) $row['max_lat'], (float) $row['max_lng']),
            (int) $row['kind_id'],
            $row['category_id'] === null ? null : (int) $row['category_id'],
            $row['max_move_in'] === null ? null : (int) $row['max_move_in'],
            (string) $row['label'],
            $row['area_id'] === null ? null : (int) $row['area_id'],
            $row['landmark_id'] === null ? null : (int) $row['landmark_id'],
            $row['source_path'] === null ? null : (string) $row['source_path'],
            Time::fromDb((string) $row['created_at']),
            self::time($row['confirmed_at']),
            self::time($row['expires_at']),
            self::time($row['paused_at']),
            self::time($row['ended_at']),
        );
    }

    private static function time(mixed $value): ?DateTimeImmutable
    {
        return $value === null ? null : Time::fromDb((string) $value);
    }

    private static function coord(float $v): string
    {
        return number_format($v, 7, '.', '');
    }

    private function db(): PDO
    {
        if ($this->db instanceof Closure) {
            $this->db = ($this->db)();
        }

        return $this->db;
    }
}
