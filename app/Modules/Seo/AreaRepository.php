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
        p.slug AS parent_slug, a.centre_lat, a.centre_lng, a.radius_m, a.guide, a.is_active';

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

    /**
     * An area by its own slug or by an alias slug ("kitusuru" -> Kitisuru). isAlias tells
     * a landing page to 301 to the area's own URL.
     *
     * @return array{area: Area, isAlias: bool}|null
     */
    public function resolveSlug(string $slug): ?array
    {
        if (!Slug::isValid($slug)) {
            return null;
        }
        $area = $this->one('a.slug = :v', $slug);
        if ($area !== null) {
            return ['area' => $area, 'isAlias' => false];
        }
        $area = $this->one('a.id = (SELECT x.area_id FROM area_aliases x WHERE x.slug = :v)', $slug);

        return $area === null ? null : ['area' => $area, 'isAlias' => true];
    }

    /** @return array<int, list<string>> Area id => alias names, for search. */
    public function aliasNames(): array
    {
        $stmt = $this->db()->query('SELECT area_id, name FROM area_aliases ORDER BY name');
        $out = [];
        foreach ($stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['area_id']][] = (string) $row['name'];
        }

        return $out;
    }

    /**
     * The building form's picker: one group per area (hub) with the hub first, then its
     * estates; groups ordered by county, then the catalog's order. `search` holds the
     * lowercased name, parent and aliases for the type-to-filter box.
     *
     * @return list<array{label: string, options: list<array{slug: string, label: string, search: string, id: int}>}>
     */
    public function pickerGroups(): array
    {
        $aliases = $this->aliasNames();
        $option = static fn (Area $a, string $label): array => [
            'slug' => $a->slug,
            'label' => $label,
            'search' => mb_strtolower(implode(' ', [$a->name, $a->parentName ?? '', ...($aliases[$a->id] ?? [])])),
            'id' => $a->id,
        ];

        $groups = [];
        $estates = [];
        foreach ($this->selectable() as $area) {
            if ($area->level === 'estate' && $area->parentId !== null) {
                $estates[$area->parentId][] = $area;
            } elseif ($area->level === 'town') {
                $groups[$area->id] = ['town' => $area, 'county' => $area->parentName ?? ''];
            }
        }

        $out = [];
        foreach ($groups as $id => ['town' => $town, 'county' => $county]) {
            $options = [$option($town, $town->name . ' (all of it)')];
            foreach ($estates[$id] ?? [] as $estate) {
                $options[] = $option($estate, $estate->name);
            }
            $out[] = ['label' => $town->name . ' — ' . $county, 'options' => $options];
        }

        return $out;
    }

    /** Direct child ids — a town's estates. Landing pages scope listings to area + children. */
    /** @return list<int> */
    public function childIds(int $parentId): array
    {
        $stmt = $this->db()->prepare('SELECT id FROM areas WHERE parent_id = :p AND is_active = 1');
        $stmt->execute(['p' => $parentId]);

        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** parent_id => child ids for every active child — one query for batch refresh. */
    /** @return array<int, list<int>> */
    public function activeChildMap(): array
    {
        $stmt = $this->db()->query('SELECT parent_id, id FROM areas WHERE parent_id IS NOT NULL AND is_active = 1');
        $map = [];
        foreach ($stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(int) $row['parent_id']][] = (int) $row['id'];
        }

        return $map;
    }

    /** Active children (a town's estates), for area-guide links. */
    /** @return list<Area> */
    public function children(int $parentId): array
    {
        $stmt = $this->db()->prepare(
            'SELECT ' . self::COLUMNS . ' ' . self::FROM . '
             WHERE a.parent_id = :p AND a.is_active = 1 ORDER BY a.sort_order, a.name'
        );
        $stmt->execute(['p' => $parentId]);

        return array_values(array_map($this->hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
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
            isset($row['parent_slug']) ? (string) $row['parent_slug'] : null,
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
