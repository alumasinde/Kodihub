<?php

declare(strict_types=1);

namespace App\Modules\Moderation;

use App\Shared\Lookups\LookupTable;
use App\Shared\Support\Time;
use App\Shared\Support\Transactional;
use Closure;
use DateTimeImmutable;
use PDO;

/** moderation_flags rows plus the read queries the duplicate checks and queue need. */
final class ModerationRepository
{
    use Transactional;

    /** Statuses a unit still occupies: everything except closed/moderated outcomes. */
    private const OPEN_STATUSES = ['draft', 'pending_review', 'active', 'disputed'];

    /** @param PDO|Closure(): PDO $db */
    public function __construct(
        private PDO|Closure $db,
    ) {
    }

    /**
     * Locks the listing row for the review transaction. Null when it is gone.
     *
     * @return array{id: int, status: string, posted_by: ?int, caretaker: ?int}|null
     */
    public function lockForReview(string $publicId): ?array
    {
        $this->db()->prepare('SELECT id FROM listings WHERE public_id = :id AND deleted_at IS NULL FOR UPDATE')
            ->execute(['id' => $publicId]);

        $stmt = $this->db()->prepare(
            'SELECT l.id, s.code AS status, l.posted_by, b.caretaker_user_id
             FROM listings l
             JOIN ' . LookupTable::LISTING_STATUSES . ' s ON s.id = l.status_id
             JOIN buildings b ON b.id = l.building_id
             WHERE l.public_id = :id AND l.deleted_at IS NULL'
        );
        $stmt->execute(['id' => $publicId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'status' => (string) $row['status'],
            'posted_by' => $row['posted_by'] === null ? null : (int) $row['posted_by'],
            'caretaker' => $row['caretaker_user_id'] === null ? null : (int) $row['caretaker_user_id'],
        ];
    }

    /**
     * An open listing in the same building, of the same category, at the same
     * rent and on the same floor, posted by a different account (design §8 #4).
     * `<=>` is null-safe equality.
     *
     * @return array{public_id: string}|null
     */
    public function openDuplicate(int $buildingId, int $categoryId, int $rent, ?string $floor, int $posterId): ?array
    {
        $stmt = $this->db()->prepare(
            'SELECT l.public_id
             FROM listings l
             JOIN ' . LookupTable::LISTING_STATUSES . ' s ON s.id = l.status_id
             WHERE l.building_id = :building AND l.category_id = :category AND l.rent = :rent
               AND l.floor <=> :floor AND l.deleted_at IS NULL
               AND (l.posted_by IS NULL OR l.posted_by <> :poster)
               AND s.code IN (' . self::openStatusMarks() . ')
             ORDER BY l.id LIMIT 1'
        );
        $stmt->execute([
            'building' => $buildingId,
            'category' => $categoryId,
            'rent' => $rent,
            'floor' => $floor,
            'poster' => $posterId,
        ] + self::openStatusParams());
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? ['public_id' => (string) $row['public_id']] : null;
    }

    /**
     * Photo hashes on other accounts' open listings, newest first — the pool the
     * reuse check walks (design §8 #4: the same image across accounts).
     *
     * @return list<array{public_id: string, phash: string}>
     */
    public function otherPostersPhotoHashes(int $posterId, int $limit): array
    {
        $stmt = $this->db()->prepare(
            'SELECT l.public_id, CONV(p.phash, 10, 16) AS phash
             FROM listing_photos p
             JOIN listings l ON l.id = p.listing_id AND l.deleted_at IS NULL
             JOIN ' . LookupTable::LISTING_STATUSES . ' s ON s.id = l.status_id
             WHERE p.phash IS NOT NULL
               AND (l.posted_by IS NULL OR l.posted_by <> :poster)
               AND s.code IN (' . self::openStatusMarks() . ')
             ORDER BY p.id DESC LIMIT ' . max(1, $limit)
        );
        $stmt->execute(['poster' => $posterId] + self::openStatusParams());

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            // Stored as an integer, so leading zero bits are gone; distance() wants 16 hex digits.
            $out[] = [
                'public_id' => (string) $row['public_id'],
                'phash' => str_pad(strtolower((string) $row['phash']), 16, '0', STR_PAD_LEFT),
            ];
        }

        return $out;
    }

