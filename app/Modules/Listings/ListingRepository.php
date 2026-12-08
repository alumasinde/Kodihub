<?php

declare(strict_types=1);

namespace App\Modules\Listings;

use App\Shared\Lookups\LookupService;
use App\Shared\Lookups\LookupTable;
use App\Shared\Support\Geo\BoundingBox;
use App\Shared\Support\Geo\GeoPoint;
use App\Shared\Support\Geo\SpatialSql;
use App\Shared\Support\Time;
use App\Shared\Support\Transactional;
use Closure;
use DateTimeImmutable;
use PDO;

final class ListingRepository
{
    use Transactional;

    /** Total move-in cost as SQL, so the max_move_in filter matches moveInCost(). */
    private const MOVE_IN = '(l.rent * (1 + l.deposit_months) + l.water_deposit + l.power_deposit + l.agent_fee)';

    /** @param PDO|Closure(): PDO $db */
    public function __construct(
        private PDO|Closure $db,
        private readonly SpatialSql $spatial,
        private readonly LookupService $lookups,
    ) {
    }

    private function columns(): string
    {
        return 'l.id, l.public_id, l.building_id, b.name AS building_name, b.area_id, a.name AS area_name,
            a.slug AS area_slug, '
            . $this->spatial->latitude('b.location') . ' AS lat, '
            . $this->spatial->longitude('b.location') . ' AS lng, '
            . 'c.code AS category_code, c.label AS category_label, k.code AS kind_code,
            s.code AS status_code, l.floor, l.rent, l.deposit_months, l.water_deposit, l.power_deposit,
            l.agent_fee, l.viewing_fee, pt.code AS power_type_code, l.has_three_phase, l.frontage_m,
            l.description, l.posted_by, l.last_verified_at, l.field_verified_at, l.viewing_fee_reported_at,
            (SELECT p.storage_key FROM listing_photos p WHERE p.listing_id = l.id
              ORDER BY p.sort_order, p.id LIMIT 1) AS first_photo';
    }

    private function from(): string
    {
        return 'FROM listings l
        JOIN buildings b' . $this->spatial->spatialIndexHint() . ' ON b.id = l.building_id AND b.deleted_at IS NULL
        JOIN areas a ON a.id = b.area_id
        JOIN ' . LookupTable::PROPERTY_CATEGORIES . ' c ON c.id = l.category_id
        JOIN ' . LookupTable::PROPERTY_KINDS . ' k ON k.id = c.kind_id
        JOIN ' . LookupTable::LISTING_STATUSES . ' s ON s.id = l.status_id
        LEFT JOIN ' . LookupTable::POWER_TYPES . ' pt ON pt.id = l.power_type_id';
    }

    /** The computed-live condition; $cutoff is bound as :live_cutoff. */
    private static function liveWhere(): string
    {
        // Soft-deleted listings and suspended caretakers' listings are never live.
        return "s.code = 'active' AND l.deleted_at IS NULL AND l.last_verified_at IS NOT NULL AND l.last_verified_at >= :live_cutoff"
            . ' AND NOT EXISTS (SELECT 1 FROM users su WHERE su.id = b.caretaker_user_id AND su.suspended_at IS NOT NULL)';
    }

