<?php

declare(strict_types=1);

namespace App\Shared\Support\Geo;

/** Distance math in PHP. Exact enough for "40 m to the stage"; the database does the coarse filtering. */
final class Geo
{
    public const EARTH_RADIUS_M = 6371008.8;

    /** Great-circle (haversine) distance in metres. */
    public static function distanceM(GeoPoint $a, GeoPoint $b): float
    {
        $dLat = deg2rad($b->lat - $a->lat);
        $dLng = deg2rad($b->lng - $a->lng);

        $h = sin($dLat / 2) ** 2
            + cos(deg2rad($a->lat)) * cos(deg2rad($b->lat)) * sin($dLng / 2) ** 2;

        return 2 * self::EARTH_RADIUS_M * asin(min(1.0, sqrt($h)));
    }
}
