<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Core\Http\FileSessionStore;
use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Session;
use App\Core\Kernel;
use App\Modules\Accounts\AuthSessionRepository;
use App\Modules\Accounts\User;
use App\Modules\Admin\AdminRepository;
use App\Modules\Admin\AdminService;
use App\Modules\Admin\AuditRepository;
use App\Shared\Audit\AuditActor;

/**
 * Admin (M17, design §8 audit + §11 routes): the back office searches users,
 * suspends/restores them and edits roles — every action lands in audit_logs —
 * and the audit browser reads the append-only table back.
 */
final class AdminDatabaseTest extends DatabaseTestCase
{
    use SharedServices;
    use ListingFixtures;

    private AuthSessionRepository $sessions;
    private AuditRepository $auditRepo;
    private AuditActor $actor;

    /** @var list<string> Session ids created for HTTP checks. */
    private array $fxSessionIds = [];
    private ?FileSessionStore $fxStore = null;

    protected function setUp(): void
    {
        $this->bootFixtures();
        $db = $this->db();
        $this->sessions = new AuthSessionRepository($db);
        $this->auditRepo = new AuditRepository($db);
        $this->actor = new AuditActor(null, null, 'test');
    }

    protected function tearDown(): void
    {
        foreach ($this->fxSessionIds as $id) {
            $this->db()->prepare('DELETE FROM sessions WHERE id = ?')->execute([$id]);
            $this->fxStore?->delete($id);
        }
        $this->cleanFixtures();
    }

    public function testSuspendLandsInAuditLogAndKillsSessions(): void
    {
        $admin = $this->admin();
        $target = $this->caretaker();

        // An open session: suspension must kill it at once, not wait for the idle check.
        $this->sessions->create('sess-' . bin2hex(random_bytes(6)), $target->id, 'ip', 'ua', $this->clock->now()->modify('+1 day'), $this->clock->now());

        self::assertSame('suspended', $this->service()->suspend($admin, $target, 'scam pattern', $this->actor));
        self::assertNotNull(self::scalar($this->db(), 'SELECT suspended_at FROM users WHERE id = ?', [$target->id]));
        self::assertSame(0, (int) self::scalar($this->db(), 'SELECT COUNT(*) FROM sessions WHERE user_id = ?', [$target->id]));

        $row = $this->lastAudit('user.suspended');
        self::assertSame('user', $row['entity_type']);
        self::assertSame((string) $target->id, $row['entity_id']);
        self::assertStringContainsString('scam pattern', (string) $row['changes']);

        self::assertSame('account_suspended', $this->lastTemplate($target->phone->e164()));
    }

    public function testUnsuspendRestoresAndAudits(): void
    {
        $admin = $this->admin();
        $target = $this->caretaker();
        $service = $this->service();

        $service->suspend($admin, $target, 'check', $this->actor);
        // The service reads suspension off the model, so hand it a fresh one.
        $fresh = $this->users->find($target->id);
        self::assertNotNull($fresh);
        self::assertSame('restored', $service->unsuspend($admin, $fresh, 'appeal won', $this->actor));

        self::assertNull(self::scalar($this->db(), 'SELECT suspended_at FROM users WHERE id = ?', [$target->id]));
        $row = $this->lastAudit('user.unsuspended');
        self::assertSame((string) $target->id, $row['entity_id']);
        self::assertSame('account_restored', $this->lastTemplate($target->phone->e164()));

        // Idempotent: a second restore is a no-op, not an error or a second row.
        $again = $this->users->find($target->id);
        self::assertNotNull($again);
        self::assertSame('already', $service->unsuspend($admin, $again, null, $this->actor));
        self::assertSame(
            1,
            (int) self::scalar($this->db(), "SELECT COUNT(*) FROM audit_logs WHERE action = 'user.unsuspended' AND entity_id = ?", [(string) $target->id]),
        );
    }

