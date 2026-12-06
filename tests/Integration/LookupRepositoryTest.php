<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Lookups\LookupRepository;
use App\Shared\Lookups\LookupService;
use App\Shared\Lookups\LookupSource;
use App\Shared\Lookups\LookupTable;
use App\Tests\Fakes\InMemoryLookupCache;

final class LookupRepositoryTest extends DatabaseTestCase
{
    public function testEverySeededTableLoads(): void
    {
        $tables = (new LookupRepository($this->db()))->loadAll();

        self::assertSame(LookupTable::ALL, array_keys($tables));
        foreach ($tables as $table => $rows) {
            self::assertNotEmpty($rows, "{$table} has no rows; run `php bin/console seed`.");
        }
    }

    public function testCodesResolveAgainstTheRealSchema(): void
    {
        $lookups = new LookupService(new LookupRepository($this->db()), new InMemoryLookupCache());

        $house = $lookups->id(LookupTable::PROPERTY_KINDS, 'house');
        $bedsitter = $lookups->row(LookupTable::PROPERTY_CATEGORIES, 'bedsitter');

        self::assertSame($house, $bedsitter->extra('kind_id'));
        self::assertSame('active', $lookups->code(LookupTable::LISTING_STATUSES, $lookups->id(LookupTable::LISTING_STATUSES, 'active')));
        self::assertTrue($lookups->isActive(LookupTable::ROLES, 'caretaker'));
    }

    public function testTheDatabaseIsQueriedOncePerCacheLifetime(): void
    {
        $counting = new class (new LookupRepository($this->db())) implements LookupSource {
            public int $calls = 0;

            public function __construct(private readonly LookupRepository $inner)
            {
            }

            public function loadAll(): array
            {
                $this->calls++;

                return $this->inner->loadAll();
            }
        };
        $cache = new InMemoryLookupCache();

        for ($request = 0; $request < 5; $request++) {
            $lookups = new LookupService($counting, $cache);
            foreach (LookupTable::ALL as $table) {
                foreach ($lookups->rows($table, true) as $row) {
                    self::assertSame($row->id, $lookups->id($table, $row->code));
                }
            }
        }

        self::assertSame(1, $counting->calls);
    }
}
