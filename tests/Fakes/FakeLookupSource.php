<?php

declare(strict_types=1);

namespace App\Tests\Fakes;

use App\Shared\Lookups\LookupRow;
use App\Shared\Lookups\LookupSource;
use App\Shared\Lookups\LookupTable;

/** Stands in for the database and counts how often it is asked. */
final class FakeLookupSource implements LookupSource
{
    public int $calls = 0;

    public function loadAll(): array
    {
        $this->calls++;

        $tables = array_fill_keys(LookupTable::ALL, []);
        $tables[LookupTable::PROPERTY_KINDS] = [
            new LookupRow(1, 'house', 'House', 10, true),
            new LookupRow(2, 'shop', 'Shop', 20, true),
        ];
        $tables[LookupTable::PROPERTY_CATEGORIES] = [
            new LookupRow(11, 'bedsitter', 'Bedsitter', 10, true, ['kind_id' => 1]),
            new LookupRow(12, '1br', '1 Bedroom', 20, true, ['kind_id' => 1]),
            new LookupRow(21, 'stall', 'Stall', 30, true, ['kind_id' => 2]),
            new LookupRow(22, 'kiosk', 'Kiosk', 40, false, ['kind_id' => 2]),
        ];
        $tables[LookupTable::LISTING_STATUSES] = [
            new LookupRow(1, 'draft', 'Draft', 10, true),
            new LookupRow(3, 'active', 'Active', 30, true),
            new LookupRow(9, 'legacy', 'Legacy', 90, false),
        ];

        return $tables;
    }
}
