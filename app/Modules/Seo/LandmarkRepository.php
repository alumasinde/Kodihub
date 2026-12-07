<?php

declare(strict_types=1);

namespace App\Modules\Seo;

use App\Shared\Lookups\LookupTable;
use App\Shared\Support\Geo\GeoPoint;
use App\Shared\Support\Geo\SpatialSql;
use App\Shared\Support\Time;
use App\Shared\Support\Transactional;
use Closure;
use DateTimeImmutable;
use PDO;

/** landmarks + landmark_points (S3). Points go through SpatialSql only. */
final class LandmarkRepository
{
    use Transactional;

    private const COLUMNS = 'm.id, m.slug, m.name, t.code AS type_code, t.label AS type_label, m.area_id, m.radius_m,
        m.intro, m.meta_description, m.slug_locked, m.live_count, m.indexable, m.indexed_since, m.zero_since,
        m.published_at, m.version';

    private const FROM = 'FROM landmarks m JOIN ' . LookupTable::LANDMARK_TYPES . ' t ON t.id = m.landmark_type_id';

    /** @param PDO|Closure(): PDO $db */
    public function __construct(
        private PDO|Closure $db,
        private readonly SpatialSql $spatial,
    ) {
    }

    public function find(int $id, bool $lock = false): ?Landmark
    {
        return $this->one('m.id = :v', $id, $lock);
    }

    public function findBySlug(string $slug): ?Landmark
    {
        return Slug::isValid($slug) ? $this->one('m.slug = :v', $slug) : null;
    }

    public function slugTaken(string $slug, ?int $exceptId = null): bool
    {
        $stmt = $this->db()->prepare('SELECT COUNT(*) FROM landmarks WHERE slug = :s AND id <> :id');
        $stmt->execute(['s' => $slug, 'id' => $exceptId ?? 0]);

        return (int) $stmt->fetchColumn() > 0;
    }

    /** @return list<Landmark> Published only unless $all, by name. */
    public function all(bool $all = false): array
    {
        $stmt = $this->db()->query(
            'SELECT ' . self::COLUMNS . ' ' . self::FROM . ($all ? '' : ' WHERE m.published_at IS NOT NULL') . ' ORDER BY m.name'
        );
        $rows = $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC);
        $points = $this->pointsFor(array_values(array_map(static fn (array $r): int => (int) $r['id'], $rows)));

