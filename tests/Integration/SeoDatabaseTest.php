<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Core\Config;
use App\Shared\Audit\AuditActor;
use App\Modules\Accounts\User;
use App\Modules\Accounts\UserRepository;
use App\Modules\Buildings\Building;
use App\Modules\Buildings\BuildingData;
use App\Modules\Buildings\BuildingRepository;
use App\Modules\Buildings\BuildingService;
use App\Modules\Listings\ListingData;
use App\Modules\Listings\ListingFilter;
use App\Modules\Listings\ListingRepository;
use App\Modules\Listings\ListingService;
use App\Modules\Moderation\DuplicateGuard;
use App\Modules\Moderation\ModerationRepository;
use App\Modules\Seo\AreaRepository;
use App\Modules\Seo\SeoPage;
use App\Modules\Seo\SeoPageRepository;
use App\Modules\Seo\SeoPageResolver;
use App\Modules\Seo\SeoRefresh;
use App\Modules\Seo\SeoVocabulary;
use App\Modules\Seo\Sitemap;
use App\Shared\Storage\Uploads\UploadRepository;
use App\Shared\Lookups\LookupTable;
use App\Shared\Support\FrozenClock;
use App\Shared\Support\Phone;
use App\Shared\Support\PublicId;
use App\Shared\Support\Geo\SpatialSql;

/**
 * seo_pages index gate, resolver and sitemap (design §15).
 * Needs migrations + seeds through 0053. Writes are cleaned up in tearDown.
 */
final class SeoDatabaseTest extends DatabaseTestCase
{
    use SharedServices;

    private FrozenClock $clock;
    private UserRepository $users;
    private BuildingRepository $buildings;
    private ListingRepository $listings;
    private AreaRepository $areas;
    private SeoPageRepository $pages;
    private SeoVocabulary $vocabulary;
    private int $ruakaId;

    /** @var list<string> */
    private array $usedPhones = [];
    /** @var list<int> */
    private array $buildingIds = [];
    /** @var list<int> */
    private array $listingIds = [];

    protected function setUp(): void
    {
        $this->clock = new FrozenClock('2026-12-07 09:00:00');
        $db = $this->db();
        $this->users = new UserRepository($db, $this->lookups($db));
        $this->buildings = new BuildingRepository($db, SpatialSql::detect($db));
        $this->listings = new ListingRepository($db, SpatialSql::detect($db), $this->lookups($db));
        $this->areas = new AreaRepository($db);
        $this->pages = new SeoPageRepository($db);
        $this->vocabulary = new SeoVocabulary(
            Config::load(dirname(__DIR__, 2) . '/config')->section('seo'),
            $this->lookups($db),
        );
        $ruaka = $this->areas->findBySlug('ruaka');
        self::assertNotNull($ruaka);
        $this->ruakaId = $ruaka->id;
    }

    protected function tearDown(): void
    {
        $db = $this->db();
        if ($this->listingIds !== []) {
            $ids = implode(',', $this->listingIds);
            $db->exec("DELETE FROM listing_photos WHERE listing_id IN ({$ids})");
            $db->exec("DELETE FROM listings WHERE id IN ({$ids})");
        }
        if ($this->buildingIds !== []) {
            $ids = implode(',', $this->buildingIds);
            $db->exec("DELETE FROM building_fibre_providers WHERE building_id IN ({$ids})");
            $db->exec("DELETE FROM buildings WHERE id IN ({$ids})");
        }
        // seo_pages rows for Ruaka carry test-listing counts — drop them; the next
        // seo:refresh rebuilds them from real data.
        $db->exec('DELETE FROM seo_pages WHERE area_id = ' . $this->ruakaId);
        foreach ($this->usedPhones as $phone) {
            $db->prepare(
                'DELETE ur FROM user_roles ur JOIN users u ON u.id = ur.user_id WHERE u.phone_e164 = :p'
            )->execute(['p' => $phone]);
            $db->prepare('DELETE FROM users WHERE phone_e164 = :p')->execute(['p' => $phone]);
        }
    }

    private function resolver(): SeoPageResolver
    {
        return new SeoPageResolver($this->vocabulary, $this->areas);
    }

    // ------------------------------------------------------------------ resolver

