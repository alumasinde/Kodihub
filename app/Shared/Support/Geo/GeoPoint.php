<?php

declare(strict_types=1);

namespace App\Shared\Support\Geo;

use InvalidArgumentException;

/** A WGS84 position. Latitude first everywhere in PHP; SpatialSql handles database axis order. */
final class GeoPoint
{
    public function __construct(
        public readonly float $lat,
        public readonly float $lng,
    ) {
        if (!is_finite($lat) || $lat < -90.0 || $lat > 90.0) {
            throw new InvalidArgumentException('Latitude must be between -90 and 90.');
        }
        if (!is_finite($lng) || $lng < -180.0 || $lng > 180.0) {
            throw new InvalidArgumentException('Longitude must be between -180 and 180.');
        }
    }

    /** Parses "lat,lng", e.g. the MAP_CENTER setting. */
    public static function fromString(string $value): self
    {
        $parts = array_map('trim', explode(',', $value));
        if (count($parts) !== 2 || !is_numeric($parts[0]) || !is_numeric($parts[1])) {
            throw new InvalidArgumentException("Expected 'lat,lng', got '{$value}'.");
        }

        return new self((float) $parts[0], (float) $parts[1]);
    }

    /** @return array{lat: float, lng: float} */
    public function toArray(): array
    {
        return ['lat' => $this->lat, 'lng' => $this->lng];
    }
}
