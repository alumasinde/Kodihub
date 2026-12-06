<?php

declare(strict_types=1);

namespace App\Modules\Seo;

use App\Shared\Support\Geo\GeoPoint;
use Closure;
use PDO;

/** The areas table. Read-mostly; areas change only from admin (M17). */
final class AreaRepository
{
    private const COLUMNS = 'a.id, a.parent_id, l.code AS level, a.slug, a.name, p.name AS parent_name,
        a.centre_lat, a.centre_lng, a.radius_m, a.guide, a.is_active';

    private const FROM = 'FROM areas a
        JOIN area_levels l ON l.id = a.area_level_id
        LEFT JOIN areas p ON p.id = a.parent_id';

    /** @param PDO|Closure(): PDO $db */
    public function __construct(private PDO|Closure $db)
    {
    }

    public function findById(int $id): ?Area
    {
        return $this->one('a.id = :v', $id);
    }

    public function findBySlug(string $slug): ?Area
    {
        return Slug::isValid($slug) ? $this->one('a.slug = :v', $slug) : null;
    }

    /**
     * Active towns and estates, for the building form's picker.
     *
     * @return list<Area>
     */
    public function selectable(): array
    {
        $levels = implode(', ', array_map(static fn (string $l): string => "'{$l}'", Area::SELECTABLE_LEVELS));
        $stmt = $this->db()->query(
            'SELECT ' . self::COLUMNS . ' ' . self::FROM . "
             WHERE a.is_active = 1 AND l.code IN ({$levels})
             ORDER BY p.sort_order, p.name, a.sort_order, a.name"
        );

        return $stmt === false ? [] : array_values(array_map($this->hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** @return list<Area> Every area, active or not, parents before children. */
    public function all(): array
    {
        $stmt = $this->db()->query(
            'SELECT ' . self::COLUMNS . ' ' . self::FROM . ' ORDER BY a.parent_id IS NOT NULL, a.sort_order, a.name'
        );

        return $stmt === false ? [] : array_values(array_map($this->hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    private function one(string $where, int|string $value): ?Area
    {
        $stmt = $this->db()->prepare('SELECT ' . self::COLUMNS . ' ' . self::FROM . ' WHERE ' . $where . ' LIMIT 1');
        $stmt->execute(['v' => $value]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): Area
    {
        $hasCentre = $row['centre_lat'] !== null && $row['centre_lng'] !== null;

        return new Area(
            (int) $row['id'],
            $row['parent_id'] === null ? null : (int) $row['parent_id'],
            (string) $row['level'],
            (string) $row['slug'],
            (string) $row['name'],
            $row['parent_name'] === null ? null : (string) $row['parent_name'],
            $hasCentre ? new GeoPoint((float) $row['centre_lat'], (float) $row['centre_lng']) : null,
            $row['radius_m'] === null ? null : (int) $row['radius_m'],
            $row['guide'] === null ? null : (string) $row['guide'],
            (bool) $row['is_active'],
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
