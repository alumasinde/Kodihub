<?php

declare(strict_types=1);

namespace App\Shared\Lookups;

/**
 * Shared cache for all lookup tables as one entry. Stores plain JSON arrays only:
 * no serialize(), so a tampered cache cannot inject objects.
 */
interface LookupCache
{
    /** @return array<string, list<array<string, mixed>>>|null Table => rows, or null on a miss. */
    public function get(): ?array;

    /** @param array<string, list<array<string, mixed>>> $tables */
    public function put(array $tables, int $ttlSeconds): void;

    public function forget(): void;
}
