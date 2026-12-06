<?php

declare(strict_types=1);

namespace App\Modules\Seo;

use App\Modules\Listings\Listing;
use Closure;
use DateTimeImmutable;
use PDO;

/**
 * The seo:refresh job body (design §15): recount live listings per type + area,
 * then let the repository apply the index gate. A town's count includes its estates.
 */
final class SeoRefresh
{
    /** @param PDO|Closure(): PDO $db */
    public function __construct(
        private PDO|Closure $db,
        private readonly SeoVocabulary $vocabulary,
        private readonly AreaRepository $areas,
        private readonly SeoPageRepository $pages,
        private readonly int $minLive,
        private readonly int $dropAfterDays,
    ) {
    }

    /** Recompute every type × selectable-area row. Returns pairs written. */
    public function run(DateTimeImmutable $now): int
    {
        $cutoff = \App\Shared\Support\Time::toDb($now->modify('-' . Listing::LIVE_DAYS . ' days'));
        $stmt = $this->db()->prepare(
            'SELECT b.area_id, c.code AS cat, k.code AS kind,
                    COUNT(*) AS n, MIN(l.rent) AS min_rent, MAX(l.rent) AS max_rent
             FROM listings l
             JOIN buildings b ON b.id = l.building_id AND b.deleted_at IS NULL
             JOIN ' . \App\Shared\Lookups\LookupTable::PROPERTY_CATEGORIES . ' c ON c.id = l.category_id
             JOIN ' . \App\Shared\Lookups\LookupTable::PROPERTY_KINDS . ' k ON k.id = c.kind_id
             JOIN ' . \App\Shared\Lookups\LookupTable::LISTING_STATUSES . ' s ON s.id = l.status_id
             WHERE s.code = \'active\' AND l.deleted_at IS NULL
               AND l.last_verified_at IS NOT NULL AND l.last_verified_at >= :cutoff
             GROUP BY b.area_id, c.code, k.code'
        );
        $stmt->execute(['cutoff' => $cutoff]);

        /** @var array<int, list<array{cat: string, kind: string, n: int, min: int, max: int}>> $byArea */
        $byArea = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $byArea[(int) $row['area_id']][] = [
                'cat' => (string) $row['cat'],
                'kind' => (string) $row['kind'],
                'n' => (int) $row['n'],
                'min' => (int) $row['min_rent'],
                'max' => (int) $row['max_rent'],
            ];
        }

        $types = $this->vocabulary->all();
        $childMap = $this->areas->activeChildMap();
        $pairs = [];
        foreach ($this->areas->selectable() as $area) {
            $scope = [$area->id, ...($childMap[$area->id] ?? [])];
            foreach ($types as $type) {
                [$count, $min, $max] = $this->sum($byArea, $scope, $type);
                $pairs[] = [
                    'type_key' => SeoPage::typeKey($type),
                    'area_id' => $area->id,
                    'live_count' => $count,
                    'min_rent' => $min,
                    'max_rent' => $max,
                ];
            }
        }

        return $this->pages->refreshAll($pairs, $this->minLive, $this->dropAfterDays, $now);
    }

    /**
     * @param array<int, list<array{cat: string, kind: string, n: int, min: int, max: int}>> $byArea
     * @param list<int> $scope
     * @return array{int, ?int, ?int}
     */
    private function sum(array $byArea, array $scope, SeoType $type): array
    {
        $count = 0;
        $min = null;
        $max = null;
        foreach ($scope as $areaId) {
            foreach ($byArea[$areaId] ?? [] as $row) {
                if ($type->isGroup ? $row['kind'] !== $type->code : $row['cat'] !== $type->code) {
                    continue;
                }
                $count += $row['n'];
                $min = $min === null ? $row['min'] : min($min, $row['min']);
                $max = $max === null ? $row['max'] : max($max, $row['max']);
            }
        }

        return [$count, $min, $max];
    }

    private function db(): PDO
    {
        if ($this->db instanceof Closure) {
            $this->db = ($this->db)();
        }

        return $this->db;
    }
}