        return array_values(array_map(fn (array $r): Landmark => $this->hydrate($r, $points[(int) $r['id']] ?? []), $rows));
    }

    /** @param list<GeoPoint> $points */
    public function create(string $slug, string $name, int $typeId, ?int $areaId, int $radiusM, ?string $intro, ?string $meta, array $points, int $by, DateTimeImmutable $now): int
    {
        $this->db()->prepare(
            'INSERT INTO landmarks (slug, name, landmark_type_id, area_id, radius_m, intro, meta_description, created_at, created_by)
             VALUES (:slug, :name, :type, :area, :radius, :intro, :meta, :now, :by)'
        )->execute([
            'slug' => $slug, 'name' => $name, 'type' => $typeId, 'area' => $areaId, 'radius' => $radiusM,
            'intro' => $intro, 'meta' => $meta, 'now' => Time::toDb($now), 'by' => $by,
        ]);
        $id = (int) $this->db()->lastInsertId();
        $this->replacePoints($id, $points);

        return $id;
    }

    /** @param list<GeoPoint> $points */
    public function update(int $id, string $slug, string $name, int $typeId, ?int $areaId, int $radiusM, ?string $intro, ?string $meta, array $points, int $by, DateTimeImmutable $now): void
    {
        $this->db()->prepare(
            'UPDATE landmarks SET slug = :slug, name = :name, landmark_type_id = :type, area_id = :area, radius_m = :radius,
                intro = :intro, meta_description = :meta, version = version + 1, updated_at = :now, updated_by = :by
             WHERE id = :id'
        )->execute([
            'slug' => $slug, 'name' => $name, 'type' => $typeId, 'area' => $areaId, 'radius' => $radiusM,
            'intro' => $intro, 'meta' => $meta, 'now' => Time::toDb($now), 'by' => $by, 'id' => $id,
        ]);
        $this->replacePoints($id, $points);
    }

    /** Publishing locks the slug: a live URL never moves. */
    public function setPublished(int $id, bool $published, int $by, DateTimeImmutable $now): void
    {
        $this->db()->prepare(
            'UPDATE landmarks SET published_at = :pub, slug_locked = IF(:lock = 1, 1, slug_locked),
                version = version + 1, updated_at = :now, updated_by = :by
             WHERE id = :id'
        )->execute([
            'pub' => $published ? Time::toDb($now) : null,
            'lock' => $published ? 1 : 0,
            'now' => Time::toDb($now),
            'by' => $by,
            'id' => $id,
        ]);
    }

    public function saveCount(int $id, int $liveCount, bool $indexable, ?DateTimeImmutable $indexedSince, ?DateTimeImmutable $zeroSince, DateTimeImmutable $now): void
    {
        $this->db()->prepare(
            'UPDATE landmarks SET live_count = :n, indexable = :ix, indexed_since = :since, zero_since = :zero, refreshed_at = :now
             WHERE id = :id'
        )->execute([
            'n' => $liveCount,
            'ix' => $indexable ? 1 : 0,
            'since' => $indexedSince === null ? null : Time::toDb($indexedSince),
            'zero' => $zeroSince === null ? null : Time::toDb($zeroSince),
            'now' => Time::toDb($now),
            'id' => $id,
        ]);
    }

    /** @param list<GeoPoint> $points */
    private function replacePoints(int $id, array $points): void
    {
        $this->db()->prepare('DELETE FROM landmark_points WHERE landmark_id = :id')->execute(['id' => $id]);
        $insert = $this->db()->prepare(
            'INSERT INTO landmark_points (landmark_id, location, sort_order)
             VALUES (:id, ' . $this->spatial->geometryFromText(':wkt') . ', :sort)'
        );
        foreach ($points as $i => $p) {
            $insert->execute(['id' => $id, 'wkt' => $this->spatial->pointWkt($p), 'sort' => $i]);
        }
    }

    /**
     * @param list<int> $ids
     * @return array<int, list<GeoPoint>>
     */
    private function pointsFor(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $stmt = $this->db()->query(
            'SELECT landmark_id, ' . $this->spatial->latitude('location') . ' AS lat, '
            . $this->spatial->longitude('location') . ' AS lng
             FROM landmark_points WHERE landmark_id IN (' . implode(',', array_map('intval', $ids)) . ')
             ORDER BY landmark_id, sort_order, id'
        );
        $out = [];
        foreach ($stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['landmark_id']][] = new GeoPoint((float) $row['lat'], (float) $row['lng']);
        }

        return $out;
    }

    private function one(string $where, int|string $value, bool $lock = false): ?Landmark
    {
        $stmt = $this->db()->prepare(
            'SELECT ' . self::COLUMNS . ' ' . self::FROM . ' WHERE ' . $where . ' LIMIT 1' . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute(['v' => $value]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return $this->hydrate($row, $this->pointsFor([(int) $row['id']])[(int) $row['id']] ?? []);
    }

    /**
     * @param array<string, mixed> $row
     * @param list<GeoPoint> $points
     */
    private function hydrate(array $row, array $points): Landmark
    {
        $date = static fn (mixed $v): ?DateTimeImmutable => $v === null ? null : Time::fromDb((string) $v);

        return new Landmark(
            (int) $row['id'],
            (string) $row['slug'],
            (string) $row['name'],
            (string) $row['type_code'],
            (string) $row['type_label'],
            $row['area_id'] === null ? null : (int) $row['area_id'],
            (int) $row['radius_m'],
            $row['intro'] === null ? null : (string) $row['intro'],
            $row['meta_description'] === null ? null : (string) $row['meta_description'],
            (bool) $row['slug_locked'],
            (int) $row['live_count'],
            (bool) $row['indexable'],
            $date($row['indexed_since']),
            $date($row['zero_since']),
            $date($row['published_at']),
            (int) $row['version'],
            $points,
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
