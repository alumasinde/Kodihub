<?php

declare(strict_types=1);

namespace App\Modules\Renewals;

use App\Shared\Lookups\LookupService;
use App\Shared\Lookups\LookupTable;
use App\Shared\Support\Time;
use App\Shared\Support\Transactional;
use Closure;
use DateTimeImmutable;
use PDO;

/**
 * renewals rows (design §10 flow B). Only the sha256 of a link token is stored.
 *
 * "Due": an active listing confirmed between give_up and ask_after days ago,
 * not yet asked since that confirmation, whose caretaker is in good standing.
 * "Open": unanswered, sent within open_hours, listing still active.
 */
final class RenewalRepository
{
    use Transactional;

    private const SELECT = 'SELECT r.id, r.listing_id, r.sent_at, r.answered_at, ra.code AS answer_code,
            l.public_id, l.deleted_at AS listing_deleted_at, s.code AS status_code,
            c.label AS category_label, b.name AS building_name, b.caretaker_user_id
        FROM renewals r
        JOIN listings l ON l.id = r.listing_id
        JOIN buildings b ON b.id = l.building_id
        JOIN ' . LookupTable::PROPERTY_CATEGORIES . ' c ON c.id = l.category_id
        JOIN ' . LookupTable::LISTING_STATUSES . ' s ON s.id = l.status_id
        LEFT JOIN ' . LookupTable::RENEWAL_ANSWERS . ' ra ON ra.id = r.answer_id';

    /**
     * Listing + caretaker in good standing, and either
     *  - active, confirmed inside [give_up, ask_before] and not asked since that confirmation, or
     *  - disputed (two "taken" reports, M14) and not asked since the dispute.
     */
    private const DUE = 'FROM listings l
        JOIN ' . LookupTable::LISTING_STATUSES . " s ON s.id = l.status_id
        JOIN buildings b ON b.id = l.building_id AND b.deleted_at IS NULL
        JOIN users u ON u.id = b.caretaker_user_id AND u.deleted_at IS NULL AND u.suspended_at IS NULL
        WHERE l.deleted_at IS NULL AND (
            (s.code = 'active'
              AND l.last_verified_at <= :ask_before AND l.last_verified_at >= :give_up
              AND NOT EXISTS (SELECT 1 FROM renewals r WHERE r.listing_id = l.id AND r.sent_at > l.last_verified_at))
            OR (s.code = 'disputed' AND l.disputed_at IS NOT NULL
              AND NOT EXISTS (SELECT 1 FROM renewals rd WHERE rd.listing_id = l.id AND rd.sent_at >= l.disputed_at))
        )";

    /** Listing statuses a question can still be answered for. */
    public const OPEN_STATUSES = "'active', 'disputed'";

    /** @param PDO|Closure(): PDO $db */
    public function __construct(
        private PDO|Closure $db,
        private readonly LookupService $lookups,
    ) {
    }

