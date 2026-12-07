<?php

declare(strict_types=1);

namespace App\Modules\Seo\Catalog;

use App\Shared\Support\Geo\GeoPoint;

/** A geocoder hit accepted for a catalog entry. */
final class GeoMatch
{
    /** @param list<string> $aliases */
    public function __construct(
        public readonly GeoPoint $centre,
        public readonly string $osmRef,
        public readonly string $placeType,
        public readonly array $aliases = [],
    ) {
    }
}