    public function testSuspendGuards(): void
    {
        $admin = $this->admin();
        $other = $this->admin();

        try {
            $this->service()->suspend($admin, $admin, 'self', $this->actor);
            self::fail('suspended own account');
        } catch (HttpException $e) {
            self::assertSame(400, $e->status());
        }
        try {
            $this->service()->suspend($admin, $other, 'admin', $this->actor);
            self::fail('suspended another admin');
        } catch (HttpException $e) {
            self::assertSame(403, $e->status());
        }
    }

    public function testSetRolesAuditedAndApplies(): void
    {
        $admin = $this->admin();
        $target = $this->caretaker();
        self::assertFalse($target->hasPermission('building.manage'));

        // Field agent is the staff role the back office may grant (office roles come from staff:create).
        self::assertSame('saved', $this->service()->setRoles($admin, $target, ['caretaker', 'field_agent'], $this->actor));

        $fresh = $this->users->find($target->id);
        self::assertNotNull($fresh);
        self::assertTrue($fresh->hasRole('field_agent'));
        self::assertTrue($fresh->hasPermission('building.manage'));

        $row = $this->lastAudit('user.roles_changed');
        self::assertSame((string) $target->id, $row['entity_id']);
        self::assertStringContainsString('field_agent', (string) $row['changes']);

        // Same set again: nothing to write, nothing to audit.
        self::assertSame('unchanged', $this->service()->setRoles($admin, $fresh, ['field_agent', 'caretaker'], $this->actor));
    }

    public function testRoleGuards(): void
    {
        $admin = $this->admin();
        $target = $this->caretaker();

        try {
            $this->service()->setRoles($admin, $admin, ['caretaker'], $this->actor);
            self::fail('edited own roles');
        } catch (HttpException $e) {
            self::assertSame(400, $e->status());
        }
        try {
            $this->service()->setRoles($admin, $target, ['bogus-role'], $this->actor);
            self::fail('accepted an unknown role');
        } catch (HttpException $e) {
            self::assertSame(400, $e->status());
        }
        try {
            $this->service()->setRoles($admin, $target, [], $this->actor);
            self::fail('accepted an empty role set');
        } catch (HttpException $e) {
            self::assertSame(400, $e->status());
        }
    }

    public function testBackOfficeNeverRemovesTheAdminRole(): void
    {
        $admin = $this->admin();
        $other = $this->admin();

        // Unticking everything office-side changes only the phone roles; admin stays.
        // Office roles change on the server (staff:roles), so a back office can never lock itself out.
        self::assertSame('saved', $this->service()->setRoles($admin, $other, ['caretaker'], $this->actor));
        $after = $this->users->find($other->id);
        self::assertNotNull($after);
        self::assertTrue($after->hasRole('admin'));
        self::assertTrue($after->hasRole('caretaker'));
    }

    public function testUserSearch(): void
    {
        $target = $this->caretaker();
        $repo = new AdminRepository($this->db());

        $byPhone = $repo->searchUsers(substr($target->phone->e164(), -6), null, null, 1, 25);
        self::assertContains($target->publicId, array_column($byPhone['rows'], 'public_id'));

        $byName = $repo->searchUsers($target->firstName . ' ' . $target->lastName, null, null, 1, 25);
        self::assertContains($target->publicId, array_column($byName['rows'], 'public_id'));

        // LIKE wildcards in the box are plain characters, not "match everything".
        self::assertSame(0, $repo->searchUsers('%', null, null, 1, 25)['total']);
        self::assertSame(0, $repo->searchUsers('_', null, null, 1, 25)['total']);
        // Page numbers far past the end are clamped, not turned into huge offsets.
        self::assertSame([], $repo->searchUsers(null, null, null, PHP_INT_MAX, 25)['rows']);

        $byRole = $repo->searchUsers(null, 'moderator', null, 1, 25);
        self::assertNotContains($target->publicId, array_column($byRole['rows'], 'public_id'));

        $this->service()->suspend($this->admin(), $target, 'x', $this->actor);
        $suspended = $repo->searchUsers(null, null, 'suspended', 1, 25);
        self::assertContains($target->publicId, array_column($suspended['rows'], 'public_id'));
    }