    public function testResolverGivesOkRedirectOr404(): void
    {
        $hit = $this->resolver()->resolve('bedsitters-for-rent-in-ruaka');
        self::assertSame('ok', $hit['status']);
        self::assertSame('c:bedsitter', SeoPage::typeKey($hit['type']));
        self::assertSame('ruaka', $hit['area']->slug);

        // The wrong wording for the kind 301s to the canonical one.
        $hit = $this->resolver()->resolve('bedsitters-to-let-in-ruaka');
        self::assertSame('redirect', $hit['status']);
        self::assertSame('/bedsitters-for-rent-in-ruaka', $hit['url']);

        // An area alias 301s to the area's own slug.
        $hit = $this->resolver()->resolve('bedsitters-for-rent-in-kitusuru');
        self::assertSame('redirect', $hit['status']);
        self::assertSame('/bedsitters-for-rent-in-kitisuru', $hit['url']);

        // Whole-kind groups work too.
        $hit = $this->resolver()->resolve('business-premises-to-let-in-ruaka');
        self::assertSame('ok', $hit['status']);
        self::assertSame('g:shop', SeoPage::typeKey($hit['type']));

        foreach (['castles-for-rent-in-ruaka', 'bedsitters-for-rent-in-atlantis', 'not-a-landing-page', 'bedsitters-for-rent-in'] as $bad) {
            self::assertSame('not_found', $this->resolver()->resolve($bad)['status'], $bad);
        }
    }

    // ------------------------------------------------------------------ index gate

    public function testTheIndexGate(): void
    {
        $key = 'c:bedsitter';
        $now = $this->clock->now();

        // New pair at min_live → indexable, indexed_since stamped.
        $this->pages->refreshAll([$this->pair($key, 5, 12000, 22000)], 3, 14, $now);
        $row = $this->mustFind($key);
        self::assertTrue($row->indexable);
        self::assertNotNull($row->indexedSince);
        self::assertNull($row->zeroSince);

        // Thin (1–2) drops immediately.
        $this->pages->refreshAll([$this->pair($key, 2)], 3, 14, $now);
        self::assertFalse($this->mustFind($key)->indexable);

        // Back to strength → indexable again, indexed_since re-stamped.
        $this->pages->refreshAll([$this->pair($key, 3)], 3, 14, $now);
        $row = $this->mustFind($key);
        self::assertTrue($row->indexable);
        self::assertSame('2026-12-07 09:00:00', $row->indexedSince?->format('Y-m-d H:i:s'));

        // Zero keeps the flag inside the grace window and stamps zero_since.
        $this->pages->refreshAll([$this->pair($key, 0)], 3, 14, $now->modify('+10 days'));
        $row = $this->mustFind($key);
        self::assertTrue($row->indexable, 'a quiet week must not flap the page out of the index');
        self::assertNotNull($row->zeroSince);

        // zero_since was stamped at +10 days; the page drops 14 days after that.
        $this->pages->refreshAll([$this->pair($key, 0)], 3, 14, $now->modify('+25 days'));
        $row = $this->mustFind($key);
        self::assertFalse($row->indexable);
        self::assertNull($row->indexedSince);
    }

    private function mustFind(string $typeKey): SeoPage
    {
        $row = $this->pages->find($typeKey, $this->ruakaId);
        self::assertNotNull($row);

        return $row;
    }

    /** @return array{type_key: string, area_id: int, live_count: int, min_rent: ?int, max_rent: ?int} */
    private function pair(string $key, int $count, ?int $min = null, ?int $max = null): array
    {
        return ['type_key' => $key, 'area_id' => $this->ruakaId, 'live_count' => $count, 'min_rent' => $min, 'max_rent' => $max];
    }

    // ------------------------------------------------------------------ refresh + sitemap

