<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Core\Config;
use App\Modules\Seo\Catalog\AreaCatalog;
use App\Modules\Seo\Catalog\AreaSeedWriter;
use App\Modules\Seo\Catalog\CatalogEntry;
use App\Modules\Seo\Catalog\GeoMatch;
use App\Modules\Seo\Catalog\NominatimGeocoder;
use App\Shared\Http\HttpResponse;
use App\Shared\Support\Geo\GeoPoint;
use App\Tests\Fakes\FakeHttpClient;
use PHPUnit\Framework\TestCase;

final class AreaCatalogTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function data(): array
    {
        return ['counties' => [
            ['name' => 'Kiambu', 'slug' => 'kiambu', 'areas' => [
                ['name' => 'Ruiru', 'aliases' => ['Ruiru Town'], 'lat' => -1.147, 'lng' => 36.960, 'place' => 'town', 'osm' => 'node/1', 'estates' => [
                    'Kamakis',
                    ['name' => "Gatong'ora", 'unresolved' => 'no OpenStreetMap place with this name'],
                    ['name' => 'Kimbo', 'aliases' => ['Githurai Kimbo'], 'lat' => -1.137, 'lng' => 36.977, 'place' => 'approximate', 'osm' => 'approximate/1', 'osm_aliases' => ['Kiambu', 'Kimbo Estate']],
                ]],
            ]],
        ]];
    }

    public function testEntriesFlattenTheTreeInOrder(): void
    {
        $entries = AreaCatalog::fromArray(self::data())->entries();

        self::assertSame(['kiambu', 'ruiru', 'kamakis', 'gatongora', 'kimbo'], array_map(static fn (CatalogEntry $e): string => $e->slug, $entries));
        self::assertSame([null, 'kiambu', 'ruiru', 'ruiru', 'ruiru'], array_map(static fn (CatalogEntry $e): ?string => $e->parentSlug, $entries));
        self::assertSame('Kamakis, Kiambu County, Kenya', $entries[2]->searchText());
        self::assertNull($entries[2]->centre);
        self::assertSame('approximate', $entries[4]->placeType);
        self::assertSame(['Githurai Kimbo', 'Kiambu', 'Kimbo Estate'], $entries[4]->allAliases(), 'curated first, then OSM');

        $data = self::data();
        $data['counties'][0]['areas'][0]['estates'][2]['osm_aliases'] = ['KIMBO', ' Githurai  Kimbo'];
        self::assertSame(['Githurai Kimbo'], AreaCatalog::fromArray($data)->entries()[4]->allAliases(), 'its own name and repeats are dropped');
    }

    public function testProblemsCatchClashesAndUnsafeText(): void
    {
        $data = self::data();
        $data['counties'][0]['areas'][] = ['name' => 'Kamakis', 'estates' => [['name' => 'Bad\\Name'], ['name' => 'Ruiru Town']]];
        $data['counties'][0]['areas'][0]['aliases'][] = 'Kiambu';

        $problems = implode("\n", AreaCatalog::fromArray($data)->problems());

        self::assertStringContainsString("Slug 'kamakis' is used by both", $problems);
        self::assertStringContainsString("'Bad\\Name'", $problems);
        self::assertStringContainsString("Alias 'Kiambu' of 'Ruiru' is also the area 'Kiambu'", $problems);
        self::assertStringContainsString("Alias 'Ruiru Town' of 'Ruiru' is also the area 'Ruiru Town'", $problems);
        self::assertSame([], AreaCatalog::fromArray(self::data())->problems(), 'OSM alias clashes are not errors');
    }

    public function testRecordAndSaveRoundTrip(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'areas');
        self::assertNotFalse($file);
        file_put_contents($file, json_encode(self::data()));
        try {
            $catalog = AreaCatalog::load($file);
            $catalog->record($catalog->entries()[2], new GeoMatch(new GeoPoint(-1.1697, 36.9701), 'approximate/2', 'approximate'));
            $catalog->record($catalog->entries()[4], 'gone');
            $catalog->save();

            $again = AreaCatalog::load($file)->entries();
            self::assertEqualsWithDelta(-1.1697, $again[2]->centre?->lat, 1e-6);
            self::assertSame('approximate/2', $again[2]->osmRef);
            self::assertNull($again[4]->centre);
            self::assertSame('gone', $again[4]->unresolved);
            self::assertSame(['Githurai Kimbo'], $again[4]->allAliases(), 'curated aliases survive, OSM ones are replaced');
        } finally {
            unlink($file);
        }
    }

    public function testSeedSqlIsSafeAndSkipsUnplacedEstates(): void
    {
        $sql = (new AreaSeedWriter(['town' => 4000], ['town' => 3000, 'estate' => 1200]))->sql(AreaCatalog::fromArray(self::data())->entries());

        self::assertStringContainsString("'ruiru'", $sql);
        self::assertStringContainsString('-1.1470000, 36.9600000, 4000', $sql);
        self::assertStringNotContainsString('kamakis', $sql, 'no centre yet');
        self::assertStringNotContainsString('gatongora', $sql);
        self::assertStringContainsString("'Githurai Kimbo', 'githurai-kimbo'", $sql);
        self::assertStringNotContainsString("'kiambu', 1, UTC", $sql, 'an OSM alias equal to a county slug is dropped');
        self::assertStringContainsString("slug NOT IN ('kiambu', 'ruiru', 'kimbo')", $sql);

        $data = self::data();
        $data['counties'][0]['areas'][0]['estates'][0] = ['name' => "Ting'ang'a", 'lat' => -1.1, 'lng' => 36.8];
        $sql = (new AreaSeedWriter([], []))->sql(AreaCatalog::fromArray($data)->entries());
        self::assertStringContainsString("'Ting''ang''a'", $sql, 'apostrophes are doubled, never backslash-escaped');
    }

    public function testShippedCatalogIsCleanAndTheSeedIsUpToDate(): void
    {
        $config = Config::load(dirname(__DIR__, 2) . '/config');
        $catalog = AreaCatalog::load($config->string('seo.areas.catalog'));
        self::assertSame([], $catalog->problems());

        /** @var array<string, int> $byPlace */
        $byPlace = (array) $config->get('seo.areas.radius_by_place', []);
        /** @var array<string, int> $byLevel */
        $byLevel = (array) $config->get('seo.areas.radius_by_level', []);
        $expected = (new AreaSeedWriter($byPlace, $byLevel))->sql($catalog->entries());

        self::assertSame($expected, file_get_contents($config->string('seo.areas.seed')), 'run `php bin/console areas:seed` after editing areas.json');
    }

    // ---- NominatimGeocoder -----------------------------------------------------------------

    /** @param list<array<string, mixed>> $hits */
    private static function reply(array $hits): HttpResponse
    {
        return new HttpResponse(200, (string) json_encode($hits));
    }

    /** @return array<string, mixed> */
    private static function hit(string $name, string $category, float $lat, float $lng, string $state, string $type = 'suburb', int $id = 7): array
    {
        return ['name' => $name, 'category' => $category, 'type' => $type, 'addresstype' => $type, 'lat' => (string) $lat, 'lon' => (string) $lng,
            'osm_type' => 'node', 'osm_id' => $id, 'address' => ['state' => $state], 'namedetails' => ['name' => $name, 'alt_name' => 'Old ' . $name]];
    }

    private function entry(string $name, string $level = CatalogEntry::ESTATE): CatalogEntry
    {
        return AreaCatalog::fromArray(['counties' => [['name' => 'Kiambu', 'areas' => [['name' => $level === CatalogEntry::TOWN ? $name : 'Ruiru', 'estates' => [$name]]]]]])
            ->entries()[$level === CatalogEntry::TOWN ? 1 : 2];
    }

    private function geocoder(FakeHttpClient $http): NominatimGeocoder
    {
        return new NominatimGeocoder($http, 'https://nominatim.example/search', 'KodiHub test', 1100, static function (int $us): void {
        });
    }

    public function testAcceptsANamedPlaceInTheRightCountyAndIdentifiesItself(): void
    {
        $http = new FakeHttpClient(self::reply([
            self::hit('Membley', 'place', -1.30, 36.80, 'Nairobi', 'suburb', 1),
            self::hit('Membley Primary', 'amenity', -1.16, 36.93, 'Kiambu', 'school', 2),
            self::hit('Membley', 'place', -1.1598, 36.9343, 'Kiambu', 'suburb', 3),
        ]));

        $match = $this->geocoder($http)->find($this->entry('Membley'), new GeoPoint(-1.147, 36.960));

        self::assertInstanceOf(GeoMatch::class, $match);
        self::assertSame('node/3', $match->osmRef);
        self::assertSame('suburb', $match->placeType);
        self::assertSame(['Old Membley'], $match->aliases);
        self::assertSame('Membley, Kiambu County, Kenya', $http->sent[0]['form']['q']);
        self::assertSame('KodiHub test', $http->sent[0]['headers']['User-Agent']);
    }

    public function testWardBoundariesAreTypedAsWardsAndFarMatchesAreRejected(): void
    {
        $ward = new FakeHttpClient(self::reply([self::hit('Theta', 'boundary', -1.1537, 37.0111, 'Kiambu', 'city')]));
        $match = $this->geocoder($ward)->find($this->entry('Theta'), new GeoPoint(-1.1015, 37.0160));
        self::assertInstanceOf(GeoMatch::class, $match);
        self::assertSame('ward', $match->placeType);

        $far = new FakeHttpClient(static fn (string $url, array $q): HttpResponse => self::reply(
            isset($q['bounded']) ? [] : [self::hit('Kiganjo', 'boundary', -0.80, 37.10, 'Kiambu', 'city')]
        ));
        $reason = $this->geocoder($far)->find($this->entry('Kiganjo'), new GeoPoint(-1.0367, 37.0775));
        self::assertIsString($reason);
        self::assertStringContainsString('km from its parent area', $reason);

        $wrongCounty = new FakeHttpClient(static fn (string $url, array $q): HttpResponse => self::reply(
            isset($q['bounded']) ? [] : [self::hit('Githurai', 'place', -1.2028, 36.9169, 'Nairobi')]
        ));
        self::assertSame("'Githurai' is in Nairobi", $this->geocoder($wrongCounty)->find($this->entry('Githurai')));
    }

    public function testFallsBackToAveragedStopsAndShopsNearTheParent(): void
    {
        $http = new FakeHttpClient(static fn (string $url, array $q): HttpResponse => self::reply(isset($q['bounded']) ? [
            self::hit('Naivas Supermarket, Kamakis', 'building', -1.1690, 36.9699, 'Kiambu', 'retail'),
            self::hit('KFC, Kamakis', 'amenity', -1.1704, 36.9703, 'Kiambu', 'fast_food'),
            self::hit('Kamakis', 'highway', -0.50, 36.50, 'Kiambu', 'bus_stop'),   // 70+ km away: ignored
            self::hit('Kamakis Lane', 'highway', -1.17, 36.97, 'Kiambu', 'residential'), // different name
        ] : []));

        $match = $this->geocoder($http)->find($this->entry('Kamakis'), new GeoPoint(-1.147, 36.960));

        self::assertInstanceOf(GeoMatch::class, $match);
        self::assertSame('approximate', $match->placeType);
        self::assertSame('approximate/2', $match->osmRef);
        self::assertEqualsWithDelta(-1.1697, $match->centre->lat, 0.0001);
        self::assertCount(2, $http->sent, 'one precise query, one fallback');
    }

    public function testNothingIsGuessedWhenNothingMatches(): void
    {
        $http = new FakeHttpClient(self::reply([self::hit('Somewhere Else', 'place', -1.15, 36.95, 'Kiambu')]));

        self::assertSame('no OpenStreetMap place with this name', $this->geocoder($http)->find($this->entry('Gitambaya')));
    }
}
