<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Modules\Listings\ListingFilter;
use App\Shared\Support\Geo\BoundingBox;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The map's query edge: viewport caps and kind words from URLs. */
final class MapQueryTest extends TestCase
{
    public function testSmallBoxIsUnchanged(): void
    {
        $box = new BoundingBox(-1.25, 36.75, -1.15, 36.85);
        $limited = $box->limitedTo(1.0);

        self::assertEqualsWithDelta($box->south, $limited->south, 1e-9);
        self::assertEqualsWithDelta($box->east, $limited->east, 1e-9);
    }

    public function testHugeBoxShrinksAroundItsCentre(): void
    {
        $limited = BoundingBox::fromQuery('30,-10,45,10')->limitedTo(1.0);

        self::assertEqualsWithDelta(1.0, $limited->north - $limited->south, 1e-9);
        self::assertEqualsWithDelta(1.0, $limited->east - $limited->west, 1e-9);
        self::assertEqualsWithDelta(0.0, $limited->center()->lat, 1e-9);
        self::assertEqualsWithDelta(37.5, $limited->center()->lng, 1e-9);
    }

    public function testFilterCapsTheViewportAndDropsJunkBoxes(): void
    {
        $f = ListingFilter::fromQuery(['bbox' => '-180,-80,180,80']);
        self::assertNotNull($f->box);
        self::assertLessThanOrEqual(ListingFilter::MAX_BOX_DEGREES + 1e-9, $f->box->north - $f->box->south);

        self::assertNull(ListingFilter::fromQuery(['bbox' => '1,2,3'])->box);
        self::assertNull(ListingFilter::fromQuery(['bbox' => 'a,b,c,d'])->box);
        self::assertNull(ListingFilter::fromQuery(['bbox' => ['x']])->box);
    }

    /** @return iterable<string, array{mixed, ?string}> */
    public static function kinds(): iterable
    {
        yield 'code' => ['house', 'house'];
        yield 'plural' => ['houses', 'house'];
        yield 'seo slug' => ['business-premises', 'shop'];
        yield 'business' => ['business', 'shop'];
        yield 'unknown' => ['castle', null];
        yield 'injection' => ["house' OR 1=1 --", null];
        yield 'array' => [['house'], null];
    }

    #[DataProvider('kinds')]
    public function testKindWordsMapToCodes(mixed $input, ?string $expected): void
    {
        self::assertSame($expected, ListingFilter::fromQuery(['kind' => $input])->kind);
    }
}