    public function testAuditBrowseFilters(): void
    {
        $admin = $this->admin();
        $target = $this->caretaker();
        // A user actor, so the browser's actor-name join has someone to join.
        $this->service()->suspend($admin, $target, 'filter me', new AuditActor($admin->id, null, 'test'));

        $rows = $this->auditRepo->browse(['action' => 'suspend'], 1, 25)['rows'];
        self::assertContains('user.suspended', array_column($rows, 'action'));

        $rows = $this->auditRepo->browse(['entity_type' => 'user', 'entity_id' => (string) $target->id], 1, 25)['rows'];
        self::assertNotEmpty($rows);
        foreach ($rows as $row) {
            self::assertSame('user', $row['entity_type']);
        }

        // The forUser trail joins actor names for the detail page.
        $trail = $this->auditRepo->forUser($target->id, $target->publicId);
        self::assertNotEmpty($trail);
        self::assertSame('user.suspended', $trail[0]['action']);
        self::assertNotSame('', $trail[0]['actor_name']);
    }

    public function testPagesOverHttp(): void
    {
        $admin = $this->admin();
        $target = $this->caretaker();
        $otherAdmin = $this->admin();

        [$kernel, $sessionId] = $this->signIn($admin);
        $server = ['REMOTE_ADDR' => '10.8.8.8'];
        $cookies = ['KH_SID' => $sessionId];

        // Anonymous and caretakers stay out.
        $anon = $kernel->handle(new Request('GET', '/admin', [], [], [], [], $server));
        self::assertSame(303, $anon->status());
        self::assertStringStartsWith('/login', $anon->headers()['Location'] ?? '');
        [$k2, $sid2] = $this->signIn($target);
        $denied = $k2->handle(new Request('GET', '/admin', [], [], [], ['KH_SID' => $sid2], $server));
        self::assertSame(403, $denied->status());

        $dash = $kernel->handle(new Request('GET', '/admin', [], [], [], $cookies, $server));
        self::assertSame(200, $dash->status());
        self::assertStringContainsString('Needs attention', $dash->body());
        self::assertStringContainsString('Recent activity', $dash->body());

        $list = $kernel->handle(new Request('GET', '/admin/users', [], [], [], $cookies, $server));
        self::assertSame(200, $list->status());
        self::assertStringContainsString($target->phone->e164(), $list->body());

        $page = $kernel->handle(new Request('GET', '/admin/users/' . $target->publicId, [], [], [], $cookies, $server));
        self::assertSame(200, $page->status());
        self::assertStringContainsString($target->phone->e164(), $page->body());
        preg_match('/name="_token" value="([^"]+)"/', $page->body(), $t);
        $token = $t[1] ?? '';
        self::assertNotSame('', $token, 'no CSRF token on the user page');

        // The milestone acceptance: suspend over HTTP, audited.
        $suspend = $kernel->handle(new Request(
            'POST', '/admin/users/' . $target->publicId . '/suspend',
            [], ['_token' => $token, 'note' => 'fake listings'], [], $cookies, $server,
        ));
        self::assertSame(303, $suspend->status());
        self::assertNotNull(self::scalar($this->db(), 'SELECT suspended_at FROM users WHERE id = ?', [$target->id]));
        $row = $this->lastAudit('user.suspended');
        self::assertSame((string) $target->id, $row['entity_id']);
        self::assertSame($admin->id, (int) $row['actor_user_id']);

        // The audit browser shows the row; the filter finds it again.
        $auditPage = $kernel->handle(new Request('GET', '/admin/audit', ['action' => 'suspended'], [], [], $cookies, $server));
        self::assertSame(200, $auditPage->status());
        self::assertStringContainsString('action-tag--user', $auditPage->body());
        self::assertStringContainsString('suspended', $auditPage->body());
        self::assertStringContainsString((string) $target->id, $auditPage->body());

        // "All entries" for a person: by them or about them, under either id form.
        $theirs = $kernel->handle(new Request('GET', '/admin/audit', ['user' => $target->publicId], [], [], $cookies, $server));
        self::assertSame(200, $theirs->status());
        self::assertStringContainsString('fake listings', $theirs->body());

        // A failed action explains itself once, from the session; text in the URL is never shown.
        $page3 = $kernel->handle(new Request('GET', '/admin/users/' . $otherAdmin->publicId, ['err' => 'Call 0700 000 000 now'], [], [], $cookies, $server));
        self::assertStringNotContainsString('Call 0700', $page3->body());
        preg_match('/name="_token" value="([^"]+)"/', $page3->body(), $t3);
        $refused = $kernel->handle(new Request(
            'POST', '/admin/users/' . $otherAdmin->publicId . '/suspend',
            [], ['_token' => $t3[1] ?? ''], [], $cookies, $server,
        ));
        self::assertSame(303, $refused->status());
        $shown = $kernel->handle(new Request('GET', '/admin/users/' . $otherAdmin->publicId, ['done' => 'error'], [], [], $cookies, $server));
        self::assertStringContainsString('cannot be suspended', $shown->body());
        $again = $kernel->handle(new Request('GET', '/admin/users/' . $otherAdmin->publicId, ['done' => 'error'], [], [], $cookies, $server));
        self::assertStringNotContainsString('cannot be suspended', $again->body());

        // Restore over HTTP.
        $page2 = $kernel->handle(new Request('GET', '/admin/users/' . $target->publicId, [], [], [], $cookies, $server));
        preg_match('/name="_token" value="([^"]+)"/', $page2->body(), $t2);
        $restore = $kernel->handle(new Request(
            'POST', '/admin/users/' . $target->publicId . '/unsuspend',
            [], ['_token' => $t2[1] ?? ''], [], $cookies, $server,
        ));
        self::assertSame(303, $restore->status());
        self::assertNull(self::scalar($this->db(), 'SELECT suspended_at FROM users WHERE id = ?', [$target->id]));

        // A suspended account's own session is dead on the next request.
        self::assertSame(0, (int) self::scalar($this->db(), 'SELECT COUNT(*) FROM sessions WHERE user_id = ?', [$target->id]));
    }

