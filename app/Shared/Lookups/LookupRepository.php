<?php

declare(strict_types=1);

namespace App\Shared\Lookups;

use Closure;
use PDO;

/** Reads lookup tables. SQL only; caching lives in LookupService. */
final class LookupRepository implements LookupSource
{
    /** @param PDO|Closure(): PDO $db A closure keeps cache hits from opening a connection. */
    public function __construct(private PDO|Closure $db)
    {
    }

    public function loadAll(): array
    {
        $all = [];
        foreach (LookupTable::ALL as $table) {
            $all[$table] = $this->load($table);
        }

        return $all;
    }

    /** @return list<LookupRow> */
    public function load(string $table): array
    {
        // Table and column names come only from LookupTable constants, never from input.
        LookupTable::assertKnown($table);
        $extra = LookupTable::EXTRA[$table] ?? [];
        $columns = implode(', ', array_merge(['id', 'code', 'label', 'sort_order', 'is_active'], $extra));

        $stmt = $this->db()->query("SELECT {$columns} FROM {$table} ORDER BY sort_order, id");
        $rows = [];

        foreach ($stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $row['extra'] = array_intersect_key($row, array_flip($extra));
            $rows[] = LookupRow::fromArray($row);
        }

        return $rows;
    }

    private function db(): PDO
    {
        if ($this->db instanceof Closure) {
            $this->db = ($this->db)();
        }

        return $this->db;
    }
}
