<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Core\Http\FileSessionStore;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Http\Session;
use App\Core\Kernel;
use App\Modules\Accounts\AuthSessionRepository;
use App\Modules\Accounts\User;
use App\Modules\Admin\Workspace;
use App\Modules\Admin\WorkspaceRepository;
use App\Modules\Leads\LeadRepository;
use App\Modules\Listings\MyDashboard;
use App\Modules\Renewals\RenewalRepository;

/**
 * Dashboards (design §17): where each account lands, what its sidebar shows,
 * the caretaker overview buckets, and the one-tap Still vacant / Taken actions.
 */
final class WorkspaceDatabaseTest extends DatabaseTestCase
{
    use SharedServices;
    use ListingFixtures;

    private AuthSessionRepository $sessions;

    /** @var list<string> */
    private array $fxSessionIds = [];
    private ?FileSessionStore $fxStore = null;

    protected function setUp(): void
    {
        $this->bootFixtures();
        $this->sessions = new AuthSessionRepository($this->db());
    }

    protected function tearDown(): void
    {
        foreach ($this->fxSessionIds as $id) {
            $this->db()->prepare('DELETE FROM sessions WHERE id = ?')->execute([$id]);
            $this->fxStore?->delete($id);
        }
        $this->cleanFixtures();
    }

    public function testHomePathAndSidebarFollowRoles(): void
    {
        $caretaker = $this->caretaker();
        $moderator = $this->withRoles('moderator');
        $field = $this->withRoles('field_agent');
        $admin = $this->withRoles('admin');
        $adminWhoLets = $this->withRoles('admin', 'caretaker');

        self::assertSame('/my', $caretaker->homePath());
        self::assertSame('/admin', $moderator->homePath());
        self::assertSame('/field', $field->homePath());
        self::assertSame('/admin', $admin->homePath());

        $ws = new Workspace(new WorkspaceRepository($this->db()));
        $keys = static fn (array $nav): array => array_column($nav['items'], 'key');

        $c = $ws->for($caretaker, '/my/listings/new');
        self::assertSame('Caretaker', $c['label']);
        self::assertSame(['overview', 'listings', 'post', 'buildings', 'leads', 'account'], $keys($c));
        // Longest matching prefix wins: "Post a vacancy", not "Listings".
        self::assertSame(['post'], array_column(array_filter($c['items'], static fn (array $i): bool => $i['active']), 'key'));
        self::assertLessThanOrEqual(5, count(array_filter($c['items'], static fn (array $i): bool => $i['tab'])));

        // Nobody gets a link they would hit a 403 on.
        $m = $keys($ws->for($moderator, '/moderation'));
        self::assertContains('review', $m);
        self::assertNotContains('users', $m);
        self::assertNotContains('field', $m);
        self::assertNotContains('guides', $m);

        $f = $keys($ws->for($field, '/field'));
        self::assertContains('field', $f);
        self::assertNotContains('overview', $f);
        self::assertNotContains('review', $f);

        $a = $keys($ws->for($admin, '/admin'));
        foreach (['overview', 'review', 'field', 'guides', 'users', 'audit'] as $key) {
            self::assertContains($key, $a);
        }
        self::assertNotContains('listings', $a);
        self::assertContains('listings', $keys($ws->for($adminWhoLets, '/admin')));
    }

    public function testDashboardBucketsAtTheEdges(): void
    {
        $owner = $this->caretaker();
        $fresh = $this->unit($owner, '-4 days -23 hours');
        $due = $this->unit($owner, '-5 days -1 minute');
        $last = $this->unit($owner, '-6 days -23 hours');
        $off = $this->unit($owner, '-7 days -1 minute');
        $taken = $this->unit($owner);
        $this->listings->setStatus($taken->id, 'taken', $owner->id, $this->clock->now());
        $disputed = $this->unit($owner);
        $this->db()->prepare('UPDATE listings SET status_id = (SELECT id FROM listing_statuses WHERE code = ?) WHERE id = ?')
            ->execute(['disputed', $disputed->id]);

        $all = array_map(fn ($l) => $this->fresh($l), [$fresh, $due, $last, $off, $taken, $disputed]);
        $dash = new MyDashboard($all, [$fresh->id => 2, $due->id => 1], $this->clock->now());

        self::assertSame([$last->id, $due->id], array_map(static fn ($l): int => $l->id, $dash->buckets['confirm']), 'oldest first');
        self::assertSame(3, $dash->count('live'));
        self::assertSame([$off->id], array_map(static fn ($l): int => $l->id, $dash->buckets['off']));
        self::assertSame(1, $dash->count('taken'));
        self::assertSame(1, $dash->count('disputed'));
        self::assertSame(4, $dash->needsAction()); // 2 confirm + 1 off + 1 disputed
        self::assertSame(3, $dash->rentersThisWeek());
    }

