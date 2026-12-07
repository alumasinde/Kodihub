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
     * Removes password sign-in (lost laptop, staff leaving, suspected leak) and
     * signs the account out everywhere. They can still sign in with an SMS code
     * and set a new password, so this is a reset, not a lockout.
     *
     * @return 'password-removed'|'already'
     */
    public function removePassword(User $admin, User $target, ?string $note, AuditActor $actor): string
    {
        if ($target->id === $admin->id) {
            throw HttpException::badRequest('Change your own password under Account security.');
        }
        if (!$target->hasPassword) {
            return 'already';
        }
        $note = self::cleanNote($note);
        $now = $this->clock->now();

        $this->users->transaction(function () use ($admin, $target, $note, $actor, $now): void {
            $this->users->setPasswordHash($target->id, null, $admin->id, $now);
            $kicked = $this->sessions->deleteForUser($target->id);
            $this->audit->record('user.password_removed', 'user', (string) $target->id, [
                'note' => $note,
                'sessions_killed' => $kicked,
            ], $actor);
        });

        $this->notifications->send(Recipient::user($target->id, $target->phone), 'password_removed', []);

        return 'password-removed';
    }

    /**
     * Replace the account's roles with exactly this set. An admin cannot edit
     * their own roles (lockout), and the last admin cannot lose the role.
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
        if ($roles === []) {
            throw HttpException::badRequest('Pick at least one role.');
        }
        foreach ($roles as $role) {
            if ($this->lookups->find(LookupTable::ROLES, $role) === null) {
                throw HttpException::badRequest("Unknown role '{$role}'.");
            }
        }
        sort($roles);
        $before = $target->roles;
        sort($before);
        if ($roles === $before) {
            return 'unchanged';
        }
        if (in_array('admin', $before, true) && !in_array('admin', $roles, true) && $this->users->adminCount() <= 1) {
            throw HttpException::badRequest('That would remove the last admin.');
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