    /**
     * The probation queue: pending_review listings, oldest first, with the
     * poster's identity and trust for the moderator.
     *
     * @return list<array<string, mixed>>
     */
    public function queue(int $limit = 100): array
    {
        $stmt = $this->db()->prepare(
            'SELECT l.id, l.public_id, b.name AS building, a.name AS area, c.label AS category,
                    l.floor, l.rent, l.description, l.created_at,
                    u.id AS poster_id, u.first_name, u.last_name, u.phone_e164, u.trust_score,
                    (SELECT p.storage_key FROM listing_photos p WHERE p.listing_id = l.id
                      ORDER BY p.sort_order, p.id LIMIT 1) AS photo
             FROM listings l
             JOIN ' . LookupTable::LISTING_STATUSES . ' s ON s.id = l.status_id
             JOIN buildings b ON b.id = l.building_id AND b.deleted_at IS NULL
             JOIN areas a ON a.id = b.area_id
             JOIN ' . LookupTable::PROPERTY_CATEGORIES . ' c ON c.id = l.category_id
             LEFT JOIN users u ON u.id = l.posted_by
             WHERE s.code = \'pending_review\' AND l.deleted_at IS NULL
             ORDER BY l.created_at ASC, l.id ASC
             LIMIT ' . max(1, min($limit, 500))
        );
        $stmt->execute();

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Open flags per listing id, for the queue page.
     *
     * @param list<int> $listingIds
     * @return array<int, list<array{code: string, detail: ?string}>>
     */
    public function openFlags(array $listingIds): array
    {
        if ($listingIds === []) {
            return [];
        }
        $marks = [];
        $params = [];
        foreach ($listingIds as $i => $id) {
            $marks[] = ':l' . $i;
            $params['l' . $i] = $id;
        }
        $stmt = $this->db()->prepare(
            'SELECT listing_id, code, detail FROM moderation_flags
             WHERE resolved_at IS NULL AND listing_id IN (' . implode(',', $marks) . ')
             ORDER BY id'
        );
        $stmt->execute($params);

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['listing_id']][] = [
                'code' => (string) $row['code'],
                'detail' => $row['detail'] === null ? null : (string) $row['detail'],
            ];
        }

        return $out;
    }

    public function addFlag(int $listingId, string $code, ?string $detail, DateTimeImmutable $now): void
    {
        $this->db()->prepare(
            'INSERT INTO moderation_flags (listing_id, code, detail, created_at) VALUES (:l, :c, :d, :now)'
        )->execute([
            'l' => $listingId,
            'c' => $code,
            'd' => $detail === null ? null : mb_substr($detail, 0, 255),
            'now' => Time::toDb($now),
        ]);
    }

    /** A review settled the listing, so its flags are done with either way. */
    public function resolveFlags(int $listingId, int $byUserId, DateTimeImmutable $now): void
    {
        $this->db()->prepare(
            'UPDATE moderation_flags SET resolved_at = :now, resolved_by = :by
             WHERE listing_id = :l AND resolved_at IS NULL'
        )->execute(['now' => Time::toDb($now), 'by' => $byUserId, 'l' => $listingId]);
    }

    private static function openStatusMarks(): string
    {
        $marks = [];
        foreach (self::OPEN_STATUSES as $i => $code) {
            $marks[] = ':os' . $i;
        }

        return implode(',', $marks);
    }

    /** @return array<string, string> */
    private static function openStatusParams(): array
    {
        $params = [];
        foreach (self::OPEN_STATUSES as $i => $code) {
            $params['os' . $i] = $code;
        }

        return $params;
    }

    private function db(): PDO
    {
        if ($this->db instanceof Closure) {
            $this->db = ($this->db)();
        }

        return $this->db;
    }
}
