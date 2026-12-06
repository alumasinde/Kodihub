<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Shared\Lookups\LookupRow;
use App\Shared\Lookups\LookupService;
use App\Shared\Lookups\LookupTable;
use App\Shared\Lookups\UnknownLookup;
use App\Tests\Fakes\FakeLookupSource;
use App\Tests\Fakes\InMemoryLookupCache;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class LookupServiceTest extends TestCase
{
    private FakeLookupSource $source;
    private InMemoryLookupCache $cache;

    protected function setUp(): void
    {
        $this->source = new FakeLookupSource();
        $this->cache = new InMemoryLookupCache();
    }

    private function service(): LookupService
    {
        return new LookupService($this->source, $this->cache, 60);
    }

    public function testResolvesBothWays(): void
    {
        $lookups = $this->service();

        self::assertSame(3, $lookups->id(LookupTable::LISTING_STATUSES, 'active'));
        self::assertSame('active', $lookups->code(LookupTable::LISTING_STATUSES, 3));
        self::assertSame('Active', $lookups->label(LookupTable::LISTING_STATUSES, 'active'));
    }

    public function testManyLookupsCostOneLoad(): void
    {
        $lookups = $this->service();

        for ($i = 0; $i < 100; $i++) {
            $lookups->id(LookupTable::LISTING_STATUSES, 'active');
            $lookups->id(LookupTable::PROPERTY_KINDS, 'shop');
            $lookups->code(LookupTable::PROPERTY_CATEGORIES, 11);
            $lookups->rows(LookupTable::PROPERTY_CATEGORIES);
        }

        self::assertSame(1, $this->source->calls);
        self::assertSame(1, $this->cache->puts);
    }

    public function testNextRequestReadsTheSharedCacheNotTheDatabase(): void
    {
        $this->service()->id(LookupTable::LISTING_STATUSES, 'active');

        $nextRequest = $this->service();
        self::assertSame(12, $nextRequest->id(LookupTable::PROPERTY_CATEGORIES, '1br'));
        self::assertSame(1, $nextRequest->rowById(LookupTable::PROPERTY_CATEGORIES, 12)->extra('kind_id'));

        self::assertSame(1, $this->source->calls);
    }

    public function testStaleCacheMissingATableReloads(): void
    {
        $this->cache->stored = json_encode([LookupTable::LISTING_STATUSES => []], JSON_THROW_ON_ERROR);

        self::assertSame(3, $this->service()->id(LookupTable::LISTING_STATUSES, 'active'));
        self::assertSame(1, $this->source->calls);
    }

    public function testCacheOutageFallsBackToTheDatabase(): void
    {
        $this->cache->broken = true;
        $previous = ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');

        try {
            self::assertSame(3, $this->service()->id(LookupTable::LISTING_STATUSES, 'active'));
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
        }
        self::assertSame(1, $this->source->calls);
    }

    public function testFlushForcesAReload(): void
    {
        $lookups = $this->service();
        $lookups->id(LookupTable::LISTING_STATUSES, 'active');

        $lookups->flush();
        $lookups->id(LookupTable::LISTING_STATUSES, 'active');

        self::assertSame(2, $this->source->calls);
    }

    public function testInactiveRowsResolveButAreHiddenFromOptions(): void
    {
        $lookups = $this->service();

        self::assertSame(9, $lookups->id(LookupTable::LISTING_STATUSES, 'legacy'));
        self::assertFalse($lookups->isActive(LookupTable::LISTING_STATUSES, 'legacy'));
        self::assertTrue($lookups->isActive(LookupTable::LISTING_STATUSES, 'active'));
        self::assertFalse($lookups->isActive(LookupTable::LISTING_STATUSES, 'nope'));

        $codes = static fn (array $rows): array => array_map(static fn (LookupRow $r): string => $r->code, $rows);
        self::assertSame(['draft', 'active'], $codes($lookups->rows(LookupTable::LISTING_STATUSES)));
        self::assertSame(['draft', 'active', 'legacy'], $codes($lookups->rows(LookupTable::LISTING_STATUSES, true)));
    }

    public function testChildrenByParent(): void
    {
        $lookups = $this->service();
        $shop = $lookups->id(LookupTable::PROPERTY_KINDS, 'shop');

        $codes = array_map(static fn (LookupRow $r): string => $r->code, $lookups->children(LookupTable::PROPERTY_CATEGORIES, 'kind_id', $shop));

        self::assertSame(['stall'], $codes); // the inactive kiosk is hidden
    }

    public function testUnknownCodeThrows(): void
    {
        $this->expectException(UnknownLookup::class);
        $this->service()->id(LookupTable::LISTING_STATUSES, 'actve');
    }

    public function testUnknownIdThrows(): void
    {
        $this->expectException(UnknownLookup::class);
        $this->service()->code(LookupTable::LISTING_STATUSES, 404);
    }

    public function testOnlyLookupTablesAreAccepted(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->service()->rows('users');
    }
}
