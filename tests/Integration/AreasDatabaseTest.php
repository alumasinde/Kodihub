<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Core\Config;
use App\Modules\Seo\AreaRepository;
use App\Modules\Seo\SeoVocabulary;
use App\Shared\Lookups\LookupTable;
use App\Shared\Support\Geo\GeoPoint;
use App\Shared\Support\Geo\SpatialSql;
use PDOException;

/** Needs migrations 0048–0051 and seeds 019–020. Writes roll back. */
final class AreasDatabaseTest extends DatabaseTestCase
{
    use SharedServices;

    private function areas(): AreaRepository
    {
        return new AreaRepository($this->db());
    }

    public function testSeededTownsArePickableWithTheirCounty(): void
    {
        $labels = array_map(static fn ($a): string => $a->label(), $this->areas()->selectable());

        foreach (['Ruaka, Kiambu', 'Rosslyn, Gigiri', 'Two Rivers, Gigiri', 'Zimmerman, Roysambu', 'Kahawa Sukari, Ruiru'] as $label) {
            self::assertContains($label, $labels);
        }
        self::assertNotContains('Kiambu', $labels, 'counties are not pickable');
    }

    public function testFindBySlug(): void
    {
        $twoRivers = $this->areas()->findBySlug('two-rivers');

        self::assertNotNull($twoRivers);
        self::assertSame('estate', $twoRivers->level);
        self::assertSame('Gigiri', $twoRivers->parentName);
        self::assertTrue($twoRivers->contains(new GeoPoint(-1.2105, 36.7950)));
        self::assertNull($this->areas()->findBySlug("ruaka' OR '1'='1"));
        self::assertNull($this->areas()->findBySlug('nowhere'));
    }

    public function testAliasesResolveToTheirArea(): void
    {
        $hit = $this->areas()->resolveSlug('kitusuru');
        self::assertNotNull($hit);
        self::assertSame('kitisuru', $hit['area']->slug);
        self::assertTrue($hit['isAlias']);

        $own = $this->areas()->resolveSlug('kitisuru');
        self::assertFalse($own['isAlias'] ?? true);
        self::assertNull($this->areas()->resolveSlug('atlantis'));
        self::assertNull($this->areas()->resolveSlug('Kitusuru'), 'slugs are lowercase only');
    }

    public function testPickerGroupsEachAreaWithItsEstatesAndSearchableAliases(): void
    {
        $groups = $this->areas()->pickerGroups();
        $byLabel = array_column($groups, 'options', 'label');

        self::assertArrayHasKey('Ruiru — Kiambu', $byLabel);
        self::assertSame('ruiru', $byLabel['Ruiru — Kiambu'][0]['slug'], 'the area itself comes first');
        $kimbo = array_values(array_filter($byLabel['Ruiru — Kiambu'], static fn (array $o): bool => $o['slug'] === 'kimbo'));
        self::assertNotEmpty($kimbo);
        self::assertStringContainsString('githurai kimbo', $kimbo[0]['search']);

        $counties = array_map(static fn (array $g): string => explode(' — ', $g['label'])[1], $groups);
        self::assertSame(['Nairobi', 'Kiambu'], array_values(array_unique($counties)), 'grouped by county, in catalog order');
    }

    public function testTheDatabaseRejectsBadSlugsAndHalfCentres(): void
    {
        $db = $this->db();
        $level = $this->lookups($db)->id(LookupTable::AREA_LEVELS, 'estate');

        foreach ([['Bad Slug', null, null], ['ok-slug', -1.2, null]] as [$slug, $lat, $lng]) {
            $db->beginTransaction();
            try {
                $db->prepare('INSERT INTO areas (area_level_id, slug, name, centre_lat, centre_lng, created_at) VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())')
                    ->execute([$level, $slug, 'Test ' . bin2hex(random_bytes(4)), $lat, $lng]);
                self::fail("Inserted area with slug '{$slug}', lat {$lat}, lng " . var_export($lng, true));
            } catch (PDOException $e) {
                self::assertStringContainsStringIgnoringCase('chk_areas', $e->getMessage());
            } finally {
                $db->rollBack();
            }
        }
    }

    public function testShippedVocabularyMatchesTheSeededLookups(): void
    {
        $config = Config::load(dirname(__DIR__, 2) . '/config');
        $vocabulary = new SeoVocabulary($config->section('seo'), $this->lookups($this->db()));

        self::assertSame([], $vocabulary->problems());
    }

    public function testEveryBuildingHasAnAreaAndFreeTextIsGone(): void
    {
        $columns = $this->db()->query(
            "SELECT COLUMN_NAME, IS_NULLABLE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'buildings' AND COLUMN_NAME IN ('area', 'area_id')"
        );
        self::assertNotFalse($columns);

        self::assertSame(['area_id' => 'NO'], $columns->fetchAll(\PDO::FETCH_KEY_PAIR));
    }

    public function testABuildingCannotPointAtAMissingArea(): void
    {
        $db = $this->db();
        $spatial = SpatialSql::detect($db);

        $db->beginTransaction();
        try {
            $db->prepare(
                'INSERT INTO buildings (public_id, name, location, area_id, created_at)
                 VALUES (:pid, :name, ' . $spatial->geometryFromText(':loc') . ', :area, UTC_TIMESTAMP())'
            )->execute([
                'pid' => strtoupper(bin2hex(random_bytes(13))),
                'name' => 'Orphan',
                'loc' => $spatial->pointWkt(new GeoPoint(-1.21, 36.795)),
                'area' => 4_000_000_000,
            ]);
            self::fail('Inserted a building with an unknown area_id');
        } catch (PDOException $e) {
            self::assertStringContainsString('fk_buildings_area', $e->getMessage());
        } finally {
            $db->rollBack();
        }
    }
}
