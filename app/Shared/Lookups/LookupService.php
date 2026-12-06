<?php

declare(strict_types=1);

namespace App\Shared\Lookups;

use Throwable;

/**
 * Resolves lookup codes to ids and back. All tables load together, at most once per request:
 * memory first, then the shared cache, then the database (which refills the cache).
 * A cache outage falls back to the database instead of failing the request.
 */
final class LookupService
{
    /** @var array<string, array<string, LookupRow>>|null Table => code => row. */
    private ?array $byCode = null;

    /** @var array<string, array<int, LookupRow>> Table => id => row. */
    private array $byId = [];

    public function __construct(
        private readonly LookupSource $source,
        private readonly LookupCache $cache,
        private readonly int $ttlSeconds = 3600,
    ) {
    }

    /** Id for a code, e.g. id(LookupTable::LISTING_STATUSES, 'active'). Inactive rows still resolve. */
    public function id(string $table, string $code): int
    {
        return $this->row($table, $code)->id;
    }

    public function code(string $table, int $id): string
    {
        return $this->rowById($table, $id)->code;
    }

    public function label(string $table, string $code): string
    {
        return $this->row($table, $code)->label;
    }

    public function row(string $table, string $code): LookupRow
    {
        return $this->find($table, $code) ?? throw UnknownLookup::code($table, $code);
    }

    public function rowById(string $table, int $id): LookupRow
    {
        LookupTable::assertKnown($table);
        $this->load();

        return $this->byId[$table][$id] ?? throw UnknownLookup::id($table, $id);
    }

    public function find(string $table, string $code): ?LookupRow
    {
        LookupTable::assertKnown($table);

        return $this->load()[$table][$code] ?? null;
    }

    /** For validating form input: true only for active codes. */
    public function isActive(string $table, string $code): bool
    {
        return $this->find($table, $code)->isActive ?? false;
    }

    /** @return list<LookupRow> Rows in display order; inactive ones hidden unless asked for. */
    public function rows(string $table, bool $includeInactive = false): array
    {
        LookupTable::assertKnown($table);
        $rows = array_values($this->load()[$table] ?? []);

        return $includeInactive ? $rows : array_values(array_filter($rows, static fn (LookupRow $r): bool => $r->isActive));
    }

    /**
     * Active rows linked to a parent, e.g. categories of the 'house' kind.
     *
     * @return list<LookupRow>
     */
    public function children(string $table, string $parentColumn, int $parentId): array
    {
        return array_values(array_filter(
            $this->rows($table),
            static fn (LookupRow $r): bool => $r->extra($parentColumn) === $parentId,
        ));
    }

    /** Drops every cached copy. Run after seeding or editing a lookup table. */
    public function flush(): void
    {
        $this->byCode = null;
        $this->byId = [];

        try {
            $this->cache->forget();
        } catch (Throwable $e) {
            error_log('Lookup cache flush failed: ' . $e->getMessage());
        }
    }

    /** @return array<string, array<string, LookupRow>> */
    private function load(): array
    {
        if ($this->byCode !== null) {
            return $this->byCode;
        }

        $tables = $this->fromCache() ?? $this->fromSource();

        $this->byCode = [];
        $this->byId = [];
        foreach ($tables as $table => $rows) {
            foreach ($rows as $row) {
                $this->byCode[$table][$row->code] = $row;
                $this->byId[$table][$row->id] = $row;
            }
        }

        return $this->byCode;
    }

    /** @return array<string, list<LookupRow>>|null */
    private function fromCache(): ?array
    {
        try {
            $cached = $this->cache->get();
        } catch (Throwable $e) {
            error_log('Lookup cache read failed: ' . $e->getMessage());

            return null;
        }

        // A cache written before a new lookup table was added is treated as a miss.
        if ($cached === null || array_diff(LookupTable::ALL, array_keys($cached)) !== []) {
            return null;
        }

        $tables = [];
        foreach ($cached as $table => $rows) {
            $tables[(string) $table] = array_map([LookupRow::class, 'fromArray'], $rows);
        }

        return $tables;
    }

    /** @return array<string, list<LookupRow>> */
    private function fromSource(): array
    {
        $tables = $this->source->loadAll();

        try {
            $this->cache->put(
                array_map(static fn (array $rows): array => array_map(static fn (LookupRow $r): array => $r->toArray(), $rows), $tables),
                $this->ttlSeconds,
            );
        } catch (Throwable $e) {
            error_log('Lookup cache write failed: ' . $e->getMessage());
        }

        return $tables;
    }
}
