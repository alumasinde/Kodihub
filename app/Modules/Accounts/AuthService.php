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
 * Two ways in (design §7):
 *  - Caretakers and field agents: a 6-digit code by SMS (field agents then add an
 *    authenticator code). Codes live 5 minutes, are stored as a keyed hash; 5 wrong
 *    tries across all codes for a phone lock it for 30 minutes.
 *  - Office staff (admin, moderator, editor): email + password, then an
 *    authenticator code. Never by phone. Their accounts exist only through the
 *    `staff:create` console command, which issues a one-time setup link.
 * Sessions are rows in `sessions`; the cookie only carries the session id.
 */
final class AuthService
{
    /** Wrong passwords in a row before password sign-in locks; SMS sign-in stays open. */
    public const PASSWORD_MAX_ATTEMPTS = 5;
    public const PASSWORD_LOCKOUT = 1800;

    /** SMS codes per phone: one a minute, five an hour (a database-side cap behind the rate limiter). */
    public const SENDS_PER_MINUTE = 1;
    public const SENDS_PER_HOUR = 5;

    /** A staff setup link works for 48 hours, once. */
    public const SETUP_LINK_TTL = 172800;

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
        private readonly int $maxAgeStaff = 43200,
        private readonly int $maxAgeCaretaker = 2592000,
    ) {
    }

    /**
     * Issues a new login code and queues the SMS. Throws AuthError::locked when
     * locked, AuthError::tooManySends past the per-phone cap.
     *
     * An office staff number gets no SMS: they sign in with email and password.
     * The reply looks the same as for anyone else, so the form does not reveal
     * which numbers belong to staff, and the code stored for it can never be used.
     */
    public function requestCode(Phone $phone, Request $request): void
    {
        $now = $this->clock->now();
        if ($this->codes->lockedUntil($phone->e164(), $this->maxAttempts, $this->lockoutSeconds, $now) !== null) {
            throw AuthError::locked();
        }
        if ($this->codes->sentSince($phone->e164(), $now->modify('-60 seconds')) >= self::SENDS_PER_MINUTE
            || $this->codes->sentSince($phone->e164(), $now->modify('-1 hour')) >= self::SENDS_PER_HOUR) {
            throw AuthError::tooManySends();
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
        if ($known !== null && $known->isOfficeStaff()) {
            return;
        }
        $this->notifications->send(
            $known === null ? Recipient::phone($phone) : Recipient::user($known->id, $phone),
            'login_code',
            ['code' => $code],
        );
    }

    /**
     * Checks a code. The live code row is locked while it is checked, so parallel
     * guesses count one by one and a right code works exactly once. Success
     * clears every code for the phone; a wrong one counts an attempt (5 across
     * all codes in 30 minutes lock the phone).
     *
     * A phone without an account is a first-time signup: first and last name are
     * required (checked before the code, so a missing name never burns it) and
     * the account starts as a probation caretaker. Office staff numbers never
     * sign in here.
     */
    public function verify(Phone $phone, string $code, Request $request, string $firstName = '', string $lastName = ''): User
    {
        $now = $this->clock->now();
        $user = $this->users->findByPhone($phone);
        $first = trim($firstName);
        $last = trim($lastName);
        if ($user === null && ($first === '' || $last === '' || mb_strlen($first) > 60 || mb_strlen($last) > 60)) {
            throw AuthError::namesRequired();
        }
        if ($user !== null && $user->isOfficeStaff()) {
            throw AuthError::badCode(); // no code was ever sent to it
        }

        $result = $this->codes->transaction(function () use ($phone, $code, $now): string {
            $latest = $this->codes->latestForUpdate($phone->e164());
            // Read after the row lock, so it sees every attempt committed before ours.
            if ($this->codes->lockedUntil($phone->e164(), $this->maxAttempts, $this->lockoutSeconds, $now) !== null) {
                return 'locked';
            }
            if ($latest === null) {
                return 'bad';
            }
            if (Time::fromDb($latest['expires_at']) <= $now) {
                return 'expired';
            }
            if (!$this->hasher->verify('login|' . $phone->e164() . '|' . $code, $latest['code_hash'])) {
                $this->codes->recordAttempt($latest['id']);

                return 'bad';
            }
            $this->codes->deleteFor($phone->e164());

            return 'ok';
        });

        match ($result) {
            'locked' => throw AuthError::locked(),
            'expired' => throw AuthError::expired(),
            'bad' => throw AuthError::badCode(),
            default => null,
        };

        if ($user === null) {
            // The code was consumed above, so only one of two parallel sign-ups gets here.
            $user = $this->users->findByPhone($phone)
                ?? $this->users->transaction(fn (): User => $this->signup($phone, $first, $last, $now));
        }
        if ($user->isSuspended()) {
            throw AuthError::suspended();
        }

        $this->users->markPhoneVerified($user->id, $now);

        return $user;
    }

    /**
     * Staff email + password, the alternative first factor to the SMS code. TOTP
     * still follows. Every failure gives the same message (unknown email, wrong
     * password, locked, suspended, not staff) and costs the same hash check, so
     * nothing reveals which emails have accounts.
     */
    public function checkPassword(mixed $email, string $password, Request $request): User
    {
        $email = Password::normalizeEmail($email);
        $user = $email === null ? null : $this->users->findByEmail($email);
        if ($user === null || $password === '' || strlen($password) > 4 * Password::MAX) {
            Password::verify($password, null);
            throw AuthError::badPassword();
        }

        $now = $this->clock->now();
        $locked = false;
        $ok = $this->users->transaction(function () use ($user, $password, $now, &$locked): bool {
            $state = $this->users->passwordState($user->id, true);
            if ($state['locked_until'] !== null && Time::fromDb($state['locked_until']) > $now) {
                Password::verify($password, null);

                return false;
            }
            if (!Password::verify($password, $state['hash'])) {
                $this->users->recordPasswordFailure($user->id, self::PASSWORD_MAX_ATTEMPTS, $now->modify('+' . self::PASSWORD_LOCKOUT . ' seconds'));
                $locked = $state['hash'] !== null && $state['failed'] + 1 >= self::PASSWORD_MAX_ATTEMPTS;

                return false;
            }
            $this->users->clearPasswordFailures($user->id);
            if ($state['hash'] !== null && Password::needsRehash($state['hash'])) {
                $this->users->setPasswordHash($user->id, Password::hash($password), $user->id, $now);
            }

            return true;
        });

        if ($locked) {
            $this->audit->record('user.password_locked', 'user', $user->publicId, [], AuditActor::fromRequest($request, $this->hasher, null));
            $this->notifications->send(Recipient::user($user->id, $user->phone), 'password_locked', []);
        }
        if (!$ok || !$user->isOfficeStaff() || $user->isSuspended()) {
            throw AuthError::badPassword();
        }

        return $user;
    }

    /**
     * A one-time link for an office staff account to pick its own password
     * (`staff:create`, `staff:reset`). Replaces any older link. Only a keyed hash
     * of the token is stored; the token itself is returned once, to the console.
     */
    public function issueSetupLink(User $user, AuditActor $actor): string
    {
        if (!$user->isOfficeStaff()) {
            throw AuthError::invalid('Only office staff accounts sign in with a password.');
        }
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $now = $this->clock->now();
        $this->users->setPasswordSetup($user->id, $this->setupHash($token), $now->modify('+' . self::SETUP_LINK_TTL . ' seconds'));
        $this->audit->record('user.setup_link_issued', 'user', $user->publicId, [], $actor);

        return $token;
    }

    /** The account behind a live setup link, for showing the page; null when unknown, used or expired. */
    public function setupLinkUser(string $token): ?User
    {
        if (!self::isSetupToken($token)) {
            return null;
        }
        $row = $this->users->passwordSetupFor($this->setupHash($token));
        if ($row === null || Time::fromDb($row['expires_at']) <= $this->clock->now()) {
            return null;
        }
        $user = $this->users->find($row['user_id']);

        return $user !== null && $user->isOfficeStaff() && !$user->isSuspended() ? $user : null;
    }

    /**
     * Sets the password from a setup link. The link is locked, checked and
     * cleared in one transaction, so it works once. Every session of the account
     * ends. The caller continues to the authenticator step; this alone signs nobody in.
     */
    public function completeSetup(string $token, string $password, string $confirm, Request $request): User
    {
        if (!self::isSetupToken($token)) {
            throw AuthError::badSetupLink();
        }
        $now = $this->clock->now();

        return $this->users->transaction(function () use ($token, $password, $confirm, $request, $now): User {
            $row = $this->users->passwordSetupFor($this->setupHash($token), true);
            $user = $row === null ? null : $this->users->find($row['user_id']);
            if ($row === null || $user === null || Time::fromDb($row['expires_at']) <= $now || !$user->isOfficeStaff() || $user->isSuspended()) {
                throw AuthError::badSetupLink();
            }
            $problem = Password::problem($password, (string) $user->email, $user->phone->e164(), $user->firstName, $user->lastName);
            if ($problem !== null) {
                throw AuthError::invalid($problem);
            }
            if (!hash_equals($password, $confirm)) {
                throw AuthError::invalid('The two passwords do not match.');
            }

            $this->users->setPasswordHash($user->id, Password::hash($password), $user->id, $now);
            $this->users->clearPasswordSetup($user->id);
            $kicked = $this->sessions->deleteForUser($user->id);
            $this->audit->record('user.password_set', 'user', $user->publicId, [
                'via' => 'setup_link', 'sessions_killed' => $kicked,
            ], AuditActor::fromRequest($request, $this->hasher, $user->id));

            return $this->users->find($user->id) ?? $user;
        });
    }

    /**
     * Staff set or change their sign-in email and password. Needs a fresh
     * authenticator code (the session alone is not enough), signs out every other
     * device, audits, and tells the phone by SMS.
     *
     * @return 'saved'|'unchanged'
     */
    public function updateCredentials(User $user, mixed $email, string $password, string $confirm, string $totp, Session $session, Request $request): string
    {
        if (!$user->isOfficeStaff()) {
            throw AuthError::invalid('Only office staff accounts sign in with a password.');
        }
        $email = Password::normalizeEmail($email);
        if ($email === null) {
            throw AuthError::invalid('Enter a valid email address.');
        }
        $changingPassword = $password !== '' || $confirm !== '';
        if (!$changingPassword && !$user->hasPassword) {
            throw AuthError::invalid('Choose a password.');
        }
        if ($changingPassword) {
            $problem = Password::problem($password, $email, $user->phone->e164(), $user->firstName, $user->lastName);
            if ($problem !== null) {
                throw AuthError::invalid($problem);
            }
            if (!hash_equals($password, $confirm)) {
                throw AuthError::invalid('The two passwords do not match.');
            }
        }
        $emailChanged = $email !== $user->email;
        if (!$emailChanged && !$changingPassword) {
            return 'unchanged';
        }
        if ($emailChanged && $this->users->emailTaken($email, $user->id)) {
            throw AuthError::invalid('That email is used by another account.');
        }
        // Re-authenticate last, after the cheap checks, so a typo does not burn a code.
        $this->verifyTotp($user, $totp, $request);

        $now = $this->clock->now();
        $hash = $changingPassword ? Password::hash($password) : null;
        $actor = AuditActor::fromRequest($request, $this->hasher, $user->id);
        $kicked = $this->users->transaction(function () use ($user, $email, $emailChanged, $hash, $session, $now, $actor): int {
            if ($emailChanged) {
                $this->users->setEmail($user->id, $email, $user->id, $now);
            }
            if ($hash !== null) {
                $this->users->setPasswordHash($user->id, $hash, $user->id, $now);
            }
            $kicked = $this->sessions->deleteAllExcept($user->id, $session->id());
            $this->audit->record('user.credentials_changed', 'user', $user->publicId, [
                'email_changed' => $emailChanged,
                'password_changed' => $hash !== null,
                'first_password' => $hash !== null && !$user->hasPassword,
                'sessions_killed' => $kicked,
            ], $actor);

            return $kicked;
        });

        $this->notifications->send(Recipient::user($user->id, $user->phone), 'password_changed', [
            'when' => $kicked > 0 ? ' and other devices were signed out' : '',
        ]);

        return 'saved';
    }

    /**
     * Completes a sign-in: new session id, sessions-table row, session data.
     * For staff this runs only after `verifyTotp`/`enrollTotp` succeeds.
     */
    public function login(User $user, Session $session, Request $request, string $method = 'sms'): void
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

        $this->audit->record('user.logged_in', 'user', $user->publicId, ['method' => $method], AuditActor::fromRequest($request, $this->hasher, $user->id));
    }

    /**
     * Staff second factor: checks the authenticator code against the sealed
     * secret. Each code works once: its time step must be newer than the last
     * one accepted for this account (a replayed or shoulder-surfed code fails).
     */
    public function verifyTotp(User $user, string $code, Request $request): void
    {
        $sealed = $this->users->totpSecret($user->id);
        $step = $sealed === null ? null : Totp::matchStep($this->box->open($sealed), $code, $this->clock->now()->getTimestamp());
        if ($step === null || !$this->users->claimTotpStep($user->id, $step)) {
            throw AuthError::badTotp();
        }
    }

    /** First-time staff enrollment: a fresh secret the user scans, then confirms once. */
    public function enrollTotp(User $user, string $secret, string $confirmation, Request $request): void
    {
        $step = Totp::matchStep($secret, $confirmation, $this->clock->now()->getTimestamp());
        if ($step === null) {
            throw AuthError::badTotp();
        }

        $this->users->setTotpSecret($user->id, $this->box->seal($secret), $this->clock->now());
        $this->users->claimTotpStep($user->id, $step);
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

    /**
     * Whether a stored session may still be used. Beyond the idle timeout:
     *  - an absolute age (12 h staff, 30 days others), so a stolen cookie that is
     *    kept warm still dies;
     *  - staff sessions are bound to the browser that signed in (user-agent hash):
     *    a staff cookie replayed from another browser is dropped.
     *
     * @param array{last_seen_at: string, expires_at: string, created_at: string, user_agent_hash: string} $row
     */
    public function sessionIsValid(User $user, array $row, Request $request): bool
    {
        $now = $this->clock->now();
        $idle = $this->idleSeconds($user);
        $maxAge = $user->isStaff() ? $this->maxAgeStaff : $this->maxAgeCaretaker;

        if (Time::fromDb($row['last_seen_at']) < $now->modify("-{$idle} seconds")
            || Time::fromDb($row['expires_at']) <= $now
            || Time::fromDb($row['created_at']) < $now->modify("-{$maxAge} seconds")) {
            return false;
        }

        return !$user->isStaff()
            || hash_equals($row['user_agent_hash'], $this->hasher->keyed('ua|' . (string) $request->header('User-Agent')));
    }

    /** Seconds a session may be idle before it expires: 30 min staff, 7 days otherwise. */
    public function idleSeconds(User $user): int
    {
        return $user->isStaff() ? $this->idleStaff : $this->idleCaretaker;
    }

    private function setupHash(string $token): string
    {
        return $this->hasher->keyed('setup|' . $token);
    }

    /** 32 random bytes, base64url: anything else is not worth a database lookup. */
    private static function isSetupToken(string $token): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{43}$/', $token) === 1;
    }

    private function auditLogout(Session $session, Request $request): void
    {
        $userId = $session->get('user_id');
        if (is_scalar($userId)) {
            $this->audit->record('user.logged_out', 'user', (string) $userId, [], AuditActor::fromRequest($request, $this->hasher, (int) $userId));
        }
    }
}
