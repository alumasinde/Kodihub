<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Shared\Support\Geo\BoundingBox;
use App\Shared\Support\Geo\GeoPoint;
use App\Shared\Support\Geo\SpatialSql;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;

final class SpatialSqlTest extends TestCase
{
    public function testDetectsDialectFromServerVersion(): void
    {
        $maria = $this->createStub(PDO::class);
        $maria->method('getAttribute')->willReturn('5.5.5-10.6.28-MariaDB-ubu2204');
        $mysql = $this->createStub(PDO::class);
        $mysql->method('getAttribute')->willReturn('8.4.11');

        self::assertSame(SpatialSql::MARIADB, SpatialSql::detect($maria)->dialect());
        self::assertSame(SpatialSql::MYSQL, SpatialSql::detect($mysql)->dialect());
    }

    public function testMysqlForcesLongLatAxisOrder(): void
    {
        $sql = SpatialSql::for(SpatialSql::MYSQL);

        self::assertSame("ST_GeomFromText(:loc, 4326, 'axis-order=long-lat')", $sql->geometryFromText(':loc'));
        self::assertSame('ST_Latitude(b.location)', $sql->latitude('b.location'));
        self::assertSame('ST_Longitude(b.location)', $sql->longitude('b.location'));
        self::assertSame('SRID 4326', $sql->columnSrid());
    }

    public function testMariadbUsesPlainXy(): void
    {
        $sql = SpatialSql::for(SpatialSql::MARIADB);

        self::assertSame('ST_GeomFromText(:loc, 4326)', $sql->geometryFromText(':loc'));
        self::assertSame('ST_Y(location)', $sql->latitude('location'));
        self::assertSame('ST_X(location)', $sql->longitude('location'));
        self::assertSame('REF_SYSTEM_ID=4326', $sql->columnSrid());
    }

    public function testWktIsLongitudeFirstAndLocaleProof(): void
    {
        $previous = setlocale(LC_NUMERIC, '0');
        setlocale(LC_NUMERIC, 'de_DE.UTF-8', 'de_DE', 'German_Germany.1252');

        try {
            $sql = SpatialSql::for(SpatialSql::MARIADB);
            self::assertSame('POINT(36.7880000 -1.2085000)', $sql->pointWkt(new GeoPoint(-1.2085, 36.788)));
        } finally {
            setlocale(LC_NUMERIC, $previous === false ? 'C' : $previous);
        }
    }

    public function testBoxWktIsAClosedRing(): void
    {
        $wkt = SpatialSql::for(SpatialSql::MYSQL)->boxWkt(BoundingBox::fromQuery('36.7,-1.3,36.9,-1.1'));

        self::assertSame(
            'POLYGON((36.7000000 -1.3000000, 36.9000000 -1.3000000, 36.9000000 -1.1000000, 36.7000000 -1.1000000, 36.7000000 -1.3000000))',
            $wkt,
        );
    }

    public function testRejectsUnsafeColumnNames(): void
    {
        $sql = SpatialSql::for(SpatialSql::MYSQL);

        foreach (['location; DROP TABLE users', 'loc`ation', 'LOCATION', '1col', 'a.b.c', ''] as $bad) {
            try {
                $sql->latitude($bad);
                self::fail("Accepted column '{$bad}'");
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testRejectsUnsafePlaceholders(): void
    {
        $sql = SpatialSql::for(SpatialSql::MARIADB);

        foreach ([':x)--', "'POINT(0 0)'", 'x', ':'] as $bad) {
            try {
                $sql->geometryFromText($bad);
                self::fail("Accepted placeholder '{$bad}'");
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame('ST_GeomFromText(?, 4326)', $sql->geometryFromText('?'));
    }

    public function testUnknownDialect(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SpatialSql::for('postgres');
    }
}
