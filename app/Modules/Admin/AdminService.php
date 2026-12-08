<?php

declare(strict_types=1);

namespace App\Modules\Admin;

use App\Core\Http\HttpException;
use App\Modules\Accounts\AuthSessionRepository;
use App\Modules\Accounts\User;
use App\Modules\Accounts\UserRepository;
use App\Shared\Audit\AuditActor;
use App\Shared\Audit\AuditLogger;
use App\Shared\Lookups\LookupService;
use App\Shared\Lookups\LookupTable;
use App\Shared\Notifications\NotificationService;
use App\Shared\Notifications\Recipient;
use App\Shared\Support\Clock;

/**
 * Back-office account actions (M17): suspend / unsuspend / role edits. Every
 * change is audited inside the write's transaction; SMS goes out after commit
 * so a rolled-back action never sent a message.
 */
final class AdminService
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly AuthSessionRepository $sessions,
        private readonly NotificationService $notifications,
        private readonly AuditLogger $audit,
        private readonly LookupService $lookups,
        private readonly Clock $clock,
    ) {
    }

    /**
     * Suspend the account: the flag stops sign-in and live listings (the map
     * already drops suspended caretakers' units), and every session is killed
     * at once so an open browser is out immediately.
     *
     * @return 'suspended'|'already'
     */
    public function suspend(User $admin, User $target, ?string $note, AuditActor $actor): string
    {
        if ($target->id === $admin->id) {
            throw HttpException::badRequest('You cannot suspend your own account.');
        }
        if ($target->hasRole('admin')) {
            throw HttpException::forbidden('Admin accounts cannot be suspended here.');
        }
        if ($target->isSuspended()) {
            return 'already';
        }
        $note = self::cleanNote($note);
        $now = $this->clock->now();

        $this->users->transaction(function () use ($admin, $target, $note, $actor, $now): void {
            $this->users->suspend($target->id, $admin->id, $now);
            $kicked = $this->sessions->deleteForUser($target->id);
            $this->audit->record('user.suspended', 'user', (string) $target->id, [
                'note' => $note,
                'trust_score' => $target->trustScore,
                'sessions_killed' => $kicked,
            ], $actor);
        });

        $this->notifications->send(
            Recipient::user($target->id, $target->phone),
            'account_suspended',
            ['reason' => $note !== null ? ': ' . mb_substr($note, 0, 80) : ''],
        );

        return 'suspended';
    }

    /** @return 'restored'|'already' */
    public function unsuspend(User $admin, User $target, ?string $note, AuditActor $actor): string
    {
        if (!$target->isSuspended()) {
            return 'already';
        }
        $note = self::cleanNote($note);
        $now = $this->clock->now();

        $this->users->transaction(function () use ($admin, $target, $note, $actor, $now): void {
            $this->users->unsuspend($target->id, $admin->id, $now);
            $this->audit->record('user.unsuspended', 'user', (string) $target->id, [
                'note' => $note,
            ], $actor);
        });

        $this->notifications->send(
            Recipient::user($target->id, $target->phone),
            'account_restored',
            [],
        );

        return 'restored';
    }

    /**
     * Replace the account's caretaker-side roles (caretaker, owner, agent,
     * field agent) with exactly this set. Office roles (admin, moderator, editor)
     * are never granted or removed here: they come only from the server console,
     * so a stolen admin session cannot mint more admins. An admin cannot edit
     * their own roles.
     *
     * @param list<string> $roles
     * @return 'saved'|'unchanged'
     */
    public function setRoles(User $admin, User $target, array $roles, AuditActor $actor): string
    {
        if ($target->id === $admin->id) {
            throw HttpException::badRequest('Another admin must change your roles.');
        }
        $roles = array_values(array_unique(array_map('strval', $roles)));
        foreach ($roles as $role) {
            if ($this->lookups->find(LookupTable::ROLES, $role) === null) {
                throw HttpException::badRequest("Unknown role '{$role}'.");
            }
        }
        $office = array_values(array_intersect($target->roles, User::OFFICE_ROLES));
        if (array_diff(array_intersect($roles, User::OFFICE_ROLES), $office) !== []) {
            throw HttpException::badRequest('Admin, moderator and editor accounts are created on the server (staff:create), not here.');
        }
        // Office roles the account already has stay exactly as they are.
        $roles = array_values(array_unique(array_merge(array_diff($roles, User::OFFICE_ROLES), $office)));
        if ($roles === []) {
            throw HttpException::badRequest('Pick at least one role.');
        }
        sort($roles);
        $before = $target->roles;
        sort($before);
        if ($roles === $before) {
            return 'unchanged';
        }

        $this->users->transaction(function () use ($target, $roles, $before, $actor): void {
            $this->users->syncRoles($target->id, $roles);
            $this->audit->record('user.roles_changed', 'user', (string) $target->id, [
                'roles' => ['from' => implode(',', $before), 'to' => implode(',', $roles)],
            ], $actor);
        });

        return 'saved';
    }

    private static function cleanNote(?string $note): ?string
    {
        if ($note === null) {
            return null;
        }
        $note = (string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $note);
        $note = trim((string) preg_replace('/\s+/u', ' ', $note));

        return $note === '' ? null : mb_substr($note, 0, 500);
    }
}