    public function testRefreshCountsLiveListingsPerPairAndSitemapOnlyListsIndexablePages(): void
    {
        $caretaker = $this->caretaker('field_agent');
        $building = $this->building($caretaker);

        // Three live bedsitters in Ruaka + one 1br.
        foreach ([12000, 15000, 18000] as $rent) {
            $this->post($caretaker, $building, ['category' => 'bedsitter', 'rent' => (string) $rent]);
        }
        $this->post($caretaker, $building, ['category' => '1br', 'rent' => '30000']);

        $refresh = new SeoRefresh($this->db(), $this->vocabulary, $this->areas, $this->pages, 3, 14);
        $pairs = $refresh->run($this->clock->now());
        self::assertGreaterThan(0, $pairs);

        // Live counts include listings left by earlier runs, so derive expectations
        // from the live query rather than assuming this test's posts are alone.
        $live = $this->listings->live(
            new ListingFilter(areaIds: [$this->ruakaId]),
            $this->clock->now()->modify('-7 days'),
        );
        $liveBedsitters = array_filter($live, static fn ($l): bool => $l->categoryCode === 'bedsitter');
        $rents = array_map(static fn ($l): int => $l->rent, $liveBedsitters);
        self::assertNotEmpty($rents, 'this test posted three bedsitters');

        $bedsitters = $this->mustFind('c:bedsitter');
        self::assertSame(count($liveBedsitters), $bedsitters->liveCount);
        self::assertSame($rents === [] ? null : min($rents), $bedsitters->minRent);
        self::assertSame($rents === [] ? null : max($rents), $bedsitters->maxRent);
        self::assertTrue($bedsitters->indexable);

        $houseKinds = array_filter($live, static fn ($l): bool => $l->kindCode === 'house');
        $houses = $this->mustFind('g:house');
        self::assertSame(count($houseKinds), $houses->liveCount, 'the group counts every house kind');
        self::assertTrue($houses->indexable);

        $stalls = $this->mustFind('c:stall');
        self::assertSame(0, $stalls->liveCount);
        self::assertFalse($stalls->indexable);

        // Sitemap: the indexable page and listings appear; thin pages do not.
        $file = tempnam(sys_get_temp_dir(), 'sitemap');
        self::assertNotFalse($file);
        $count = (new Sitemap(
            $this->db(), $this->vocabulary, $this->areas, $this->pages,
            new \App\Modules\Seo\AreaGuideRepository($this->db()),
            new \App\Modules\Seo\LandmarkRepository($this->db(), \App\Shared\Support\Geo\SpatialSql::detect($this->db())),
            $this->listings,
        ))
            ->build('https://kodihub.co.ke', $this->clock->now(), $file);
        $xml = (string) file_get_contents($file);
        unlink($file);

        self::assertGreaterThan(0, $count);
        self::assertStringContainsString('<loc>https://kodihub.co.ke/bedsitters-for-rent-in-ruaka</loc>', $xml);
        self::assertStringContainsString('<loc>https://kodihub.co.ke/houses-for-rent-in-ruaka</loc>', $xml);
        self::assertStringNotContainsString('stalls-to-let-in-ruaka', $xml);
        self::assertStringContainsString('/areas/ruaka', $xml);
        $first = $this->listings->forCaretaker($caretaker->id)[0] ?? null;
        self::assertNotNull($first);
        self::assertStringContainsString($first->url(), $xml);
    }

    private function caretaker(string $role = 'caretaker'): User
    {
        $phone = self::freshPhone();
        $this->usedPhones[] = $phone;
        $user = $this->users->create(
            (new PublicId($this->clock))->generate(),
            'Seo',
            'Caretaker',
            Phone::parse($phone),
            null,
            $this->clock->now(),
        );
        $this->users->addRole($user->id, $role);

        return $this->users->findByPhone(Phone::parse($phone)) ?? $user;
    }

    private function building(User $owner): Building
    {
        $data = BuildingData::fromInput([
            'name' => 'Seo Heights',
            'lat' => '-1.2009',
            'lng' => '36.7820',
            'area' => 'ruaka',
        ], $this->lookups($this->db()), $this->areas);

        $building = (new BuildingService(
            $this->buildings,
            $this->queue($this->db(), $this->clock),
            new PublicId($this->clock),
            $this->audit($this->db(), $this->clock),
            $this->clock,
        ))->create($owner, $data, new AuditActor($owner->id, null, 'test'));
        $this->buildingIds[] = $building->id;

        return $building;
    }

    /** @param array<string, mixed> $over */
    private function post(User $owner, Building $building, array $over = []): void
    {
        $data = ListingData::fromInput($over + [
            'category' => 'bedsitter',
            'rent' => '12000',
            'deposit_months' => '1',
            'water_deposit' => '0',
            'power_deposit' => '0',
            'agent_fee' => '0',
            'viewing_fee' => '0',
        ], $this->lookups($this->db()));

        $listing = (new ListingService(
            $this->listings,
            new UploadRepository($this->db(), $this->lookups($this->db())),
            new DuplicateGuard(new ModerationRepository($this->db())),
            $this->lookups($this->db()),
            new PublicId($this->clock),
            $this->audit($this->db(), $this->clock),
            $this->clock,
        ))->create($owner, $building, $data, new AuditActor($owner->id, null, 'test'));
        $this->listingIds[] = $listing->id;
    }
}
