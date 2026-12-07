<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Core\Kernel;
use App\Modules\Seo\AreaGuide;
use App\Modules\Seo\AreaGuideRepository;
use App\Modules\Seo\AreaGuideService;
use App\Modules\Seo\Sitemap;
use App\Shared\Audit\AuditActor;

/**
 * Area guides (S3, design §15): drafts stay private until published, history is
 * append-only and restorable, a stale form never overwrites, contact details are
 * refused, text is escaped, and the index gate follows words or live stock.
 */
final class AreaGuideDatabaseTest extends DatabaseTestCase
{
    use SharedServices;
    use ListingFixtures;
    use ContentFixtures;

    private AreaGuideRepository $guides;
    private AreaGuideService $service;
    private AuditActor $actor;

    protected function setUp(): void
    {
        $this->bootFixtures();
        $this->guides = new AreaGuideRepository($this->db());
        $this->service = new AreaGuideService($this->guides, $this->audit($this->db(), $this->clock), $this->clock);
        $this->actor = new AuditActor(null, null, 'test');
    }

    protected function tearDown(): void
    {
        $this->cleanContent();
    }

    public function testDraftsArePrivateUntilPublishedAndHistoryRestores(): void
    {
        $area = $this->testArea();
        $editor = $this->staff('editor');
        $anon = $this->browserAs(null);

        $v1 = $this->sections('Quiet streets behind the mall.');
        self::assertSame(AreaGuideService::SAVED, $this->service->save($area, $v1, 'Ruaka-ish', 0, false, $editor->id, $this->actor));
        self::assertStringNotContainsString('Quiet streets', $anon['get']('/areas/' . $area->slug)->body(), 'a draft is not public');

        $state = $this->guides->state($area->id);
        self::assertNotNull($state);
        self::assertSame(AreaGuideService::PUBLISHED, $this->service->save($area, $v1, 'Ruaka-ish', $state['version'], true, $editor->id, $this->actor));
        $page = $anon['get']('/areas/' . $area->slug)->body();
        self::assertStringContainsString('Quiet streets behind the mall.', $page);
        self::assertStringContainsString('<meta name="description" content="Ruaka-ish">', $page);

        // A newer draft leaves the live text alone.
        $state = $this->guides->state($area->id);
        self::assertNotNull($state);
        $v2 = $this->sections('Busy now, new flats everywhere.');
        self::assertSame(AreaGuideService::SAVED, $this->service->save($area, $v2, null, $state['version'], false, $editor->id, $this->actor));
        self::assertStringContainsString('Quiet streets', $anon['get']('/areas/' . $area->slug)->body());
        self::assertSame('changed', $this->guides->statesByArea()[$area->id]['state']);

        // Restore copies the first revision into a new draft; nothing is rewritten.
        $revisions = $this->guides->revisions($area->id);
        self::assertCount(2, $revisions);
        $first = $revisions[count($revisions) - 1];
        $state = $this->guides->state($area->id);
        self::assertNotNull($state);
        self::assertSame('restored', $this->service->restore($area, $first->revisionId, $state['version'], $editor->id, $this->actor));
        $draft = $this->guides->draft($area->id);
        self::assertNotNull($draft);
        self::assertSame('Quiet streets behind the mall.', $draft->section('intro'));
        self::assertCount(3, $this->guides->revisions($area->id));

        foreach (['area_guide.saved', 'area_guide.published', 'area_guide.restored'] as $action) {
            self::assertGreaterThan(0, (int) self::scalar(
                $this->db(),
                'SELECT COUNT(*) FROM audit_logs WHERE action = ? AND entity_type = ? AND entity_id = ?',
                [$action, 'area', (string) $area->id],
            ), $action);
        }
    }

    public function testStaleFormIsRefusedAndRepeatsChangeNothing(): void
    {
        $area = $this->testArea();
        $editor = $this->staff('editor');
        $text = $this->sections('First words.');

        self::assertSame(AreaGuideService::SAVED, $this->service->save($area, $text, null, 0, false, $editor->id, $this->actor));
        // A second tab still holding version 0 must not overwrite.
        self::assertSame(AreaGuideService::CONFLICT, $this->service->save($area, $this->sections('Other words.'), null, 0, false, $editor->id, $this->actor));
        $draft = $this->guides->draft($area->id);
        self::assertNotNull($draft);
        self::assertSame('First words.', $draft->section('intro'));

        $state = $this->guides->state($area->id);
        self::assertNotNull($state);
        self::assertSame(AreaGuideService::UNCHANGED, $this->service->save($area, $text, null, $state['version'], false, $editor->id, $this->actor));
        self::assertCount(1, $this->guides->revisions($area->id), 'saving the same text writes no revision');
        self::assertSame('unchanged', $this->service->unpublish($area, $state['version'], $editor->id, $this->actor));
    }

