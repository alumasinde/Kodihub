<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Support\FrozenClock;
use App\Shared\Support\Geo\BoundingBox;
use App\Shared\Support\Geo\GeoPoint;
use App\Shared\Support\Geo\SpatialSql;
use App\Shared\Support\PublicId;
use App\Shared\Support\Time;

/** Proves pins land where they should on whichever engine CI runs. Writes roll back. */
final class SpatialSqlDatabaseTest extends DatabaseTestCase
{
    private const RUAKA = [-1.2085, 36.7880];

    public function testPointRoundTripKeepsLatitudeAndLongitude(): void
    {
        $sql = SpatialSql::detect($this->db());
        $point = new GeoPoint(...self::RUAKA);

        $stmt = $this->db()->prepare(
            "SELECT {$sql->latitude('g')} AS lat, {$sql->longitude('g')} AS lng
             FROM (SELECT {$sql->geometryFromText(':wkt')} AS g) AS t"
        );
        $stmt->execute(['wkt' => $sql->pointWkt($point)]);
        $row = $stmt->fetch();

        self::assertIsArray($row);
        self::assertEqualsWithDelta($point->lat, (float) $row['lat'], 1e-7);
        self::assertEqualsWithDelta($point->lng, (float) $row['lng'], 1e-7);
    }

    public function testBuildingLocationColumnStoresAndFindsPins(): void
    {
        $db = $this->db();
        $sql = SpatialSql::detect($db);
        $point = new GeoPoint(...self::RUAKA);
        $clock = new FrozenClock('2026-12-06 09:00:00');

        $db->beginTransaction();
        try {
            $db->prepare(
                "INSERT INTO buildings (public_id, name, location, area_id, created_at)
                 VALUES (:pid, 'Probe Court', {$sql->geometryFromText(':loc')}, (SELECT id FROM areas WHERE slug = 'ruaka'), :at)"
            )->execute([
                'pid' => (new PublicId($clock))->generate(),
                'loc' => $sql->pointWkt($point),
                'at' => Time::toDb($clock->now()),
            ]);
            $id = (int) $db->lastInsertId();

            $read = $db->prepare("SELECT {$sql->latitude('location')} AS lat, {$sql->longitude('location')} AS lng, ST_SRID(location) AS srid FROM buildings WHERE id = :id");
            $read->execute(['id' => $id]);
            $row = $read->fetch();
            self::assertIsArray($row);
            self::assertEqualsWithDelta($point->lat, (float) $row['lat'], 1e-7);
            self::assertEqualsWithDelta($point->lng, (float) $row['lng'], 1e-7);
            self::assertSame(SpatialSql::SRID, (int) $row['srid']);

            $find = $db->prepare("SELECT COUNT(*) FROM buildings WHERE id = :id AND {$sql->within('location', ':box')}");
            $countIn = static function (GeoPoint $center) use ($find, $sql, $id): int {
                $find->execute(['id' => $id, 'box' => $sql->boxWkt(BoundingBox::around($center, 500))]);

                return (int) $find->fetchColumn();
            };

            self::assertSame(1, $countIn($point), 'pin not found inside its own viewport');
            // Same box shifted ~5 km east must not match.
            self::assertSame(0, $countIn(new GeoPoint($point->lat, $point->lng + 0.045)));
            // Where a lat/lng swap would have put the pin must not match either.
            self::assertSame(0, $countIn(new GeoPoint($point->lng, $point->lat)));
        } finally {
            $db->rollBack();
        }
    }
}
