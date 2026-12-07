<?php

declare(strict_types=1);

namespace App\Modules\Seo;

use App\Shared\Support\Time;
use Closure;
use DateTimeImmutable;
use PDO;

/**
 * The seo_pages table (design §15): one row per type + area, refreshed by seo:refresh.
 * The index gate: indexable at >= min_live, loses it after drop_after_days at zero.
 */
final class SeoPageRepository
{
    /** @param PDO|Closure(): PDO $db */
    public function __construct(private PDO|Closure $db)
    {
    }

    public function find(string $typeKey, int $areaId): ?SeoPage
    {
        $stmt = $this->db()->prepare(
            'SELECT id, type_key, area_id, live_count, min_rent, max_rent, indexable, indexed_since, zero_since
             FROM seo_pages WHERE type_key = :t AND area_id = :a'
        );
        $stmt->execute(['t' => $typeKey, 'a' => $areaId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    /** Pages worth linking/indexing, most-listings first (homepage + related links). */
    /** @return list<SeoPage> */
    public function indexable(int $limit = 50): array
    {
        $stmt = $this->db()->query(
            'SELECT p.id, p.type_key, p.area_id, p.live_count, p.min_rent, p.max_rent, p.indexable, p.indexed_since, p.zero_since
             FROM seo_pages p JOIN areas a ON a.id = p.area_id AND a.is_active = 1
             WHERE p.indexable = 1 ORDER BY p.live_count DESC LIMIT ' . max(1, $limit)
        );

        return $stmt === false ? [] : array_values(array_map($this->hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * Batch refresh (seo:refresh): load every existing row once, apply the gate in
     * PHP and upsert in chunks — the per-row find+write costs a DB round trip each.
     *
     * @param list<array{type_key: string, area_id: int, live_count: int, min_rent: ?int, max_rent: ?int}> $pairs
     * @return int Rows written.
     */
    public function refreshAll(array $pairs, int $minLive, int $dropAfterDays, DateTimeImmutable $now): int
    {
        if ($pairs === []) {
            return 0;
        }

        $existing = [];
        foreach ($this->all() as $row) {
            $existing[$row->typeKey . '|' . $row->areaId] = $row;
        }
        $nowDb = Time::toDb($now);

        $written = 0;
        foreach (array_chunk($pairs, 200) as $chunk) {
            $marks = [];
            $params = [];
            foreach ($chunk as $p) {
                [$indexable, $indexedSince, $zeroSince] = self::gate(
                    $existing[$p['type_key'] . '|' . $p['area_id']] ?? null,
                    $p['live_count'],
                    $minLive,
                    $dropAfterDays,
                    $now,
                );
                $marks[] = '(?,?,?,?,?,?,?,?,?)';
                $params = [...$params,
                    $p['type_key'], $p['area_id'], $p['live_count'], $p['min_rent'], $p['max_rent'],
                    $indexable ? 1 : 0,
                    $indexedSince === null ? null : Time::toDb($indexedSince),
                    $zeroSince === null ? null : Time::toDb($zeroSince),
                    $nowDb,
                ];
            }
            $this->db()->prepare(
                'INSERT INTO seo_pages (type_key, area_id, live_count, min_rent, max_rent, indexable, indexed_since, zero_since, refreshed_at)
                 VALUES ' . implode(', ', $marks) . '
                 ON DUPLICATE KEY UPDATE live_count = VALUES(live_count), min_rent = VALUES(min_rent),
                     max_rent = VALUES(max_rent), indexable = VALUES(indexable),
                     indexed_since = VALUES(indexed_since), zero_since = VALUES(zero_since),
                     refreshed_at = VALUES(refreshed_at)'
            )->execute($params);
            $written += count($chunk);
        }

        return $written;
    }

    /**
     * The index gate (design §15): >= min_live indexes; a thin 1–2 drops at once;
     * zero keeps the flag for drop_after_days so a quiet week does not flap.
     *
     * @return array{bool, ?DateTimeImmutable, ?DateTimeImmutable} [indexable, indexedSince, zeroSince]
     */
    private static function gate(?SeoPage $row, int $liveCount, int $minLive, int $dropAfterDays, DateTimeImmutable $now): array
    {
        return $row === null
            ? self::gateFor(null, $liveCount, $minLive, $dropAfterDays, $now)
            : self::gateFor([$row->indexable, $row->indexedSince, $row->zeroSince], $liveCount, $minLive, $dropAfterDays, $now);
    }

    /**
     * The gate on bare values, shared with landmark pages (S3). $previous is
     * [indexable, indexedSince, zeroSince] from the last refresh, or null for a new row.
     *
     * @param array{bool, ?DateTimeImmutable, ?DateTimeImmutable}|null $previous
     * @return array{bool, ?DateTimeImmutable, ?DateTimeImmutable}
     */
    public static function gateFor(?array $previous, int $liveCount, int $minLive, int $dropAfterDays, DateTimeImmutable $now): array
    {
        if ($previous === null) {
            return [$liveCount >= $minLive, $liveCount >= $minLive ? $now : null, $liveCount === 0 ? $now : null];
        }
        [$wasIndexable, $indexedSince, $prevZero] = $previous;

        $zeroSince = $liveCount === 0 ? ($prevZero ?? $now) : null;
        if ($liveCount >= $minLive) {
            return [true, $indexedSince ?? $now, $zeroSince];
        }
        if ($liveCount > 0 || ($zeroSince !== null && $zeroSince <= $now->modify("-{$dropAfterDays} days"))) {
            return [false, null, $zeroSince];
        }

        return [$wasIndexable, $indexedSince, $zeroSince];
    }

    /** Every row — refreshAll maps these before upserting. */
    /** @return list<SeoPage> */
    public function all(): array
    {
        $stmt = $this->db()->query(
            'SELECT id, type_key, area_id, live_count, min_rent, max_rent, indexable, indexed_since, zero_since
             FROM seo_pages'
        );

        return $stmt === false ? [] : array_values(array_map($this->hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** Drop rows for pairs that stopped existing (a type or area left the vocabulary). */
    /** @param list<string> $keepKeys */
    public function pruneUnknown(array $keepKeys): int
    {
        if ($keepKeys === []) {
            return 0;
        }
        $marks = implode(',', array_fill(0, count($keepKeys), '?'));
        $stmt = $this->db()->prepare("DELETE FROM seo_pages WHERE type_key NOT IN ({$marks})");
        $stmt->execute($keepKeys);

        return $stmt->rowCount();
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): SeoPage
    {
        return new SeoPage(
            (int) $row['id'],
            (string) $row['type_key'],
            (int) $row['area_id'],
            (int) $row['live_count'],
            $row['min_rent'] === null ? null : (int) $row['min_rent'],
            $row['max_rent'] === null ? null : (int) $row['max_rent'],
            (bool) $row['indexable'],
            $row['indexed_since'] === null ? null : Time::fromDb((string) $row['indexed_since']),
            $row['zero_since'] === null ? null : Time::fromDb((string) $row['zero_since']),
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
