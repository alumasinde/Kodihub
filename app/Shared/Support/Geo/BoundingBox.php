<?php

declare(strict_types=1);

namespace App\Shared\Support\Geo;

use InvalidArgumentException;

/**
 * A map viewport or search area. Boxes that cross the antimeridian are refused:
 * KodiHub operates in Kenya, and refusing them keeps the SQL simple.
 */
final class BoundingBox
{
    private const MAX_QUERY_LENGTH = 100;

    public function __construct(
        public readonly float $south,
        public readonly float $west,
        public readonly float $north,
        public readonly float $east,
    ) {
        // GeoPoint validates the ranges.
        new GeoPoint($south, $west);
        new GeoPoint($north, $east);

        if ($south > $north) {
            throw new InvalidArgumentException('South edge is above the north edge.');
        }
        if ($west > $east) {
            throw new InvalidArgumentException('West edge is east of the east edge.');
        }
    }

    /** Parses Leaflet's toBBoxString() order: "west,south,east,north". */
    public static function fromQuery(string $value): self
    {
        if (strlen($value) > self::MAX_QUERY_LENGTH) {
            throw new InvalidArgumentException('Bounding box is too long.');
        }

        $parts = explode(',', $value);
        if (count($parts) !== 4) {
            throw new InvalidArgumentException('Bounding box needs four numbers: west,south,east,north.');
        }
        foreach ($parts as $part) {
            if (!is_numeric(trim($part))) {
                throw new InvalidArgumentException('Bounding box values must be numbers.');
            }
        }

        [$west, $south, $east, $north] = array_map(static fn (string $p): float => (float) trim($p), $parts);

        return new self($south, $west, $north, $east);
    }

    /** This box, shrunk around its centre so neither side spans more than $maxDegrees. */
    public function limitedTo(float $maxDegrees): self
    {
        $halfLat = min(($this->north - $this->south) / 2, $maxDegrees / 2);
        $halfLng = min(($this->east - $this->west) / 2, $maxDegrees / 2);
        $lat = ($this->south + $this->north) / 2;
        $lng = ($this->west + $this->east) / 2;

        return new self($lat - $halfLat, $lng - $halfLng, $lat + $halfLat, $lng + $halfLng);
    }

    /** The square that encloses a circle of $radiusM around $center. */
    public static function around(GeoPoint $center, float $radiusM): self
    {
        if ($radiusM <= 0) {
            throw new InvalidArgumentException('Radius must be positive.');
        }

        $dLat = rad2deg($radiusM / Geo::EARTH_RADIUS_M);
        $dLng = rad2deg($radiusM / (Geo::EARTH_RADIUS_M * max(cos(deg2rad($center->lat)), 0.01)));

        return new self(
            max(-90.0, $center->lat - $dLat),
            max(-180.0, $center->lng - $dLng),
            min(90.0, $center->lat + $dLat),
            min(180.0, $center->lng + $dLng),
        );
    }

    public function contains(GeoPoint $p): bool
    {
        return $p->lat >= $this->south && $p->lat <= $this->north
            && $p->lng >= $this->west && $p->lng <= $this->east;
    }

    /** Width at the box's middle latitude, in metres. */
    public function widthM(): float
    {
        $mid = ($this->south + $this->north) / 2;

        return Geo::distanceM(new GeoPoint($mid, $this->west), new GeoPoint($mid, $this->east));
    }

    public function heightM(): float
    {
        return Geo::distanceM(new GeoPoint($this->south, $this->west), new GeoPoint($this->north, $this->west));
    }

    /** Refuses huge viewports so one zoomed-out request cannot scan the whole table. */
    public function assertMaxSpanM(float $maxM): void
    {
        if ($this->widthM() > $maxM || $this->heightM() > $maxM) {
            throw new InvalidArgumentException('Zoom in to search this area.');
        }
    }

    public function center(): GeoPoint
    {
        return new GeoPoint(($this->south + $this->north) / 2, ($this->west + $this->east) / 2);
    }
}