    private function admin(): User
    {
        $user = $this->caretaker();
        $this->users->setRoles($user->id, 'admin');
        $this->users->markPhoneVerified($user->id, $this->clock->now());
        $found = $this->users->find($user->id);
        self::assertNotNull($found);

        return $found;
    }

    private function service(): AdminService
    {
        return new AdminService(
            $this->users,
            $this->sessions,
            $this->notifications($this->db(), $this->clock),
            $this->audit($this->db(), $this->clock),
            $this->lookups($this->db()),
            $this->clock,
        );
    }

    /** A browser signed in as $user: file session + sessions-table row + cookie. */
    /** @return array{Kernel, string} */
    private function signIn(User $user): array
    {
        $kernel = new Kernel(dirname(__DIR__, 2));
        $kernel->boot();

        $store = $this->fxStore ??= new FileSessionStore(dirname(__DIR__, 2) . '/var/sessions');
        $session = new Session($store, $store->newId(), [], 604800, false);
        $session->set('user_id', $user->id);
        $session->save();
        $this->sessions->create(
            $session->id(), $user->id, 'test-ip', $kernel->container()->get('hasher')->keyed('ua|'),
            $this->clock->now()->modify('+7 days'), $this->clock->now(),
        );
        $this->fxSessionIds[] = $session->id();

        return [$kernel, $session->id()];
    }

    /** @return array<string, mixed> */
    private function lastAudit(string $action): array
    {
        $stmt = $this->db()->prepare('SELECT * FROM audit_logs WHERE action = ? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$action]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($row);

        return $row;
    }

    private function lastTemplate(string $phone): mixed
    {
        return self::scalar($this->db(), 'SELECT template_code FROM notifications WHERE phone_e164 = ? ORDER BY id DESC LIMIT 1', [$phone]);
    }
}