    public function testValidationRefusesContactDetailsAndOutputIsEscaped(): void
    {
        $bad = AreaGuideService::validate(['intro' => 'Call 0712 345 678 today', 'water_power' => 'see www.example.com', 'meta_description' => str_repeat('a', 161)]);
        self::assertArrayHasKey('intro', $bad['errors']);
        self::assertArrayHasKey('water_power', $bad['errors']);
        self::assertArrayHasKey('meta_description', $bad['errors']);

        $ok = AreaGuideService::validate(['intro' => "  Line one\r\n\r\n\r\n\r\n- <script>alert(1)</script>\n- M-Pesa shops on every corner  ", 'rent_notes' => '']);
        self::assertSame([], $ok['errors'], 'M-Pesa is an amenity in a guide, not a scam phrase');
        self::assertNull($ok['sections']['rent_notes']);
        $html = (new AreaGuide(1, 1, $ok['sections'], null, 0, $this->clock->now()))->rendered('Zed')[0]['html'];
        self::assertSame("<p>Line one</p>\n<ul><li>&lt;script&gt;alert(1)&lt;/script&gt;</li><li>M-Pesa shops on every corner</li></ul>", $html);
    }

    public function testIndexGateFollowsWordsOrLiveStock(): void
    {
        $area = $this->testArea();
        $editor = $this->staff('editor');
        $anon = $this->browserAs(null);
        $path = '/areas/' . $area->slug;

        self::assertStringContainsString('content="noindex, follow"', $anon['get']($path)->body(), 'empty area page is thin');
        self::assertStringNotContainsString($path . '<', $this->sitemap());

        // A published guide of 150+ words earns indexing on its own.
        $long = $this->sections(trim(str_repeat('Quiet tarmac streets with steady water. ', 40)));
        $this->service->save($area, $long, null, 0, true, $editor->id, $this->actor);
        self::assertStringContainsString('content="index, follow"', $anon['get']($path)->body());
        self::assertStringContainsString($path . '<', $this->sitemap());

        $state = $this->guides->state($area->id);
        self::assertNotNull($state);
        self::assertSame('unpublished', $this->service->unpublish($area, $state['version'], $editor->id, $this->actor));
        self::assertStringContainsString('content="noindex, follow"', $anon['get']($path)->body());

        // Three live listings index it without a guide, and the facts block appears.
        $caretaker = $this->caretaker();
        $this->unit($caretaker);
        $this->unit($caretaker);
        $this->unit($caretaker);
        $this->moveBuilding($caretaker);
        $page = $anon['get']($path)->body();
        self::assertStringContainsString('content="index, follow"', $page);
        self::assertStringContainsString('Rent in ' . $area->name . ' today', $page);
        self::assertStringContainsString('KSh 18,000', $page);
        self::assertStringContainsString($path . '<', $this->sitemap());

        // Query strings fold into the canonical URL.
        self::assertSame(301, $anon['get']($path, ['utm' => 'x'])->status());
    }

    public function testEditorPagesOverHttp(): void
    {
        $area = $this->testArea();
        $editor = $this->staff('editor');
        $base = '/admin/areas/' . $area->slug;

        $anon = $this->browserAs(null);
        $login = $anon['get']('/admin/areas');
        self::assertSame(303, $login->status());
        self::assertStringStartsWith('/login', $login->headers()['Location'] ?? '');
        self::assertSame(403, $this->browserAs($this->caretaker())['get']('/admin/areas')->status());

        $b = $this->browserAs($editor);
        self::assertSame(200, $b['get']('/admin/areas', ['q' => strtolower($area->name)])->status());
        self::assertSame(403, $b['get']('/admin/users')->status(), 'editors do not manage users');
        self::assertSame(200, $b['get']($base)->status());

        self::assertSame(403, $b['post']($base, ['_token' => 'forged', 'intro' => 'x', 'version' => '0'])->status());

        // Contact details: 422, the form comes back with the editor's text intact.
        $bad = $b['post']($base, ['intro' => 'Ring 0722 000 111 for keys', 'version' => '0', 'intent' => 'save']);
        self::assertSame(422, $bad->status());
        self::assertStringContainsString('No phone numbers', $bad->body());
        self::assertStringContainsString('Ring 0722 000 111 for keys', $bad->body());
        self::assertNull($this->guides->state($area->id));

        $b['get']($base);
        $ok = $b['post']($base, ['intro' => 'Leafy and calm.', 'version' => '0', 'intent' => 'publish']);
        self::assertSame(303, $ok->status());
        self::assertStringEndsWith('?done=published', $ok->headers()['Location'] ?? '');
        self::assertStringContainsString('Leafy and calm.', $this->browserAs(null)['get']('/areas/' . $area->slug)->body());

        // Editing with the old version after that publish is a conflict, not an overwrite.
        $b['get']($base);
        $stale = $b['post']($base, ['intro' => 'Overwrite?', 'version' => '0', 'intent' => 'save']);
        self::assertSame(409, $stale->status());
        self::assertStringContainsString('Someone else changed this guide', $stale->body());
    }

    /** @return array<string, ?string> */
    private function sections(string $intro): array
    {
        return array_merge(array_fill_keys(array_keys(AreaGuide::SECTIONS), null), ['intro' => $intro]);
    }

    private function sitemap(): string
    {
        $kernel = new Kernel(dirname(__DIR__, 2));
        $kernel->boot();
        $sitemap = $kernel->container()->get('seo.sitemap');
        self::assertInstanceOf(Sitemap::class, $sitemap);
        $file = tempnam(sys_get_temp_dir(), 'sm');
        self::assertNotFalse($file);
        $sitemap->build('https://x.test', $this->clock->now(), $file);
        $xml = (string) file_get_contents($file);
        unlink($file);

        return $xml;
    }
}
