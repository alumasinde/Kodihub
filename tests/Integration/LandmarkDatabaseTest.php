<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Modules\Seo\AreaRepository;
use App\Modules\Seo\Landmark;
use App\Modules\Seo\LandmarkRepository;
use App\Modules\Seo\LandmarkService;
use App\Shared\Audit\AuditActor;
use App\Shared\Support\Geo\GeoPoint;
use App\Shared\Support\Geo\SpatialSql;

/**
 * Landmark pages (S3, design §15): "near" = within the radius of any point, so a
 * road traced with several points catches units along it; only live listings,
 * nearest first; the seo_pages index gate; editor flow over HTTP.
 */
final class LandmarkDatabaseTest extends DatabaseTestCase
{
    use SharedServices;
    use ListingFixtures;
    use ContentFixtures;

    /** The fixture buildings' pin. */
    private const HERE = [-1.2009, 36.7820];

    private LandmarkRepository $landmarks;
    private LandmarkService $service;
    private AuditActor $actor;

    protected function setUp(): void
    {
        $this->bootFixtures();
        $db = $this->db();
        $this->landmarks = new LandmarkRepository($db, SpatialSql::detect($db));
        $this->service = new LandmarkService(
            $this->landmarks, $this->listings, new AreaRepository($db), $this->lookups($db),
            $this->audit($db, $this->clock), $this->clock,
        );
        $this->actor = new AuditActor(null, null, 'test');
    }

    protected function tearDown(): void
    {
        $this->cleanContent();
    }

    public function testNearMeansWithinRadiusOfAnyPointNearestFirst(): void
    {
        $near = $this->caretaker();
        $nearUnit = $this->unit($near);
        $far = $this->caretaker();
        $farUnit = $this->unit($far);
        // ~1.1 km east of HERE.
        $this->moveBuilding($far, new GeoPoint(self::HERE[0], self::HERE[1] + 0.01));

        $mall = $this->make('Zed Mall', [self::HERE], 800);
        $ids = array_map(static fn (array $n): int => $n['listing']->id, $this->service->near($mall));
        self::assertContains($nearUnit->id, $ids);
        self::assertNotContains($farUnit->id, $ids, '1.1 km is outside an 800 m radius');

        // A road: a far point plus one beside the second building catches both, nearest first.
        $road = $this->make('Zed Road', [[self::HERE[0] - 0.05, self::HERE[1]], [self::HERE[0], self::HERE[1] + 0.009]], 1200);
        $rows = array_values(array_filter(
            $this->service->near($road),
            static fn (array $n): bool => in_array($n['listing']->id, [$nearUnit->id, $farUnit->id], true),
        ));
        self::assertCount(2, $rows);
        self::assertSame($farUnit->id, $rows[0]['listing']->id, 'the unit beside the road point comes first');
        self::assertLessThan(200, $rows[0]['distance_m']);
        self::assertGreaterThan(900, $rows[1]['distance_m']);
    }

    public function testOnlyLiveListingsAreNear(): void
    {
        $caretaker = $this->caretaker();
        $stale = $this->unit($caretaker, '-8 days');
        $disputed = $this->unit($caretaker);
        $this->listings->markDisputed($disputed->id, $this->clock->now());
        $suspended = $this->caretaker();
        $hidden = $this->unit($suspended);
        $this->users->suspend($suspended->id, null, $this->clock->now());

        $ids = array_map(static fn (array $n): int => $n['listing']->id, $this->service->near($this->make('Zed Stage', [self::HERE], 500)));
        foreach ([$stale, $disputed, $hidden] as $l) {
            self::assertNotContains($l->id, $ids);
        }
    }

    public function testIndexGateAndPublishing(): void
    {
        // An empty spot in north Kiambu, so dev demo listings never count here.
        $lonely = [-0.9500, 36.9500];
        $caretaker = $this->caretaker();
        $units = [$this->unit($caretaker), $this->unit($caretaker), $this->unit($caretaker)];
        $this->moveBuilding($caretaker, new GeoPoint($lonely[0], $lonely[1]));
        $mall = $this->make('Zed Gate Mall', [$lonely], 300);
        $anon = $this->browserAs(null);

        // Draft: 404 and nothing counted yet.
        self::assertSame(404, $anon['get']($mall->url())->status());

        self::assertSame('published', $this->service->setPublished($mall->id, true, $mall->version, 1, $this->actor));
        $mall = $this->fresh2($mall->id);
        self::assertTrue($mall->slugLocked);
        self::assertSame(3, $mall->liveCount);
        self::assertTrue($mall->indexable);
        $page = $anon['get']($mall->url());
        self::assertSame(200, $page->status());
        self::assertStringContainsString('content="index, follow"', $page->body());
        self::assertStringContainsString('m from Zed Gate Mall', $page->body());
        self::assertSame(301, $anon['get']($mall->url(), ['page' => '2'])->status());

        // Units gone: indexable holds for 14 days at zero, then drops.
        foreach ($units as $u) {
            $this->listings->setStatus($u->id, 'taken', $caretaker->id, $this->clock->now());
        }
        $this->service->refresh($this->clock->now());
        $mall = $this->fresh2($mall->id);
        self::assertSame(0, $mall->liveCount);
        self::assertTrue($mall->indexable, 'a quiet week does not flap the page');
        $this->service->refresh($this->clock->now()->modify('+15 days'));
        self::assertFalse($this->fresh2($mall->id)->indexable);
        self::assertStringContainsString('content="noindex, follow"', $anon['get']($mall->url())->body());

        // A published slug never moves on rename.
        $data = $this->service->validate(['name' => 'Zed Renamed Mall', 'type' => 'mall', 'radius' => '300', 'points' => implode(',', $lonely)])['data'];
        self::assertSame('saved', $this->service->update($mall->id, $data, $mall->version, 1, $this->actor));
        self::assertSame($mall->slug, $this->fresh2($mall->id)->slug);

        self::assertSame('unpublished', $this->service->setPublished($mall->id, false, $this->fresh2($mall->id)->version, 1, $this->actor));
        self::assertSame(404, $anon['get']($mall->url())->status());
    }

