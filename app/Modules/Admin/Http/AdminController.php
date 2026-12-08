<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Http\Session;
use App\Core\Security\Hasher;
use App\Modules\Accounts\User;
use App\Modules\Accounts\UserRepository;
use App\Modules\Admin\AdminRepository;
use App\Modules\Admin\AdminService;
use App\Modules\Admin\AuditRepository;
use App\Modules\Admin\WorkspaceRepository;
use App\Modules\Listings\ListingFilter;
use App\Modules\Listings\ListingRepository;
use App\Shared\Audit\AuditActor;
use App\Shared\Support\Clock;
use Twig\Environment;

/**
 * The back office (M17): a dashboard, user search and per-account actions
 * (suspend, roles), and the audit log browser. Reads carry perm:admin.access,
 * writes perm:user.manage — both today are admin-only.
 */
final class AdminController
{
    private const PER_PAGE = 25;

    public function __construct(
        private readonly Environment $view,
        private readonly AdminRepository $admin,
        private readonly AuditRepository $audit,
        private readonly AdminService $service,
        private readonly UserRepository $users,
        private readonly ListingRepository $listings,
        private readonly Hasher $hasher,
        private readonly Clock $clock,
        private readonly WorkspaceRepository $workspace,
    ) {
    }

    /**
     * Staff Overview: "what needs doing" cards for the sections this account holds;
     * the back-office counters and audit feed only for admin.access.
     *
     * @param array<string, string> $vars
     */
    public function index(Request $request, array $vars): Response
    {
        $user = $request->attribute('user');
        assert($user instanceof User);
        if (!$user->isStaff()) {
            throw HttpException::forbidden();
        }
        if (!$user->isOfficeStaff()) {
            return Response::redirect('/field'); // field agents work from their queue
        }

        $admin = $user->hasPermission('admin.access');
        $cutoff = $this->clock->now()->modify('-7 days');

        return Response::html($this->view->render('pages/admin/index.twig', [
            'nav_active' => 'admin',
            'badges' => $this->workspace->badges($user),
            'counts' => $admin ? $this->admin->counts($cutoff) + ['live' => $this->listings->liveCount(new ListingFilter(), $cutoff)] : null,
            'recent' => $admin ? $this->audit->browse([], 1, 10)['rows'] : [],
        ]));
    }

    /** @param array<string, string> $vars */
    public function users(Request $request, array $vars): Response
    {
        $q = $request->input('q', '') ?? '';
        $role = $request->input('role', '') ?? '';
        $status = $request->input('status', '') ?? '';
        $page = max(1, min(1000, (int) ($request->input('page', '1') ?? '1')));

        $result = $this->admin->searchUsers($q, $role, $status, $page, self::PER_PAGE);

        return Response::html($this->view->render('pages/admin/users.twig', [
            'nav_active' => 'admin',
            'rows' => $result['rows'],
            'total' => $result['total'],
            'page' => $page,
            'per_page' => self::PER_PAGE,
            'has_more' => $page * self::PER_PAGE < $result['total'],
            'filters' => array_filter(['q' => $q, 'role' => $role, 'status' => $status], fn (string $v) => $v !== ''),
        ]));
    }

    /** @param array<string, string> $vars */
    public function user(Request $request, array $vars): Response
    {
        $target = $this->users->findByPublicId($vars['id']);
        if ($target === null) {
            throw HttpException::notFound();
        }

        return Response::html($this->view->render('pages/admin/user.twig', [
            'nav_active' => 'admin',
            'target' => $target,
            'summary' => $this->admin->userSummary($target->id),
            'listings' => $this->admin->userListings($target->id),
            'trail' => $this->audit->forUser($target->id, $target->publicId),
            'done' => $request->input('done', '') ?? '',
            'err' => $this->takeError($request, $target->publicId),
            'office_roles' => User::OFFICE_ROLES,
        ]));
    }

    /** @param array<string, string> $vars */
    public function suspend(Request $request, array $vars): Response
    {
        return $this->act($request, $vars, fn (User $admin, User $target, ?string $note, AuditActor $actor): string
            => $this->service->suspend($admin, $target, $note, $actor));
    }

