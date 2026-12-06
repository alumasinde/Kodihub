<?php

declare(strict_types=1);

namespace App\Modules\Seo\Catalog;

use App\Modules\Seo\Slug;
use App\Shared\Http\HttpClient;
use App\Shared\Http\HttpClientError;
use App\Shared\Support\Geo\Geo;
use App\Shared\Support\Geo\GeoPoint;
use Closure;

/**
 * Finds an area's centre on OpenStreetMap through Nominatim, for `areas:geocode` (design §15).
 * A hit is accepted only when its name matches, it lies in the right county and, for an
 * estate, within reach of its parent area; otherwise the reason is returned and nothing is
 * guessed. Nominatim's policy: at most one request a second and an identifying User-Agent.
 */
final class NominatimGeocoder
{
    /** Most to least specific; lower index wins a tie. */
    private const CATEGORIES = ['place', 'boundary', 'landuse'];

    /** Name endings that still count as the same place ("Fedha Estate" for "Fedha"). */
    private const SUFFIXES = ['', '-estate', '-town', '-centre', '-location', '-ward', '-shopping-centre'];

    /** Nairobi and Kiambu counties, west,north,east,south. */
    private const VIEWBOX = '36.45,-0.75,37.35,-1.45';

    private const APPROXIMATE_MAX_KM = 8.0;

    private float $lastRequestAt = 0.0;

    /** @param Closure(int): void|null $sleep Microseconds; tests pass a no-op. */
    public function __construct(
        private readonly HttpClient $http,
        private readonly string $endpoint,
        private readonly string $userAgent,
        private readonly int $delayMs = 1100,
        private readonly ?Closure $sleep = null,
    ) {
    }

    /**
     * @param GeoPoint|null $near  The parent area's centre, for estates.
     * @return GeoMatch|string     The match, or why there is none.
     */
    public function find(CatalogEntry $entry, ?GeoPoint $near = null, float $maxKm = 20.0): GeoMatch|string
    {
        $this->throttle();
        try {
            $response = $this->http->get($this->endpoint, [
                'q' => $entry->searchText(),
                'format' => 'jsonv2',
                'countrycodes' => 'ke',
                'addressdetails' => '1',
                'namedetails' => '1',
                'accept-language' => 'en',
                'limit' => '10',
            ], ['User-Agent' => $this->userAgent, 'Accept' => 'application/json']);
        } catch (HttpClientError $e) {
            return 'request failed: ' . $e->getMessage();
        }
        if ($response->status !== 200) {
            return "Nominatim answered HTTP {$response->status}";
        }

        $names = $this->acceptedNames($entry);
        $best = null;
        $bestRank = null;
        $rejected = [];
        foreach ($response->json() ?? [] as $hit) {
            if (!is_array($hit)) {
                continue;
            }
            $name = is_string($hit['name'] ?? null) ? $hit['name'] : '';
            $category = is_string($hit['category'] ?? null) ? $hit['category'] : '';
            $state = is_array($hit['address'] ?? null) && is_string($hit['address']['state'] ?? null) ? $hit['address']['state'] : '';
            if (!is_numeric($hit['lat'] ?? null) || !is_numeric($hit['lon'] ?? null)) {
                continue;
            }
            $point = new GeoPoint((float) $hit['lat'], (float) $hit['lon']);

            if (!isset($names[Slug::make($name)])) {
                continue;
            }
            $categoryRank = array_search($category, self::CATEGORIES, true);
            if ($categoryRank === false) {
                continue;
            }
            if (stripos($state, $entry->countyName) === false) {
                $rejected[] = "'{$name}' is in " . ($state !== '' ? $state : 'an unknown county');
                continue;
            }
            $km = $near === null ? 0.0 : Geo::distanceM($near, $point) / 1000;
            if ($km > $maxKm) {
                $rejected[] = sprintf("'%s' is %.1f km from its parent area", $name, $km);
                continue;
            }

            $rank = [$categoryRank, $km];
            if ($bestRank === null || $rank < $bestRank) {
                $bestRank = $rank;
                $best = new GeoMatch(
                    $point,
                    (is_string($hit['osm_type'] ?? null) ? $hit['osm_type'] : 'node') . '/' . (is_scalar($hit['osm_id'] ?? null) ? (string) $hit['osm_id'] : '0'),
                    $this->placeType($hit, $category),
                    $this->aliases($hit, $entry),
                );
            }
        }

        if ($best !== null) {
            return $best;
        }

        return $this->approximate($entry, $near, $maxKm)
            ?? ($rejected === [] ? 'no OpenStreetMap place with this name' : implode('; ', array_unique($rejected)));
    }

