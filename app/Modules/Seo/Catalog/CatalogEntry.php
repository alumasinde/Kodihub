<?php

declare(strict_types=1);

namespace App\Modules\Seo\Catalog;

use App\Modules\Seo\Slug;
use App\Shared\Support\Geo\GeoPoint;

/** One county, area (hub) or estate from database/data/areas.json, flattened. */
final class CatalogEntry
{
    public const COUNTY = 'county';
    public const TOWN = 'town';
    public const ESTATE = 'estate';

    /**
     * @param list<string>             $aliases    Curated in the file.
     * @param list<string>             $osmAliases alt_name/old_name/short_name from OpenStreetMap.
     * @param array{0: int, 1: ?int, 2: ?int} $path County, area and estate index in the file.
     */
    public function __construct(
        public readonly string $level,
        public readonly string $name,
        public readonly string $slug,
        public readonly ?string $parentSlug,
        public readonly string $countyName,
        public readonly ?string $query,
        public readonly array $aliases,
        public readonly array $osmAliases,
        public readonly ?GeoPoint $centre,
        public readonly ?string $osmRef,
        public readonly ?string $placeType,
        public readonly ?int $radiusM,
        public readonly ?string $unresolved,
        public readonly int $sortOrder,
        public readonly array $path,
    ) {
    }

    /** Text sent to the geocoder, e.g. "Thindigua, Kiambu County, Kenya". */
    public function searchText(): string
    {
        return ($this->query ?? $this->name) . ', ' . $this->countyName . ' County, Kenya';
    }

    /** @return list<string> Curated and OSM aliases, without duplicates or the area's own name. */
    public function allAliases(): array
    {
        $out = [];
        $seen = [Slug::make($this->name) => true, $this->slug => true];
        foreach ([...$this->aliases, ...$this->osmAliases] as $alias) {
            $key = Slug::make($alias);
            if ($key !== '' && !isset($seen[$key])) {
                $seen[$key] = true;
                $out[] = $alias;
            }
        }

        return $out;
    }
}
