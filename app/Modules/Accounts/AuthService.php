<?php

declare(strict_types=1);

namespace App\Modules\Accounts;

use App\Core\Http\Request;
use App\Core\Http\Session;
use App\Core\Security\Hasher;
use App\Core\Security\SecretBox;
use App\Shared\Audit\AuditActor;
use App\Shared\Audit\AuditLogger;
use App\Shared\Notifications\NotificationService;
use App\Shared\Notifications\Recipient;
use App\Shared\Support\Clock;
use App\Shared\Support\Phone;
use App\Shared\Support\PublicId;
use App\Shared\Support\Time;
use DateTimeImmutable;

/**
 * Passwordless login: a 6-digit code by SMS, then (for staff) a TOTP from an
 * authenticator app. Sessions are rows in `sessions`; the cookie only carries
 * the session id.
 *
 * Design §7: codes live 5 minutes, are stored as a keyed hash, allow 5 tries
 * then lock the phone for 30 minutes. Session ids regenerate at login.
 */
final class AuthService
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly LoginCodeRepository $codes,
        private readonly AuthSessionRepository $sessions,
        private readonly NotificationService $notifications,
        private readonly Hasher $hasher,
        private readonly SecretBox $box,
        private readonly PublicId $publicIds,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
        private readonly int $codeTtl,
        private readonly int $maxAttempts,
        private readonly int $lockoutSeconds,
        private readonly int $idleStaff,
        private readonly int $idleCaretaker,
    ) {
    }

    /** Issues a new login code and queues the SMS. Throws AuthError::locked when locked. */
    public function requestCode(Phone $phone, Request $request): void
    {
        $now = $this->clock->now();
        if ($this->codes->lockedUntil($phone->e164(), $this->maxAttempts, $this->lockoutSeconds, $now) !== null) {
            throw AuthError::locked();
        }

        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);

        $this->codes->create(
            $phone->e164(),
            $this->hasher->keyed('login|' . $phone->e164() . '|' . $code),
            $this->hasher->keyed('ip|' . $request->clientIp()),
            $now->modify("+{$this->codeTtl} seconds"),
            $now,
        );

        $known = $this->users->findByPhone($phone);
        $this->notifications->send(
            $known === null ? Recipient::phone($phone) : Recipient::user($known->id, $phone),
            'login_code',
            ['code' => $code],
        );
    }

    /**
     * Checks a code. Success clears all codes for the phone; failure counts an
     * attempt (5th failure locks the phone for 30 minutes).
     *
     * A phone without an account is a first-time signup: first and last name are
     * required and the account starts as a probation caretaker.
     */
    public function verify(Phone $phone, string $code, Request $request, string $firstName = '', string $lastName = ''): User
    {
        $now = $this->clock->now();
        if ($this->codes->lockedUntil($phone->e164(), $this->maxAttempts, $this->lockoutSeconds, $now) !== null) {
            throw AuthError::locked();
        }

        $latest = $this->codes->latestFor($phone->e164());
        if ($latest === null) {
            throw AuthError::badCode();
        }

        if (Time::fromDb((string) $latest['expires_at']) <= $now) {
            throw AuthError::expired();
        }

        if (!$this->hasher->verify('login|' . $phone->e164() . '|' . $code, (string) $latest['code_hash'])) {
            $this->codes->recordAttempt((int) $latest['id']);
            throw AuthError::badCode();
        }

        $user = $this->users->findByPhone($phone);
        if ($user === null) {
            $first = trim($firstName);
            $last = trim($lastName);
            if ($first === '' || $last === '' || mb_strlen($first) > 60 || mb_strlen($last) > 60) {
                throw AuthError::namesRequired();
            }

            $user = $this->users->transaction(fn (): User => $this->signup($phone, $first, $last, $now));
        }

        $this->codes->deleteFor($phone->e164());
        if ($user->isSuspended()) {
            throw AuthError::locked();
        }

        $this->users->markPhoneVerified($user->id, $now);

        return $user;
    }

    /**
     * Completes a sign-in: new session id, sessions-table row, session data.
     * For staff this runs only after `verifyTotp`/`enrollTotp` succeeds.
     */
    public function login(User $user, Session $session, Request $request): void
    {
        $session->regenerate();
        $session->set('user_id', $user->id);

        $now = $this->clock->now();
        $this->sessions->create(
            $session->id(),
            $user->id,
            $this->hasher->keyed('ip|' . $request->clientIp()),
            $this->hasher->keyed('ua|' . (string) $request->header('User-Agent')),
            $now->modify('+' . $this->idleSeconds($user) . ' seconds'),
            $now,
        );

        $this->audit->record('user.logged_in', 'user', $user->publicId, [], AuditActor::fromRequest($request, $this->hasher, $user->id));
    }

    /** Staff second factor: checks the authenticator code against the sealed secret. */
    public function verifyTotp(User $user, string $code, Request $request): void
    {
        $sealed = $this->users->totpSecret($user->id);
        if ($sealed === null || !Totp::verify($this->box->open($sealed), $code, $this->clock->now()->getTimestamp())) {
            throw AuthError::badTotp();
        }
    }

    /** First-time staff enrollment: a fresh secret the user scans, then confirms once. */
    public function enrollTotp(User $user, string $secret, string $confirmation, Request $request): void
    {
        if (!Totp::verify($secret, $confirmation, $this->clock->now()->getTimestamp())) {
            throw AuthError::badTotp();
        }

        $this->users->setTotpSecret($user->id, $this->box->seal($secret), $this->clock->now());
        $this->audit->record('user.totp_enrolled', 'user', $user->publicId, [], AuditActor::fromRequest($request, $this->hasher, $user->id));
    }

    public function logout(Session $session, Request $request): void
    {
        $this->sessions->delete($session->id());
        $this->auditLogout($session, $request);
        $session->invalidate();
    }

    /** "Sign out other devices": keeps this session, drops the rest. */
    public function logoutOthers(int $userId, Session $session): int
    {
        return $this->sessions->deleteAllExcept($userId, $session->id());
    }

    /** First successful verify for an unknown number: probation caretaker account. */
    private function signup(Phone $phone, string $first, string $last, DateTimeImmutable $now): User
    {
        $user = $this->users->create($this->publicIds->generate(), $first, $last, $phone, null, $now);
        $this->users->addRole($user->id, 'caretaker');
        $this->audit->record('user.created', 'user', $user->publicId, [
            'phone_e164' => $phone->e164(), 'role' => 'caretaker',
        ], AuditActor::system('signup'));

        // Re-load: the first hydrate ran before the role row existed.
        $fresh = $this->users->find($user->id);

        return $fresh ?? $user;
    }

    /** Seconds a session may be idle before it expires: 30 min staff, 7 days otherwise. */
    public function idleSeconds(User $user): int
    {
        return $user->isStaff() ? $this->idleStaff : $this->idleCaretaker;
    }

    private function auditLogout(Session $session, Request $request): void
    {
        $userId = $session->get('user_id');
        if (is_scalar($userId)) {
            $this->audit->record('user.logged_out', 'user', (string) $userId, [], AuditActor::fromRequest($request, $this->hasher, (int) $userId));
        }
    }
}
