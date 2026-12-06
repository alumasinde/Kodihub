<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Shared\Support\Geo\BoundingBox;
use App\Shared\Support\Geo\Geo;
use App\Shared\Support\Geo\GeoPoint;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GeoTest extends TestCase
{
    public function testDistanceOfOneDegreeOfLatitude(): void
    {
        self::assertEqualsWithDelta(111195.08, Geo::distanceM(new GeoPoint(0, 0), new GeoPoint(1, 0)), 0.5);
    }

    public function testDistanceIsSymmetricAndZeroForSamePoint(): void
    {
        $ruaka = new GeoPoint(-1.2085, 36.7880);
        $nearby = new GeoPoint(-1.2120, 36.7950);

        self::assertSame(0.0, Geo::distanceM($ruaka, $ruaka));
        self::assertEqualsWithDelta(Geo::distanceM($ruaka, $nearby), Geo::distanceM($nearby, $ruaka), 1e-6);
        self::assertEqualsWithDelta(870, Geo::distanceM($ruaka, $nearby), 30);
    }

    /** @return array<string, array{float, float}> */
    public static function badPoints(): array
    {
        return [
            'lat too high' => [90.1, 0],
            'lat too low' => [-91, 0],
            'lng too high' => [0, 180.1],
            'nan' => [NAN, 0],
            'infinite' => [0, INF],
        ];
    }

    #[DataProvider('badPoints')]
    public function testPointRejectsOutOfRange(float $lat, float $lng): void
    {
        $this->expectException(InvalidArgumentException::class);
        new GeoPoint($lat, $lng);
    }

    public function testPointFromConfigString(): void
    {
        $p = GeoPoint::fromString('-1.2085, 36.7880');

        self::assertSame(-1.2085, $p->lat);
        self::assertSame(36.788, $p->lng);

        $this->expectException(InvalidArgumentException::class);
        GeoPoint::fromString('-1.2085;36.7880');
    }

    public function testBoxFromLeafletOrder(): void
    {
        $box = BoundingBox::fromQuery('36.70,-1.30,36.90,-1.10');

        self::assertSame(-1.30, $box->south);
        self::assertSame(36.70, $box->west);
        self::assertSame(-1.10, $box->north);
        self::assertSame(36.90, $box->east);
        self::assertTrue($box->contains(new GeoPoint(-1.2085, 36.788)));
        self::assertFalse($box->contains(new GeoPoint(-1.0, 36.788)));
    }

    /** @return array<string, array{string}> */
    public static function badBoxes(): array
    {
        return [
            'three numbers' => ['36.7,-1.3,36.9'],
            'five numbers' => ['36.7,-1.3,36.9,-1.1,0'],
            'text' => ['a,b,c,d'],
            'sql' => ['36.7,-1.3,36.9,-1.1) OR (1=1'],
            'infinite' => ['INF,-1.3,36.9,-1.1'],
            'out of range' => ['36.7,-100,36.9,-1.1'],
            'south above north' => ['36.7,-1.1,36.9,-1.3'],
            'crosses antimeridian' => ['179,-1,-179,1'],
            'too long' => [str_repeat('1', 101)],
            'empty' => [''],
        ];
    }

    #[DataProvider('badBoxes')]
    public function testBoxRejects(string $query): void
    {
        $this->expectException(InvalidArgumentException::class);
        BoundingBox::fromQuery($query);
    }

    public function testBoxAroundPoint(): void
    {
        $center = new GeoPoint(-1.2085, 36.7880);
        $box = BoundingBox::around($center, 500);

        self::assertTrue($box->contains($center));
        self::assertEqualsWithDelta(1000, $box->widthM(), 2);
        self::assertEqualsWithDelta(1000, $box->heightM(), 2);

        // ~400 m north is inside; ~600 m north is not.
        self::assertTrue($box->contains(new GeoPoint($center->lat + 0.0036, $center->lng)));
        self::assertFalse($box->contains(new GeoPoint($center->lat + 0.0054, $center->lng)));
    }

    public function testMaxSpanRefusesHugeViewport(): void
    {
        BoundingBox::fromQuery('36.70,-1.30,36.90,-1.10')->assertMaxSpanM(30000);

        $this->expectException(InvalidArgumentException::class);
        BoundingBox::fromQuery('33.9,-4.7,41.9,5.0')->assertMaxSpanM(30000);
    }
}
