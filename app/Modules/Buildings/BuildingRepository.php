<?php

declare(strict_types=1);

namespace App\Modules\Buildings;

use App\Shared\Lookups\LookupTable;
use App\Shared\Support\Geo\GeoPoint;
use App\Shared\Support\Geo\SpatialSql;
use App\Shared\Support\Time;
use App\Shared\Support\Transactional;
use Closure;
use DateTimeImmutable;
use PDO;

final class BuildingRepository
{
    use Transactional;

    /** @param PDO|Closure(): PDO $db */
    public function __construct(
        private PDO|Closure $db,
        private readonly SpatialSql $spatial,
    ) {
    }

    private function columns(): string
    {
        return 'b.id, b.public_id, b.name, '
            . $this->spatial->latitude('b.location') . ' AS lat, '
            . $this->spatial->longitude('b.location') . ' AS lng, '
            . 'b.area_id, a.name AS area_name, b.street, b.caretaker_user_id, b.water_source_id, b.water_days_per_week,
               b.has_gate, b.has_guard, b.has_cctv, b.has_parking, b.updated_at';
    }

    public function findByPublicId(string $publicId): ?Building
    {
        $stmt = $this->db()->prepare(
            'SELECT ' . $this->columns() . ' FROM buildings b JOIN areas a ON a.id = b.area_id WHERE b.public_id = :id AND b.deleted_at IS NULL'
        );
        $stmt->execute(['id' => $publicId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    /** Internal id for queue jobs; public ids for URLs. */
    public function findById(int $id): ?Building
    {
        return $this->find($id);
    }

    /** @return list<Building> */
    public function forCaretaker(int $userId): array
    {
        $stmt = $this->db()->prepare(
            'SELECT ' . $this->columns() . ' FROM buildings b JOIN areas a ON a.id = b.area_id
             WHERE b.caretaker_user_id = :uid AND b.deleted_at IS NULL
             ORDER BY b.created_at DESC'
        );
        $stmt->execute(['uid' => $userId]);

        return array_values(array_map($this->hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    public function create(string $publicId, BuildingData $data, int $caretakerUserId, int $actorId, DateTimeImmutable $now): Building
    {
        $this->db()->prepare(
            'INSERT INTO buildings
                (public_id, name, location, area_id, street, caretaker_user_id,
                 water_source_id, water_days_per_week, has_gate, has_guard, has_cctv, has_parking,
                 created_at, created_by)
             VALUES
                (:public_id, :name, ' . $this->spatial->geometryFromText(':location') . ', :area_id, :street, :caretaker,
                 :water_source, :water_days, :gate, :guard, :cctv, :parking,
                 :now, :actor)'
        )->execute([
            'public_id' => $publicId,
            'name' => $data->name,
            'location' => $this->spatial->pointWkt($data->location),
            'area_id' => $data->areaId,
            'street' => $data->street,
            'caretaker' => $caretakerUserId,
            'water_source' => $data->waterSourceId,
            'water_days' => $data->waterDaysPerWeek,
            'gate' => $data->hasGate ? 1 : 0,
            'guard' => $data->hasGuard ? 1 : 0,
            'cctv' => $data->hasCctv ? 1 : 0,
            'parking' => $data->hasParking ? 1 : 0,
            'now' => Time::toDb($now),
            'actor' => $actorId,
        ]);

        $id = (int) $this->db()->lastInsertId();
        $building = $this->find($id);
        assert($building instanceof Building);

        return $building;
    }

    public function update(Building $building, BuildingData $data, int $actorId, DateTimeImmutable $now): Building
    {
        $this->db()->prepare(
            'UPDATE buildings SET
                name = :name,
                location = ' . $this->spatial->geometryFromText(':location') . ',
                area_id = :area_id,
                street = :street,
                water_source_id = :water_source,
                water_days_per_week = :water_days,
                has_gate = :gate,
                has_guard = :guard,
                has_cctv = :cctv,
                has_parking = :parking,
                updated_at = :now,
                updated_by = :actor
             WHERE id = :id'
        )->execute([
            'name' => $data->name,
            'location' => $this->spatial->pointWkt($data->location),
            'area_id' => $data->areaId,
            'street' => $data->street,
            'water_source' => $data->waterSourceId,
            'water_days' => $data->waterDaysPerWeek,
            'gate' => $data->hasGate ? 1 : 0,
            'guard' => $data->hasGuard ? 1 : 0,
            'cctv' => $data->hasCctv ? 1 : 0,
            'parking' => $data->hasParking ? 1 : 0,
            'now' => Time::toDb($now),
            'actor' => $actorId,
            'id' => $building->id,
        ]);

        $fresh = $this->find($building->id);
        assert($fresh instanceof Building);

        return $fresh;
    }

    /** Replace the building's fibre provider pivot rows. */
    /** @param list<int> $providerIds */
    public function setFibreProviders(int $buildingId, array $providerIds): void
    {
        $db = $this->db();
        $db->prepare('DELETE FROM building_fibre_providers WHERE building_id = :id')->execute(['id' => $buildingId]);

        $insert = $db->prepare(
            'INSERT INTO building_fibre_providers (building_id, fibre_provider_id) VALUES (:b, :p)'
        );
        foreach ($providerIds as $providerId) {
            $insert->execute(['b' => $buildingId, 'p' => $providerId]);
        }
    }

    /** Nearest place of a type to a point, for the distance job. */
    /** @return array{id: int, name: string, distance_m: int}|null */
    public function nearestPlace(GeoPoint $point, int $placeTypeId): ?array
    {
        // ST_Distance_Sphere is identical on MySQL 8 and MariaDB; coarser MBR first via spatial index is overkill at this scale.
        $stmt = $this->db()->prepare(
            'SELECT p.id, p.name,
                    ROUND(ST_Distance_Sphere(p.location, ' . $this->spatial->geometryFromText(':point') . ')) AS distance_m
             FROM places p
             WHERE p.place_type_id = :type AND p.deleted_at IS NULL
             ORDER BY distance_m
             LIMIT 1'
        );
        $stmt->execute([
            'type' => $placeTypeId,
            'point' => $this->spatial->pointWkt($point),
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row)
            ? ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'distance_m' => (int) $row['distance_m']]
            : null;
    }

    /** Store one nearest-place result (rerun-safe: one row per building+place). */
    public function savePlaceDistance(int $buildingId, int $placeTypeId, int $placeId, int $distanceM): void
    {
        $this->db()->prepare(
            'INSERT INTO building_place_distances (building_id, place_type_id, place_id, distance_m)
             VALUES (:b, :t, :p, :d)
             ON DUPLICATE KEY UPDATE place_type_id = :t2, distance_m = :d2'
        )->execute(['b' => $buildingId, 't' => $placeTypeId, 'p' => $placeId, 'd' => $distanceM, 't2' => $placeTypeId, 'd2' => $distanceM]);
    }

    /** Drop distance rows that are no longer the nearest of their type (a place moved/was added). */
    /** @param list<int> $keepPlaceIds */
    public function pruneStalePlaceDistances(int $buildingId, array $keepPlaceIds): void
    {
        $db = $this->db();
        if ($keepPlaceIds === []) {
            $db->prepare('DELETE FROM building_place_distances WHERE building_id = :b')->execute(['b' => $buildingId]);
            return;
        }
        $marks = implode(',', array_map('intval', $keepPlaceIds));
        $db->exec("DELETE FROM building_place_distances WHERE building_id = {$buildingId} AND place_id NOT IN ({$marks})");
    }

    /**
     * Units per building for the caretaker's Buildings tab: open (live, hidden or
     * in review) and closed (taken, rejected). Counts only, one query for all.
     *
     * @return array<int, array{open: int, closed: int}> building id => counts
     */
    public function unitCounts(int $caretakerId): array
    {
        $stmt = $this->db()->prepare(
            "SELECT l.building_id,
                    SUM(s.code IN ('taken', 'rejected')) AS closed,
                    SUM(s.code NOT IN ('taken', 'rejected')) AS open
             FROM listings l
             JOIN buildings b ON b.id = l.building_id
             JOIN " . LookupTable::LISTING_STATUSES . ' s ON s.id = l.status_id
             WHERE b.caretaker_user_id = :uid AND b.deleted_at IS NULL AND l.deleted_at IS NULL
             GROUP BY l.building_id'
        );
        $stmt->execute(['uid' => $caretakerId]);

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['building_id']] = ['open' => (int) $row['open'], 'closed' => (int) $row['closed']];
        }

        return $out;
    }

    /** Display rows: "40 m to Ruaka stage". */
    /** @return list<array{place_type: string, place: string, distance_m: int}> */
    public function placeDistances(int $buildingId): array
    {
        $stmt = $this->db()->prepare(
            'SELECT pt.label AS place_type, p.name AS place, d.distance_m
             FROM building_place_distances d
             JOIN places p ON p.id = d.place_id
             JOIN ' . LookupTable::PLACE_TYPES . ' pt ON pt.id = d.place_type_id
             WHERE d.building_id = :b
             ORDER BY d.distance_m'
        );
        $stmt->execute(['b' => $buildingId]);

        /** @var list<array{place_type: string, place: string, distance_m: int}> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function find(int $id): ?Building
    {
        $stmt = $this->db()->prepare('SELECT ' . $this->columns() . ' FROM buildings b JOIN areas a ON a.id = b.area_id WHERE b.id = :id AND b.deleted_at IS NULL');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): Building
    {
        return new Building(
            (int) $row['id'],
            (string) $row['public_id'],
            (string) $row['name'],
            new GeoPoint((float) $row['lat'], (float) $row['lng']),
            (int) $row['area_id'],
            (string) $row['area_name'],
            isset($row['street']) ? (string) $row['street'] : null,
            isset($row['caretaker_user_id']) ? (int) $row['caretaker_user_id'] : null,
            isset($row['water_source_id']) ? (int) $row['water_source_id'] : null,
            isset($row['water_days_per_week']) ? (int) $row['water_days_per_week'] : null,
            (bool) $row['has_gate'],
            (bool) $row['has_guard'],
            (bool) $row['has_cctv'],
            (bool) $row['has_parking'],
            $this->fibreProviderIds((int) $row['id']),
            isset($row['updated_at']) ? (string) $row['updated_at'] : null,
        );
    }

    /** @return list<int> */
    private function fibreProviderIds(int $buildingId): array
    {
        $stmt = $this->db()->prepare('SELECT fibre_provider_id FROM building_fibre_providers WHERE building_id = :id ORDER BY fibre_provider_id');
        $stmt->execute(['id' => $buildingId]);

        return array_map('intval', array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'fibre_provider_id'));
    }

    private function db(): PDO
    {
        if ($this->db instanceof Closure) {
            $this->db = ($this->db)();
        }

        return $this->db;
    }
}
