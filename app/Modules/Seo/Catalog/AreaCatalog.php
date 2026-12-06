<?php

declare(strict_types=1);

namespace App\Modules\Seo\Catalog;

use App\Modules\Seo\Slug;
use App\Shared\Support\Geo\GeoPoint;
use InvalidArgumentException;
use RuntimeException;

/**
 * database/data/areas.json: the reviewed list of counties > areas > estates (design §15).
 * Humans edit names, grouping and aliases; `areas:geocode` writes centres back into it;
 * `areas:seed` turns it into SQL. Estates may be a plain name or an object.
 */
final class AreaCatalog
{
    private const MAX_NAME = 80;

    /** @param array<string, mixed> $data */
    private function __construct(private array $data, private readonly string $file)
    {
    }

    public static function load(string $file): self
    {
        $json = is_file($file) ? file_get_contents($file) : false;
        if ($json === false) {
            throw new RuntimeException("Cannot read {$file}.");
        }
        $data = json_decode($json, true);
        if (!is_array($data) || !is_array($data['counties'] ?? null)) {
            throw new InvalidArgumentException("{$file} is not an area catalog (expects a 'counties' list).");
        }

        /** @var array<string, mixed> $data */
        return new self($data, $file);
    }

    /** @param array<string, mixed> $data For tests. */
    public static function fromArray(array $data, string $file = ''): self
    {
        return new self($data, $file);
    }

    /** @return list<CatalogEntry> Counties, then each county's areas, each followed by its estates. */
    public function entries(): array
    {
        $out = [];
        foreach ($this->list($this->data['counties'] ?? null) as $c => $county) {
            $countyName = $this->str($county, 'name');
            $countySlug = $this->slugOf($county);
            $out[] = $this->entry(CatalogEntry::COUNTY, $county, null, $countyName, ($c + 1) * 10, [$c, null, null]);

            foreach ($this->list($county['areas'] ?? null) as $a => $area) {
                $out[] = $town = $this->entry(CatalogEntry::TOWN, $area, $countySlug, $countyName, ($a + 1) * 10, [$c, $a, null]);
                foreach ($this->list($area['estates'] ?? null) as $e => $estate) {
                    $out[] = $this->entry(CatalogEntry::ESTATE, $estate, $town->slug, $countyName, ($e + 1) * 10, [$c, $a, $e]);
                }
            }
        }

        return $out;
    }

    /** @return list<string> Empty when the file is safe to geocode and seed. */
    public function problems(): array
    {
        $problems = [];
        $areaSlugs = [];
        foreach ($this->entries() as $entry) {
            foreach ([$entry->name, ...$entry->aliases] as $text) {
                if (!self::safeText($text)) {
                    $problems[] = "'{$text}' ({$entry->slug}): names must be 1–" . self::MAX_NAME . ' plain characters, no backslashes or control characters.';
                }
            }
            if (!Slug::isValid($entry->slug)) {
                $problems[] = "'{$entry->name}' has an invalid slug '{$entry->slug}'.";
            }
            if (isset($areaSlugs[$entry->slug])) {
                $problems[] = "Slug '{$entry->slug}' is used by both '{$areaSlugs[$entry->slug]}' and '{$entry->name}': give one an explicit \"slug\".";
            }
            $areaSlugs[$entry->slug] = $entry->name;
        }

        // Only curated aliases are errors; OSM ones that clash are dropped by AreaSeedWriter.
        $aliasOwner = [];
        foreach ($this->entries() as $entry) {
            foreach ($entry->aliases as $alias) {
                $slug = Slug::make($alias);
                if (isset($areaSlugs[$slug])) {
                    $problems[] = "Alias '{$alias}' of '{$entry->name}' is also the area '{$areaSlugs[$slug]}'.";
                } elseif (isset($aliasOwner[$slug]) && $aliasOwner[$slug] !== $entry->slug) {
                    $problems[] = "Alias '{$alias}' belongs to both '{$aliasOwner[$slug]}' and '{$entry->slug}'.";
                }
                $aliasOwner[$slug] = $entry->slug;
            }
        }

        return $problems;
    }

