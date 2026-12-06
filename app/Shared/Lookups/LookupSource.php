<?php

declare(strict_types=1);

namespace App\Shared\Lookups;

/** Where lookup rows come from when the cache is empty: the database in production, a fake in tests. */
interface LookupSource
{
    /** @return array<string, list<LookupRow>> Table name => rows in display order. */
    public function loadAll(): array;
}