    /**
     * Caretakers with a due listing and no open question, oldest confirmation first.
     *
     * @return list<int>
     */
    public function dueCaretakers(DateTimeImmutable $askBefore, DateTimeImmutable $giveUp, DateTimeImmutable $openSince, int $limit): array
    {
        $stmt = $this->db()->prepare(
            'SELECT b.caretaker_user_id, MAX(s.code = \'disputed\') AS has_dispute, MIN(l.last_verified_at) AS oldest ' . self::DUE . '
               AND NOT EXISTS (' . $this->openFor('b.caretaker_user_id') . ')
             GROUP BY b.caretaker_user_id
             ORDER BY has_dispute DESC, oldest, b.caretaker_user_id
             LIMIT ' . max(1, $limit)
        );
        $stmt->execute([
            'ask_before' => Time::toDb($askBefore),
            'give_up' => Time::toDb($giveUp),
            'open_since' => Time::toDb($openSince),
        ]);

        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** This caretaker's next due listing: disputes first, then the oldest confirmation. */
    public function nextDueListing(int $caretakerId, DateTimeImmutable $askBefore, DateTimeImmutable $giveUp): ?int
    {
        $stmt = $this->db()->prepare(
            'SELECT l.id ' . self::DUE . ' AND b.caretaker_user_id = :caretaker
             ORDER BY s.code = \'disputed\' DESC, l.last_verified_at, l.id LIMIT 1'
        );
        $stmt->execute([
            'ask_before' => Time::toDb($askBefore),
            'give_up' => Time::toDb($giveUp),
            'caretaker' => $caretakerId,
        ]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    public function hasOpen(int $caretakerId, DateTimeImmutable $openSince): bool
    {
        $stmt = $this->db()->prepare('SELECT EXISTS (' . $this->openFor(':caretaker') . ')');
        $stmt->execute(['caretaker' => $caretakerId, 'open_since' => Time::toDb($openSince)]);

        return (bool) $stmt->fetchColumn();
    }

    /** The newest open question for the caretaker on this phone: a bare "1" answers it. */
    public function openForPhone(string $phoneE164, DateTimeImmutable $openSince): ?Renewal
    {
        $stmt = $this->db()->prepare(
            self::SELECT . '
             JOIN users u ON u.id = b.caretaker_user_id
             WHERE u.phone_e164 = :phone AND r.answered_at IS NULL AND r.sent_at > :open_since
               AND l.deleted_at IS NULL AND s.code IN (' . self::OPEN_STATUSES . ')
             ORDER BY r.sent_at DESC, r.id DESC LIMIT 1'
        );
        $stmt->execute(['phone' => $phoneE164, 'open_since' => Time::toDb($openSince)]);

        return $this->hydrate($stmt->fetch(PDO::FETCH_ASSOC));
    }

    /** The unanswered question for this listing, if one is out (any age: the web answer closes it). */
    public function openForListing(int $listingId): ?Renewal
    {
        $stmt = $this->db()->prepare(
            self::SELECT . ' WHERE r.listing_id = :listing AND r.answered_at IS NULL ORDER BY r.sent_at DESC, r.id DESC LIMIT 1'
        );
        $stmt->execute(['listing' => $listingId]);

        return $this->hydrate($stmt->fetch(PDO::FETCH_ASSOC));
    }

    /** Locks the listing row and returns its status code (null when deleted or missing). */
    public function lockListingStatus(int $listingId): ?string
    {
        $stmt = $this->db()->prepare('SELECT status_id FROM listings WHERE id = :id AND deleted_at IS NULL FOR UPDATE');
        $stmt->execute(['id' => $listingId]);
        $statusId = $stmt->fetchColumn();
        if ($statusId === false) {
            return null;
        }
        foreach ($this->lookups->rows(LookupTable::LISTING_STATUSES, true) as $row) {
            if ($row->id === (int) $statusId) {
                return $row->code;
            }
        }

        return null;
    }

    /** Serialises asks for one caretaker, so two runs cannot both open a question. */
    public function lockCaretaker(int $userId): void
    {
        $this->db()->prepare('SELECT id FROM users WHERE id = :id FOR UPDATE')->execute(['id' => $userId]);
    }

    public function create(int $listingId, string $tokenHash, DateTimeImmutable $now): int
    {
        $this->db()->prepare(
            'INSERT INTO renewals (listing_id, channel_id, token_hash, sent_at, created_at)
             VALUES (:listing, :channel, :hash, :sent, :created)'
        )->execute([
            'listing' => $listingId,
            'channel' => $this->lookups->id(LookupTable::RENEWAL_CHANNELS, 'sms'),
            'hash' => $tokenHash,
            'sent' => Time::toDb($now),
            'created' => Time::toDb($now),
        ]);

        return (int) $this->db()->lastInsertId();
    }

    /** For an SMS the gateway refused (daily cap): the question was never asked. */
    public function delete(int $id): void
    {
        $this->db()->prepare('DELETE FROM renewals WHERE id = :id AND answered_at IS NULL')->execute(['id' => $id]);
    }

    public function find(int $id): ?Renewal
    {
        $stmt = $this->db()->prepare(self::SELECT . ' WHERE r.id = :id');
        $stmt->execute(['id' => $id]);

        return $this->hydrate($stmt->fetch(PDO::FETCH_ASSOC));
    }

    /** Whether this renewal's question went to the caretaker who has this phone. */
    public function isForPhone(int $renewalId, string $phoneE164): bool
    {
        $stmt = $this->db()->prepare(
            'SELECT 1 FROM renewals r JOIN listings l ON l.id = r.listing_id JOIN buildings b ON b.id = l.building_id
             JOIN users u ON u.id = b.caretaker_user_id WHERE r.id = :id AND u.phone_e164 = :phone'
        );
        $stmt->execute(['id' => $renewalId, 'phone' => $phoneE164]);

        return $stmt->fetchColumn() !== false;
    }

    public function findByTokenHash(string $hash): ?Renewal
    {
        $stmt = $this->db()->prepare(self::SELECT . ' WHERE r.token_hash = :hash');
        $stmt->execute(['hash' => $hash]);

        return $this->hydrate($stmt->fetch(PDO::FETCH_ASSOC));
    }

    /** Row locks for the answer transaction, renewal first then listing (no joins: they would lock lookup rows). */
    public function lockForAnswer(int $renewalId, int $listingId): void
    {
        $this->db()->prepare('SELECT id FROM renewals WHERE id = :id FOR UPDATE')->execute(['id' => $renewalId]);
        $this->db()->prepare('SELECT id FROM listings WHERE id = :id FOR UPDATE')->execute(['id' => $listingId]);
    }

    /** First answer wins: false when the question was already answered. */
    public function markAnswered(int $id, string $answer, string $channel, DateTimeImmutable $now): bool
    {
        $stmt = $this->db()->prepare(
            'UPDATE renewals SET answered_at = :now, answer_id = :answer, channel_id = :channel
             WHERE id = :id AND answered_at IS NULL'
        );
        $stmt->execute([
            'now' => Time::toDb($now),
            'answer' => $this->lookups->id(LookupTable::RENEWAL_ANSWERS, $answer),
            'channel' => $this->lookups->id(LookupTable::RENEWAL_CHANNELS, $channel),
            'id' => $id,
        ]);

        return $stmt->rowCount() === 1;
    }

    public function linkInbound(int $inboundId, int $renewalId): void
    {
        $this->db()->prepare('UPDATE inbound_messages SET matched_renewal_id = :renewal WHERE id = :id')
            ->execute(['renewal' => $renewalId, 'id' => $inboundId]);
    }

    /** Subquery: an open question for any listing of the caretaker given as $caretaker (column or placeholder). */
    private function openFor(string $caretaker): string
    {
        return 'SELECT 1 FROM renewals ro
            JOIN listings lo ON lo.id = ro.listing_id AND lo.deleted_at IS NULL
            JOIN ' . LookupTable::LISTING_STATUSES . ' so ON so.id = lo.status_id AND so.code IN (' . self::OPEN_STATUSES . ")
            JOIN buildings bo ON bo.id = lo.building_id
            WHERE bo.caretaker_user_id = {$caretaker} AND ro.answered_at IS NULL AND ro.sent_at > :open_since";
    }

    private function hydrate(mixed $row): ?Renewal
    {
        if (!is_array($row)) {
            return null;
        }

        return new Renewal(
            (int) $row['id'],
            (int) $row['listing_id'],
            (string) $row['public_id'],
            (string) $row['category_label'],
            (string) $row['building_name'],
            $row['caretaker_user_id'] === null ? null : (int) $row['caretaker_user_id'],
            (string) $row['status_code'],
            $row['listing_deleted_at'] !== null,
            Time::fromDb((string) $row['sent_at']),
            $row['answered_at'] === null ? null : Time::fromDb((string) $row['answered_at']),
            $row['answer_code'] === null ? null : (string) $row['answer_code'],
        );
    }

    private function db(): PDO
    {
        if ($this->db instanceof Closure) {
            $this->db = ($this->db)();
        }

        return $this->db;
    }
}