    /** Stores a geocoder result (or why there is none) on the entry. Call save() to write. */
    public function record(CatalogEntry $entry, GeoMatch|string $result): void
    {
        $node = $this->node($entry->path);
        unset($node['lat'], $node['lng'], $node['osm'], $node['place'], $node['osm_aliases'], $node['unresolved']);

        if ($result instanceof GeoMatch) {
            $node['lat'] = round($result->centre->lat, 7);
            $node['lng'] = round($result->centre->lng, 7);
            $node['osm'] = $result->osmRef;
            $node['place'] = $result->placeType;
            if ($result->aliases !== []) {
                $node['osm_aliases'] = $result->aliases;
            }
        } else {
            $node['unresolved'] = $result;
        }

        [$c, $a, $e] = $entry->path;
        $counties = $this->list($this->data['counties'] ?? null);
        if ($a === null) {
            $counties[$c] = $node;
        } else {
            $areas = $this->list($counties[$c]['areas'] ?? null);
            if ($e === null) {
                $areas[$a] = $node;
            } else {
                $estates = $this->list($areas[$a]['estates'] ?? null);
                $estates[$e] = $node;
                $areas[$a]['estates'] = $estates;
            }
            $counties[$c]['areas'] = $areas;
        }
        $this->data['counties'] = $counties;
    }

    public function save(): void
    {
        $json = json_encode($this->data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if ($this->file === '' || file_put_contents($this->file, $json . "\n", LOCK_EX) === false) {
            throw new RuntimeException("Cannot write {$this->file}.");
        }
    }

    public static function safeText(string $text): bool
    {
        return $text !== ''
            && mb_strlen($text) <= self::MAX_NAME
            && !str_contains($text, '\\')
            && preg_match('/[\x00-\x1F\x7F]/', $text) !== 1;
    }

    /**
     * @param array<string, mixed>          $node
     * @param array{0: int, 1: ?int, 2: ?int} $path
     */
    private function entry(string $level, array $node, ?string $parentSlug, string $countyName, int $sort, array $path): CatalogEntry
    {
        $lat = $node['lat'] ?? null;
        $lng = $node['lng'] ?? null;

        return new CatalogEntry(
            $level,
            $this->str($node, 'name'),
            $this->slugOf($node),
            $parentSlug,
            $countyName,
            is_string($node['query'] ?? null) ? $node['query'] : null,
            $this->strings($node['aliases'] ?? []),
            $this->strings($node['osm_aliases'] ?? []),
            is_numeric($lat) && is_numeric($lng) ? new GeoPoint((float) $lat, (float) $lng) : null,
            is_string($node['osm'] ?? null) ? $node['osm'] : null,
            is_string($node['place'] ?? null) ? $node['place'] : null,
            is_int($node['radius_m'] ?? null) ? $node['radius_m'] : null,
            is_string($node['unresolved'] ?? null) ? $node['unresolved'] : null,
            $sort,
            $path,
        );
    }

    /** @param array<string, mixed> $node */
    private function slugOf(array $node): string
    {
        return is_string($node['slug'] ?? null) ? $node['slug'] : Slug::make($this->str($node, 'name'));
    }

    /** @param array<string, mixed> $node */
    private function str(array $node, string $key): string
    {
        return is_string($node[$key] ?? null) ? trim($node[$key]) : '';
    }

    /** @return list<array<string, mixed>> Plain names become ['name' => …]. */
    private function list(mixed $value): array
    {
        $out = [];
        foreach (is_array($value) ? $value : [] as $item) {
            if (is_string($item)) {
                $out[] = ['name' => $item];
            } elseif (is_array($item)) {
                /** @var array<string, mixed> $item */
                $out[] = $item;
            }
        }

        return $out;
    }

    /** @return list<string> */
    private function strings(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter(array_map(
            static fn (mixed $v): string => is_string($v) ? trim($v) : '',
            $value,
        ), static fn (string $v): bool => $v !== '')) : [];
    }

    /**
     * @param array{0: int, 1: ?int, 2: ?int} $path
     * @return array<string, mixed>
     */
    private function node(array $path): array
    {
        [$c, $a, $e] = $path;
        $county = $this->list($this->data['counties'] ?? null)[$c];
        if ($a === null) {
            return $county;
        }
        $area = $this->list($county['areas'] ?? null)[$a];

        return $e === null ? $area : $this->list($area['estates'] ?? null)[$e];
    }
}