    /** @param array<string, string> $vars */
    public function unsuspend(Request $request, array $vars): Response
    {
        return $this->act($request, $vars, fn (User $admin, User $target, ?string $note, AuditActor $actor): string
            => $this->service->unsuspend($admin, $target, $note, $actor));
    }

    /** @param array<string, string> $vars */
    public function setRoles(Request $request, array $vars): Response
    {
        $admin = $request->attribute('user');
        assert($admin instanceof User);
        $target = $this->target($vars);
        $actor = AuditActor::fromRequest($request, $this->hasher, $admin->id);

        $raw = $request->body['roles'] ?? [];
        $roles = is_array($raw) ? array_values(array_filter($raw, 'is_string')) : [];

        try {
            $outcome = $this->service->setRoles($admin, $target, $roles, $actor);
        } catch (HttpException $e) {
            return $this->fail($request, $vars['id'], $e->getMessage());
        }

        return $this->back($vars['id'], 'done', $outcome === 'saved' ? 'roles' : 'roles-same');
    }

    /** @param array<string, string> $vars */
    public function audit(Request $request, array $vars): Response
    {
        $filters = [
            'action' => $request->input('action', '') ?? '',
            'entity_type' => $request->input('entity_type', '') ?? '',
            'entity_id' => $request->input('entity_id', '') ?? '',
            'actor' => $request->input('actor', '') ?? '',
            'user' => $request->input('user', '') ?? '',
        ];
        $page = max(1, min(1000, (int) ($request->input('page', '1') ?? '1')));
        $result = $this->audit->browse($filters, $page, self::PER_PAGE);

        return Response::html($this->view->render('pages/admin/audit.twig', [
            'nav_active' => 'admin',
            'rows' => $result['rows'],
            'total' => $result['total'],
            'page' => $page,
            'per_page' => self::PER_PAGE,
            'has_more' => $page * self::PER_PAGE < $result['total'],
            'entity_types' => $this->audit->entityTypes(),
            'filters' => array_filter($filters, fn (string $v) => $v !== ''),
        ]));
    }

    /**
     * Shared suspend/unsuspend flow: resolve actor + target, run the service,
     * and land back on the user page with a toast.
     *
     * @param array<string, string> $vars
     * @param callable(User, User, ?string, AuditActor): string $action
     */
    private function act(Request $request, array $vars, callable $action): Response
    {
        $admin = $request->attribute('user');
        assert($admin instanceof User);
        $target = $this->target($vars);
        $actor = AuditActor::fromRequest($request, $this->hasher, $admin->id);

        try {
            $outcome = $action($admin, $target, $request->input('note'), $actor);
        } catch (HttpException $e) {
            return $this->fail($request, $vars['id'], $e->getMessage());
        }

        return $this->back($vars['id'], 'done', $outcome);
    }

    /** @param array<string, string> $vars */
    private function target(array $vars): User
    {
        $target = $this->users->findByPublicId($vars['id']);
        if ($target === null) {
            throw HttpException::notFound();
        }

        return $target;
    }

    /**
     * Back to the user page with an error. The message rides in the session,
     * not the URL: a crafted link must not print its own text on an admin page.
     */
    private function fail(Request $request, string $publicId, string $message): Response
    {
        $session = $request->attribute('session');
        if ($session instanceof Session) {
            $session->set('admin_error', ['user' => $publicId, 'message' => $message]);
        }

        return $this->back($publicId, 'done', 'error');
    }

    /** The error left by the last action on this user, shown once. */
    private function takeError(Request $request, string $publicId): string
    {
        $session = $request->attribute('session');
        if (!$session instanceof Session) {
            return '';
        }
        $error = $session->get('admin_error');
        $session->remove('admin_error');

        return is_array($error) && ($error['user'] ?? null) === $publicId && is_string($error['message'] ?? null)
            ? $error['message']
            : '';
    }

    private function back(string $publicId, string $key, string $value): Response
    {
        return Response::redirect('/admin/users/' . $publicId . '?' . $key . '=' . rawurlencode($value));
    }
}