    /**
     * Many estates exist on OSM only as bus stops, junctions or shop addresses ("Naivas, Kamakis").
     * Their average position is a usable centre, marked 'approximate' so a person checks it.
     */
    private function approximate(CatalogEntry $entry, ?GeoPoint $near, float $maxKm): ?GeoMatch
    {
        $this->throttle();
        try {
            $response = $this->http->get($this->endpoint, [
                'q' => $entry->query ?? $entry->name,
                'format' => 'jsonv2',
                'countrycodes' => 'ke',
                'addressdetails' => '1',
                'viewbox' => self::VIEWBOX,
                'bounded' => '1',
                'limit' => '20',
            ], ['User-Agent' => $this->userAgent, 'Accept' => 'application/json']);
        } catch (HttpClientError) {
            return null;
        }
        if ($response->status !== 200) {
            return null;
        }

        $names = $this->acceptedNames($entry);
        $points = [];
        foreach ($response->json() ?? [] as $hit) {
            if (!is_array($hit) || !is_numeric($hit['lat'] ?? null) || !is_numeric($hit['lon'] ?? null)) {
                continue;
            }
            $address = is_array($hit['address'] ?? null) ? $hit['address'] : [];
            $state = is_string($address['state'] ?? null) ? $address['state'] : '';
            if (stripos($state, $entry->countyName) === false) {
                continue;
            }

            // "Kahawa sukari" (a bus stop) or "Naivas Supermarket, Kamakis" (ends with the place).
            $hitName = Slug::make(is_string($hit['name'] ?? null) ? $hit['name'] : '');
            $named = isset($names[$hitName]) || str_ends_with($hitName, '-' . $entry->slug);
            foreach (['suburb', 'neighbourhood', 'quarter', 'village', 'hamlet', 'residential'] as $part) {
                $named = $named || (is_string($address[$part] ?? null) && isset($names[Slug::make($address[$part])]));
            }
            $point = new GeoPoint((float) $hit['lat'], (float) $hit['lon']);
            // Stray shops and stops are weaker evidence than a mapped place: keep them close.
            if ($named && ($near === null || Geo::distanceM($near, $point) / 1000 <= min($maxKm, self::APPROXIMATE_MAX_KM))) {
                $points[] = $point;
            }
        }
        if ($points === []) {
            return null;
        }

        // Drop stragglers more than 3 km from the first average, then average again.
        $centre = self::average($points);
        $close = array_values(array_filter($points, static fn (GeoPoint $p): bool => Geo::distanceM($centre, $p) <= 3000));

        return new GeoMatch(self::average($close !== [] ? $close : $points), 'approximate/' . count($points), 'approximate');
    }

    /** @param non-empty-list<GeoPoint> $points */
    private static function average(array $points): GeoPoint
    {
        $lat = $lng = 0.0;
        foreach ($points as $p) {
            $lat += $p->lat;
            $lng += $p->lng;
        }

        return new GeoPoint($lat / count($points), $lng / count($points));
    }

    /**
     * Kenyan ward and sub-county boundaries come back with odd address types ("city",
     * "county", "political"); they are all admin areas, so they get one honest name.
     *
     * @param array<mixed> $hit
     */
    private function placeType(array $hit, string $category): string
    {
        if ($category === 'boundary') {
            return 'ward';
        }
        if ($category === 'landuse') {
            return 'residential';
        }

        return is_string($hit['addresstype'] ?? null) ? $hit['addresstype'] : (is_string($hit['type'] ?? null) ? $hit['type'] : $category);
    }

    /** @return array<string, true> Slugs a hit's name may have. */
    private function acceptedNames(CatalogEntry $entry): array
    {
        $names = [];
        foreach ([$entry->name, $entry->query ?? $entry->name, ...$entry->aliases] as $text) {
            $base = Slug::make($text);
            foreach (self::SUFFIXES as $suffix) {
                $names[$base . $suffix] = true;
            }
            // "Kiambu Town" in the file, "Kiambu" on the map.
            foreach (['-town', '-estate'] as $suffix) {
                if (str_ends_with($base, $suffix)) {
                    $names[substr($base, 0, -strlen($suffix))] = true;
                }
            }
        }

        return $names;
    }

    /**
     * @param array<mixed> $hit
     * @return list<string>
     */
    private function aliases(array $hit, CatalogEntry $entry): array
    {
        $details = is_array($hit['namedetails'] ?? null) ? $hit['namedetails'] : [];
        $out = [];
        foreach (['alt_name', 'old_name', 'short_name', 'name:en', 'name'] as $key) {
            $value = $details[$key] ?? null;
            if (!is_string($value)) {
                continue;
            }
            foreach (explode(';', $value) as $alias) {
                $alias = trim($alias);
                if (AreaCatalog::safeText($alias) && Slug::make($alias) !== $entry->slug && Slug::make($alias) !== Slug::make($entry->name)) {
                    $out[Slug::make($alias)] = $alias;
                }
            }
        }

        return array_values($out);
    }

    private function throttle(): void
    {
        $waitUs = (int) (($this->lastRequestAt + $this->delayMs / 1000 - microtime(true)) * 1_000_000);
        if ($this->lastRequestAt > 0 && $waitUs > 0) {
            $this->sleep !== null ? ($this->sleep)($waitUs) : usleep($waitUs);
        }
        $this->lastRequestAt = microtime(true);
    }
}