    /**
     * Live pins for the map / cards for the list (design §6):
     * inside the viewport when a box is given, active + verified within LIVE_DAYS.
     *
     * @return list<Listing>
     */
    public function live(ListingFilter $filter, DateTimeImmutable $cutoff, int $limit = 300): array
    {
        $where = [self::liveWhere()];
        $params = ['live_cutoff' => Time::toDb($cutoff)];

        if ($filter->box !== null) {
            $where[] = $this->spatial->within('b.location', ':bbox');
            $params['bbox'] = $this->spatial->boxWkt($filter->box);
        }
        if ($filter->kind !== null) {
            $where[] = 'k.code = :kind';
            $params['kind'] = $filter->kind;
        }
        if ($filter->category !== null) {
            $where[] = 'c.code = :category';
            $params['category'] = $filter->category;
        }
        if ($filter->maxMoveIn !== null) {
            $where[] = self::MOVE_IN . ' <= :max_move_in';
            $params['max_move_in'] = $filter->maxMoveIn;
        }
        if ($filter->directOnly) {
            $where[] = 'l.agent_fee = 0';
        }
        if ($filter->freeViewingOnly) {
            $where[] = 'l.viewing_fee = 0 AND l.viewing_fee_reported_at IS NULL';
        }
        if ($filter->areaIds !== null && $filter->areaIds !== []) {
            $marks = [];
            foreach ($filter->areaIds as $i => $areaId) {
                $marks[] = ':area' . $i;
                $params['area' . $i] = $areaId;
            }
            $where[] = 'b.area_id IN (' . implode(',', $marks) . ')';
        }

        $stmt = $this->db()->prepare(
            'SELECT ' . $this->columns() . ' ' . $this->from() . '
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY l.last_verified_at DESC
             LIMIT ' . max(1, min($limit, 1000))
        );
        $stmt->execute($params);

        return array_values(array_map($this->hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** Same filter, count only (for "247+ verified listings" without loading rows). */
    public function liveCount(ListingFilter $filter, DateTimeImmutable $cutoff): int
    {
        $where = [self::liveWhere()];
        $params = ['live_cutoff' => Time::toDb($cutoff)];
        if ($filter->box !== null) {
            $where[] = $this->spatial->within('b.location', ':bbox');
            $params['bbox'] = $this->spatial->boxWkt($filter->box);
        }

        $stmt = $this->db()->prepare(
            'SELECT COUNT(*) ' . $this->from() . ' WHERE ' . implode(' AND ', $where)
        );
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Live listings per area (no children rolled up) — the area-guide index gate,
     * the admin area list and the sitemap use it.
     *
     * @return array<int, int> area id => live count
     */
    public function liveCountsByArea(DateTimeImmutable $cutoff): array
    {
        $stmt = $this->db()->prepare(
            'SELECT b.area_id, COUNT(*) AS n ' . $this->from() . ' WHERE ' . self::liveWhere() . ' GROUP BY b.area_id'
        );
        $stmt->execute(['live_cutoff' => Time::toDb($cutoff)]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['area_id']] = (int) $row['n'];
        }

        return $out;
    }

    /**
     * Rent, category and caretaker of every live listing in these areas — the area
     * guide's "facts from data" (medians are worked out in PHP).
     *
     * @param list<int> $areaIds
     * @return list<array{category: string, label: string, rent: int, caretaker: int}>
     */
    public function liveRents(array $areaIds, DateTimeImmutable $cutoff): array
    {
        if ($areaIds === []) {
            return [];
        }
        $params = ['live_cutoff' => Time::toDb($cutoff)];
        $marks = [];
        foreach ($areaIds as $i => $id) {
            $marks[] = ':area' . $i;
            $params['area' . $i] = $id;
        }
        $stmt = $this->db()->prepare(
            'SELECT c.code, c.label, l.rent, b.caretaker_user_id ' . $this->from() . '
             WHERE ' . self::liveWhere() . ' AND b.area_id IN (' . implode(',', $marks) . ')
             LIMIT 5000'
        );
        $stmt->execute($params);

        return array_values(array_map(static fn (array $r): array => [
            'category' => (string) $r['code'],
            'label' => (string) $r['label'],
            'rent' => (int) $r['rent'],
            'caretaker' => (int) $r['caretaker_user_id'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * Live listings within $radiusM of any point of a landmark (S3), nearest first.
     * The box (points widened by the radius) lets the spatial index cut the scan;
     * the exact check is the minimum sphere distance to the landmark's points.
     *
     * @return list<array{listing: Listing, distance_m: int}>
     */
    public function liveNearLandmark(int $landmarkId, BoundingBox $box, int $radiusM, DateTimeImmutable $cutoff, int $limit = 60): array
    {
        $stmt = $this->db()->prepare(
            'SELECT ' . $this->columns() . ', (SELECT MIN(ST_Distance_Sphere(b.location, lp.location))
                FROM landmark_points lp WHERE lp.landmark_id = :landmark) AS distance_m
             ' . $this->from() . '
             WHERE ' . self::liveWhere() . ' AND ' . $this->spatial->within('b.location', ':bbox') . '
             HAVING distance_m <= :radius
             ORDER BY distance_m, l.last_verified_at DESC
             LIMIT ' . max(1, min($limit, 500))
        );
        $stmt->execute([
            'landmark' => $landmarkId,
            'live_cutoff' => Time::toDb($cutoff),
            'bbox' => $this->spatial->boxWkt($box),
            'radius' => $radiusM,
        ]);

        return array_values(array_map(fn (array $row): array => [
            'listing' => $this->hydrate($row),
            'distance_m' => (int) round((float) $row['distance_m']),
        ], $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** Detail page row — any status; the page decides what a non-live listing shows. */
    public function findByPublicId(string $publicId): ?Listing
    {
        $stmt = $this->db()->prepare(
            'SELECT ' . $this->columns() . ' ' . $this->from() . '
             WHERE l.public_id = :id AND l.deleted_at IS NULL'
        );
        $stmt->execute(['id' => $publicId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row, true) : null;
    }

    /**
     * The caretaker's own listing, or null: another account's id looks exactly like a
     * missing one, so the caretaker pages never confirm which ids exist.
     */
    public function findOwned(string $publicId, int $caretakerId): ?Listing
    {
        $stmt = $this->db()->prepare(
            'SELECT ' . $this->columns() . ' ' . $this->from() . '
             WHERE l.public_id = :id AND b.caretaker_user_id = :uid AND l.deleted_at IS NULL'
        );
        $stmt->execute(['id' => $publicId, 'uid' => $caretakerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    /** @return list<Listing> */
    public function forCaretaker(int $userId): array
    {
        $stmt = $this->db()->prepare(
            'SELECT ' . $this->columns() . ' ' . $this->from() . '
             WHERE b.caretaker_user_id = :uid AND l.deleted_at IS NULL
             ORDER BY l.created_at DESC'
        );
        $stmt->execute(['uid' => $userId]);

        return array_values(array_map($this->hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    public function create(
        string $publicId,
        int $buildingId,
        int $categoryId,
        string $statusCode,
        ListingData $data,
        int $actorId,
        DateTimeImmutable $now,
        bool $fieldVerified,
    ): Listing {
        $this->db()->prepare(
            'INSERT INTO listings
                (public_id, building_id, category_id, status_id, floor, rent, deposit_months,
                 water_deposit, power_deposit, agent_fee, viewing_fee, power_type_id, has_three_phase,
                 frontage_m, description, posted_by, last_verified_at, went_live_at, field_verified_at, created_at, created_by)
             VALUES
                (:public_id, :building, :category, :status, :floor, :rent, :deposit_months,
                 :water_deposit, :power_deposit, :agent_fee, :viewing_fee, :power_type, :three_phase,
                 :frontage, :description, :posted_by, :verified_at, :went_live_at, :field_verified_at, :now, :actor)'
        )->execute([
            'public_id' => $publicId,
            'building' => $buildingId,
            'category' => $categoryId,
            'status' => $this->lookups->id(LookupTable::LISTING_STATUSES, $statusCode),
            'floor' => $data->floor,
            'rent' => $data->rent,
            'deposit_months' => $data->depositMonths,
            'water_deposit' => $data->waterDeposit,
            'power_deposit' => $data->powerDeposit,
            'agent_fee' => $data->agentFee,
            'viewing_fee' => $data->viewingFee,
            'power_type' => $data->powerTypeId,
            'three_phase' => $data->hasThreePhase ? 1 : 0,
            'frontage' => $data->frontageM,
            'description' => $data->description,
            'posted_by' => $actorId,
            'verified_at' => Time::toDb($now),
            'went_live_at' => $statusCode === 'active' ? Time::toDb($now) : null,
            'field_verified_at' => $fieldVerified ? Time::toDb($now) : null,
            'now' => Time::toDb($now),
            'actor' => $actorId,
        ]);

        $listing = $this->find((int) $this->db()->lastInsertId());
        assert($listing instanceof Listing);

        return $listing;
    }

    /** Rewrite the editable fields; building, status and verification stamps are untouched. */
    public function update(Listing $listing, int $categoryId, ListingData $data, int $actorId, DateTimeImmutable $now): Listing
    {
        $this->db()->prepare(
            'UPDATE listings SET
                category_id = :category,
                floor = :floor,
                rent = :rent,
                deposit_months = :deposit_months,
                water_deposit = :water_deposit,
                power_deposit = :power_deposit,
                agent_fee = :agent_fee,
                viewing_fee = :viewing_fee,
                power_type_id = :power_type,
                has_three_phase = :three_phase,
                frontage_m = :frontage,
                description = :description,
                updated_at = :now,
                updated_by = :actor
             WHERE id = :id'
        )->execute([
            'category' => $categoryId,
            'floor' => $data->floor,
            'rent' => $data->rent,
            'deposit_months' => $data->depositMonths,
            'water_deposit' => $data->waterDeposit,
            'power_deposit' => $data->powerDeposit,
            'agent_fee' => $data->agentFee,
            'viewing_fee' => $data->viewingFee,
            'power_type' => $data->powerTypeId,
            'three_phase' => $data->hasThreePhase ? 1 : 0,
            'frontage' => $data->frontageM,
            'description' => $data->description,
            'now' => Time::toDb($now),
            'actor' => $actorId,
            'id' => $listing->id,
        ]);

        $fresh = $this->find($listing->id);
        assert($fresh instanceof Listing);

        return $fresh;
    }

    /** Attach one processed upload as a photo (storage_key = the upload's result key). */
    public function addPhoto(int $listingId, int $storageDriverId, string $storageKey, ?int $width, ?int $height, ?int $bytes, ?string $phashHex, ?float $gpsLat, ?float $gpsLng, int $sortOrder, DateTimeImmutable $now): void
    {
        $this->db()->prepare(
            'INSERT INTO listing_photos
                (listing_id, storage_driver_id, storage_key, mime, bytes, width, height, phash, gps_lat, gps_lng, sort_order, created_at)
             VALUES
                (:listing, :driver, :key, :mime, :bytes, :width, :height,
                 ' . ($phashHex !== null ? 'CAST(CONV(:phash, 16, 10) AS UNSIGNED)' : 'NULL') . ',
                 :gps_lat, :gps_lng, :sort, :now)'
        )->execute([
            'listing' => $listingId,
            'driver' => $storageDriverId,
            'key' => $storageKey,
            'mime' => 'image/webp',
            'bytes' => $bytes,
            'width' => $width,
            'height' => $height,
            // Every placeholder is always in the SQL except :phash, so only it may be left out:
            // dropping a null GPS here used to fail every upload whose EXIF had no location.
            'gps_lat' => $gpsLat,
            'gps_lng' => $gpsLng,
            'sort' => $sortOrder,
            'now' => Time::toDb($now),
        ] + ($phashHex !== null ? ['phash' => $phashHex] : []));
    }

    /**
     * Photo rows for the edit form (id is what remove_photos[] posts back).
     *
     * @return list<array{id: int, storage_key: string}>
     */
    public function photosForEdit(int $listingId): array
    {
        $stmt = $this->db()->prepare('SELECT id, storage_key FROM listing_photos WHERE listing_id = :id ORDER BY sort_order, id');
        $stmt->execute(['id' => $listingId]);

        return array_values(array_map(
            static fn (array $r): array => ['id' => (int) $r['id'], 'storage_key' => (string) $r['storage_key']],
            $stmt->fetchAll(PDO::FETCH_ASSOC),
        ));
    }

    /**
     * Drop the ticked photos. Ids are bound to the listing so a forged id cannot
     * strip photos off someone else's unit. Returns how many rows went.
     *
     * @param list<int> $photoIds
     */
    public function removePhotos(int $listingId, array $photoIds): int
    {
        if ($photoIds === []) {
            return 0;
        }
        $in = implode(',', array_unique(array_map('intval', $photoIds)));
        $stmt = $this->db()->prepare('DELETE FROM listing_photos WHERE listing_id = :id AND id IN (' . $in . ')');
        $stmt->execute(['id' => $listingId]);

        return $stmt->rowCount();
    }

    /**
     * Photo rows on a storage driver (storage:move drains them).
     *
     * @return list<array{id: int, storage_key: string}>
     */
    public function photosOnDriver(int $driverId, int $limit): array
    {
        $stmt = $this->db()->prepare('SELECT id, storage_key FROM listing_photos WHERE storage_driver_id = :d ORDER BY id LIMIT ' . max(1, $limit));
        $stmt->execute(['d' => $driverId]);

        /** @var list<array{id: int, storage_key: string}> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function setPhotoDriver(int $photoId, int $driverId): void
    {
        $this->db()->prepare('UPDATE listing_photos SET storage_driver_id = :d WHERE id = :id')
            ->execute(['d' => $driverId, 'id' => $photoId]);
    }

    /** Renewal resets last_verified_at; M13 calls this after a YES answer. */
    public function markVerified(int $listingId, DateTimeImmutable $at): void
    {
        // A weekly confirmation of a live unit keeps went_live_at; a lapsed one coming back moves it.
        [$live, $params] = $this->wentLive($at);
        $this->db()->prepare("UPDATE listings SET {$live}, last_verified_at = :at WHERE id = :id")
            ->execute(['at' => Time::toDb($at), 'id' => $listingId] + $params);
    }

    /**
     * The SET fragment that stamps went_live_at = now when the row was NOT live before this
     * UPDATE (design §16). It must come first in the SET list: MySQL and MariaDB assign left
     * to right, so it reads the old status and last_verified_at.
     *
     * @return array{0: string, 1: array<string, int|string>}
     */
    private function wentLive(DateTimeImmutable $now): array
    {
        return [
            'went_live_at = CASE WHEN status_id = :wl_active AND last_verified_at >= :wl_cutoff THEN went_live_at ELSE :wl_now END',
            [
                'wl_active' => $this->lookups->id(LookupTable::LISTING_STATUSES, 'active'),
                'wl_cutoff' => Time::toDb($now->modify('-' . Listing::LIVE_DAYS . ' days')),
                'wl_now' => Time::toDb($now),
            ],
        ];
    }

    /** Two "taken" reports (M14): hidden from the map until the caretaker answers. */
    public function markDisputed(int $listingId, DateTimeImmutable $now): void
    {
        $this->db()->prepare(
            'UPDATE listings SET status_id = :status, disputed_at = :at, updated_at = :now WHERE id = :id'
        )->execute([
            'status' => $this->lookups->id(LookupTable::LISTING_STATUSES, 'disputed'),
            'at' => Time::toDb($now),
            'now' => Time::toDb($now),
            'id' => $listingId,
        ]);
    }

    /** The caretaker answered the dispute: back to active and confirmed now, or taken. */
    public function settleDispute(int $listingId, bool $stillVacant, ?int $actorId, DateTimeImmutable $now): void
    {
        [$live, $params] = $stillVacant ? $this->wentLive($now) : ['', []];
        $this->db()->prepare(
            'UPDATE listings SET ' . ($stillVacant ? $live . ', ' : '') . 'status_id = :status, disputed_at = NULL, updated_at = :now, updated_by = :actor'
            . ($stillVacant ? ', last_verified_at = :verified' : '') . ' WHERE id = :id'
        )->execute([
            'status' => $this->lookups->id(LookupTable::LISTING_STATUSES, $stillVacant ? 'active' : 'taken'),
            'now' => Time::toDb($now),
            'actor' => $actorId,
            'id' => $listingId,
        ] + ($stillVacant ? ['verified' => Time::toDb($now)] : []) + $params);
    }

    /** A renter reported a viewing fee: the Free viewing badge goes. True only the first time. */
    public function flagViewingFee(int $listingId, DateTimeImmutable $now): bool
    {
        $stmt = $this->db()->prepare(
            'UPDATE listings SET viewing_fee_reported_at = :at WHERE id = :id AND viewing_fee_reported_at IS NULL'
        );
        $stmt->execute(['at' => Time::toDb($now), 'id' => $listingId]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Serialises one poster's concurrent posts: call inside the create transaction,
     * before counting, so two parallel requests cannot both pass the daily cap.
     */
    public function lockPoster(int $userId): void
    {
        $this->db()->prepare('SELECT id FROM users WHERE id = :id FOR UPDATE')->execute(['id' => $userId]);
    }

    /**
     * Listings this user posted since $since, deleted ones included (deleting does not
     * refund the cap), plus when the oldest of them was posted.
     *
     * @return array{count: int, oldest: ?DateTimeImmutable}
     */
    public function postedSince(int $userId, DateTimeImmutable $since): array
    {
        $stmt = $this->db()->prepare(
            'SELECT COUNT(*) AS n, MIN(created_at) AS oldest FROM listings WHERE posted_by = :user AND created_at >= :since'
        );
        $stmt->execute(['user' => $userId, 'since' => Time::toDb($since)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $oldest = is_array($row) && is_string($row['oldest'] ?? null) ? Time::fromDb($row['oldest']) : null;

        return ['count' => is_array($row) ? (int) $row['n'] : 0, 'oldest' => $oldest];
    }

    /** Consent YES arrived: a field-onboarded listing goes live with the Field verified badge. */
    public function activateFieldVerified(int $listingId, DateTimeImmutable $at): void
    {
        [$live, $params] = $this->wentLive($at);
        $this->db()->prepare(
            "UPDATE listings SET {$live}, status_id = :status, last_verified_at = :verified, field_verified_at = :field WHERE id = :id"
        )->execute([
            'status' => $this->lookups->id(LookupTable::LISTING_STATUSES, 'active'),
            'verified' => Time::toDb($at),
            'field' => Time::toDb($at),
            'id' => $listingId,
        ] + $params);
    }

    public function setStatus(int $listingId, string $statusCode, int $actorId, DateTimeImmutable $now): void
    {
        // Approval (pending_review → active) is a unit going live; other changes are not.
        [$live, $params] = $statusCode === 'active' ? $this->wentLive($now) : ['', []];
        $this->db()->prepare(
            'UPDATE listings SET ' . ($live === '' ? '' : $live . ', ') . 'status_id = :status, updated_at = :now, updated_by = :actor WHERE id = :id'
        )->execute([
            'status' => $this->lookups->id(LookupTable::LISTING_STATUSES, $statusCode),
            'now' => Time::toDb($now),
            'actor' => $actorId,
            'id' => $listingId,
        ] + $params);
    }

    /** Any undeleted listing by its internal id, photos included (alerts need the first one). */
    public function findById(int $id): ?Listing
    {
        return $this->find($id);
    }

    private function find(int $id): ?Listing
    {
        $stmt = $this->db()->prepare('SELECT ' . $this->columns() . ' ' . $this->from() . ' WHERE l.id = :id AND l.deleted_at IS NULL');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row, true) : null;
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row, bool $withPhotos = false): Listing
    {
        $id = (int) $row['id'];

        return new Listing(
            $id,
            (string) $row['public_id'],
            (int) $row['building_id'],
            (string) $row['building_name'],
            (int) $row['area_id'],
            (string) $row['area_name'],
            isset($row['area_slug']) ? (string) $row['area_slug'] : null,
            new GeoPoint((float) $row['lat'], (float) $row['lng']),
            (string) $row['category_code'],
            (string) $row['category_label'],
            (string) $row['kind_code'],
            (string) $row['status_code'],
            isset($row['floor']) ? (string) $row['floor'] : null,
            (int) $row['rent'],
            (int) $row['deposit_months'],
            (int) $row['water_deposit'],
            (int) $row['power_deposit'],
            (int) $row['agent_fee'],
            (int) $row['viewing_fee'],
            isset($row['power_type_code']) ? (string) $row['power_type_code'] : null,
            (bool) $row['has_three_phase'],
            isset($row['frontage_m']) ? (float) $row['frontage_m'] : null,
            isset($row['description']) ? (string) $row['description'] : null,
            isset($row['posted_by']) ? (int) $row['posted_by'] : null,
            isset($row['last_verified_at']) ? Time::fromDb((string) $row['last_verified_at']) : null,
            isset($row['field_verified_at']) ? Time::fromDb((string) $row['field_verified_at']) : null,
            // The list/map card only needs the cover, which the SELECT already carries (no N+1).
            $withPhotos ? $this->photoKeys($id) : (isset($row['first_photo']) ? [(string) $row['first_photo']] : []),
            isset($row['viewing_fee_reported_at']) ? Time::fromDb((string) $row['viewing_fee_reported_at']) : null,
        );
    }

    /** @return list<string> */
    private function photoKeys(int $listingId): array
    {
        $stmt = $this->db()->prepare('SELECT storage_key FROM listing_photos WHERE listing_id = :id ORDER BY sort_order, id');
        $stmt->execute(['id' => $listingId]);

        return array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    private function db(): PDO
    {
        if ($this->db instanceof Closure) {
            $this->db = ($this->db)();
        }

        return $this->db;
    }
}