    public function testValidation(): void
    {
        $outside = $this->service->validate(['name' => 'Mombasa Mall', 'type' => 'mall', 'radius' => '1500', 'points' => '-4.0435,39.6682']);
        self::assertSame('Every point must be in Nairobi or Kiambu.', $outside['errors']['points'] ?? null);

        $bad = $this->service->validate(['name' => 'New', 'type' => 'castle', 'radius' => '9000', 'points' => '1,2;oops', 'intro' => 'call 0712345678']);
        self::assertArrayHasKey('name', $bad['errors'], 'slug "new" is reserved for the create page');
        self::assertArrayHasKey('type', $bad['errors']);
        self::assertArrayHasKey('radius', $bad['errors']);
        self::assertArrayHasKey('points', $bad['errors']);
        self::assertArrayHasKey('intro', $bad['errors']);

        $tooMany = implode(';', array_fill(0, Landmark::MAX_POINTS + 1, implode(',', self::HERE)));
        self::assertArrayHasKey('points', $this->service->validate(['name' => 'Zed', 'type' => 'road', 'radius' => '500', 'points' => $tooMany])['errors']);
    }

    public function testEditorFlowOverHttp(): void
    {
        $editor = $this->staff('editor');
        $b = $this->browserAs($editor);
        self::assertSame(403, $this->browserAs($this->caretaker())['get']('/admin/landmarks')->status());

        self::assertSame(200, $b['get']('/admin/landmarks/new')->status());
        $name = 'Zed Http ' . bin2hex(random_bytes(3));
        $bad = $b['post']('/admin/landmarks', ['name' => $name, 'type' => 'mall', 'radius' => '1000', 'points' => '']);
        self::assertSame(422, $bad->status());
        self::assertStringContainsString('Click the map to place at least one point.', $bad->body());
        self::assertStringContainsString('value="' . $name . '"', $bad->body(), 'the form keeps what was typed');

        $b['get']('/admin/landmarks/new');
        $created = $b['post']('/admin/landmarks', ['name' => $name, 'type' => 'mall', 'radius' => '1000', 'points' => implode(',', self::HERE)]);
        self::assertSame(303, $created->status());
        $landmark = $this->landmarks->findBySlug(\App\Modules\Seo\Slug::make($name));
        self::assertNotNull($landmark);
        $this->fxLandmarkIds[] = $landmark->id;
        self::assertNotNull($landmark->areaId, 'the nearest area, for breadcrumbs');
        self::assertSame(1, (int) self::scalar($this->db(), "SELECT COUNT(*) FROM audit_logs WHERE action = 'landmark.created' AND entity_id = ?", [(string) $landmark->id]));

        // Same name again: refused, not a duplicate URL.
        $b['get']('/admin/landmarks/new');
        self::assertSame(422, $b['post']('/admin/landmarks', ['name' => $name, 'type' => 'mall', 'radius' => '1000', 'points' => implode(',', self::HERE)])->status());

        $b['get']('/admin/landmarks/' . $landmark->slug);
        $pub = $b['post']('/admin/landmarks/' . $landmark->slug . '/publish', ['publish' => '1', 'version' => (string) $landmark->version]);
        self::assertSame(303, $pub->status());
        self::assertSame(200, $this->browserAs(null)['get']($landmark->url())->status());
    }

    /**
     * @param list<array{float, float}> $points
     */
    private function make(string $name, array $points, int $radius): Landmark
    {
        $clean = $this->service->validate([
            'name' => $name . ' ' . bin2hex(random_bytes(3)),
            'type' => count($points) > 1 ? 'road' : 'mall',
            'radius' => (string) $radius,
            'points' => implode(';', array_map(static fn (array $p): string => $p[0] . ',' . $p[1], $points)),
        ]);
        self::assertSame([], $clean['errors']);
        $id = $this->service->create($clean['data'], 1, $this->actor);
        self::assertIsInt($id);
        $this->fxLandmarkIds[] = $id;

        return $this->fresh2($id);
    }

    private function fresh2(int $id): Landmark
    {
        $landmark = $this->landmarks->find($id);
        self::assertNotNull($landmark);

        return $landmark;
    }
}