    public function testLeadsSummaryCountsDistinctRenters(): void
    {
        $owner = $this->caretaker();
        $unit = $this->unit($owner);
        $leads = new LeadRepository($this->db(), $this->lookups($this->db()));
        $now = $this->clock->now();
        $leads->record($unit->id, 'call', 'v1', $now);
        $leads->record($unit->id, 'call', 'v1', $now);          // same renter again
        $leads->record($unit->id, 'whatsapp', 'v2', $now->modify('-3 days'));
        $leads->record($unit->id, 'call', 'v3', $now->modify('-20 days'));
        $leads->record($unit->id, 'call', 'v4', $now->modify('-40 days')); // out of range

        $s = $leads->summaryPerListing([$unit->id], $now->modify('-7 days'), $now->modify('-30 days'));
        self::assertSame(['week' => 2, 'month' => 3, 'call' => 2, 'whatsapp' => 1], $s[$unit->id]);
        self::assertSame([], $leads->summaryPerListing([], $now, $now));
    }

    public function testCaretakerConfirmsAndMarksTakenFromTheDashboard(): void
    {
        $owner = $this->caretaker();
        $off = $this->unit($owner, '-8 days');
        $other = $this->unit($this->caretaker());
        $send = $this->browser($owner);

        // Listings: the unit off the map is under "Needs you" with both buttons; a live one is not.
        $live = $this->unit($owner);
        $needs = $send('GET', '/my/listings', [], true, ['show' => 'action']);
        self::assertSame(200, $needs->status());
        self::assertStringContainsString('/my/listings/' . $off->publicId . '/confirm', $needs->body());
        self::assertStringNotContainsString($live->publicId, $needs->body());
        $all = $send('GET', '/my/listings')->body();
        self::assertStringNotContainsString('/my/listings/' . $live->publicId . '/confirm', $all, 'no reminder for a fresh unit');
        self::assertStringContainsString('/my/listings/' . $live->publicId . '/taken', $all);
        self::assertSame(200, $send('GET', '/my/listings', [], true, ['show' => 'nonsense'])->status());
        self::assertStringContainsString('2 open units', $send('GET', '/my/buildings')->body());

        $home = $send('GET', '/my');
        self::assertSame(200, $home->status());
        self::assertSame('no-store', $home->headers()['Cache-Control'] ?? null);
        self::assertStringContainsString('noindex', $home->headers()['X-Robots-Tag'] ?? '');
        self::assertStringContainsString('Off the map', $home->body());
        self::assertStringContainsString('/my/listings/' . $off->publicId . '/confirm', $home->body());

        // Without the CSRF token: refused, nothing changes.
        self::assertSame(403, $send('POST', '/my/listings/' . $off->publicId . '/confirm', [], false)->status());
        self::assertFalse($this->fresh($off)->isLive($this->clock->now()));

        // An open SMS question for the unit is answered by the web tap too.
        $renewals = new RenewalRepository($this->db(), $this->lookups($this->db()));
        $renewalId = $renewals->create($off->id, hash('sha256', bin2hex(random_bytes(8))), $this->clock->now()->modify('-1 day'));

        $ok = $send('POST', '/my/listings/' . $off->publicId . '/confirm', ['back' => '/my/listings']);
        self::assertSame(303, $ok->status());
        self::assertSame('/my/listings?done=confirmed', $ok->headers()['Location'] ?? null);
        self::assertTrue($this->fresh($off)->isLive(new \DateTimeImmutable()));
        self::assertNull($renewals->openForListing($off->id));
        self::assertNotNull($renewals->find($renewalId)?->answeredAt);

        // Taken: off the map and audited; a second tap changes nothing.
        $t = $send('POST', '/my/listings/' . $off->publicId . '/taken', ['back' => 'https://evil.example']);
        self::assertSame('/my?done=taken', $t->headers()['Location'] ?? null);
        self::assertSame('taken', $this->fresh($off)->statusCode);
        $audit = $this->db()->prepare("SELECT changes FROM audit_logs WHERE action = 'listing.taken' AND entity_id = ? ORDER BY id DESC LIMIT 1");
        $audit->execute([$off->publicId]);
        self::assertStringContainsString('"web"', (string) $audit->fetchColumn());

        $again = $send('POST', '/my/listings/' . $off->publicId . '/taken', []);
        self::assertSame('/my?done=unchanged', $again->headers()['Location'] ?? null);

        // Another caretaker's unit looks exactly like a missing one.
        self::assertSame(404, $send('POST', '/my/listings/' . $other->publicId . '/taken', [])->status());
        self::assertSame('active', $this->fresh($other)->statusCode);

        self::assertSame(200, $send('GET', '/my/leads')->status());
        self::assertSame(200, $send('GET', '/my/account')->status());
    }

    public function testStaffLandOnTheirOwnOverview(): void
    {
        $moderator = $this->browser($this->withRoles('moderator'));
        $page = $moderator('GET', '/admin');
        self::assertSame(200, $page->status());
        self::assertStringContainsString('Review queue', $page->body());
        self::assertStringNotContainsString('Latest audit entries', $page->body());

        $field = $this->browser($this->withRoles('field_agent'));
        $go = $field('GET', '/admin');
        self::assertSame(303, $go->status());
        self::assertSame('/field', $go->headers()['Location'] ?? null);

        $caretaker = $this->browser($this->caretaker());
        self::assertSame(403, $caretaker('GET', '/admin')->status());
    }

    private function withRoles(string ...$roles): User
    {
        $user = $this->caretaker();
        $this->users->setRoles($user->id, $roles[0]);
        foreach (array_slice($roles, 1) as $role) {
            $this->users->addRole($user->id, $role);
        }
        $this->users->markPhoneVerified($user->id, $this->clock->now());
        $found = $this->users->find($user->id);
        self::assertNotNull($found);

        return $found;
    }

    /**
     * A browser signed in as $user. POSTs carry the CSRF token from the last
     * page it rendered unless $withToken is false.
     *
     * @return \Closure(string, string, array<string, string>=, bool=, array<string, string>=): Response
     */
    private function browser(User $user): \Closure
    {
        $kernel = new Kernel(dirname(__DIR__, 2));
        $kernel->boot();
        $store = $this->fxStore ??= new FileSessionStore(dirname(__DIR__, 2) . '/var/sessions');
        $session = new Session($store, $store->newId(), [], 604800, false);
        $session->set('user_id', $user->id);
        $session->save();
        $this->sessions->create($session->id(), $user->id, 'test-ip', $kernel->container()->get('hasher')->keyed('ua|'), $this->clock->now()->modify('+7 days'), $this->clock->now());
        $this->fxSessionIds[] = $session->id();

        $cookies = ['KH_SID' => $session->id()];
        $server = ['REMOTE_ADDR' => '10.' . random_int(0, 255) . '.' . random_int(0, 255) . '.' . random_int(1, 254)];
        $token = '';

        return static function (string $method, string $path, array $body = [], bool $withToken = true, array $query = []) use ($kernel, $cookies, $server, &$token): Response {
            if ($method === 'POST' && $withToken) {
                $body += ['_token' => $token];
            }
            $response = $kernel->handle(new Request($method, $path, $query, $body, [], $cookies, $server));
            if (preg_match('/name="_token" value="([^"]+)"/', $response->body(), $t) === 1) {
                $token = $t[1];
            }

            return $response;
        };
    }
}
