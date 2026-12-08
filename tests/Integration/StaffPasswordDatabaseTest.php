<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Core\Http\FileSessionStore;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Http\Session;
use App\Core\Kernel;
use App\Core\Security\Hasher;
use App\Core\Security\SecretBox;
use App\Modules\Accounts\AuthError;
use App\Modules\Accounts\AuthService;
use App\Modules\Accounts\AuthSessionRepository;
use App\Modules\Accounts\LoginCodeRepository;
use App\Modules\Accounts\Password;
use App\Modules\Accounts\Totp;
use App\Modules\Accounts\User;
use App\Modules\Admin\AdminService;
use App\Shared\Audit\AuditActor;
use App\Shared\Support\PublicId;

/**
 * Office staff email + password sign-in (design §7): always followed by TOTP, one
 * message for every failure, locks after 5 wrong tries, changing it needs a fresh
 * authenticator code and signs out other devices. Passwords are first set through
 * a one-time setup link from `staff:create`; field agents and caretakers never
 * use passwords.
 */
final class StaffPasswordDatabaseTest extends DatabaseTestCase
{
    use SharedServices;
    use ListingFixtures;
    use ContentFixtures;

    private const PASSWORD = 'correct horse battery staple';

    private AuthService $auth;
    private AuthSessionRepository $authSessions;

    protected function setUp(): void
    {
        $this->bootFixtures();
        $this->authSessions = new AuthSessionRepository($this->db());
        $this->auth = new AuthService(
            $this->users,
            new LoginCodeRepository($this->db()),
            $this->authSessions,
            $this->notifications($this->db(), $this->clock),
            new Hasher('0000000000000000000000000000000000000000000000000000000000000001'),
            $this->box(),
            new PublicId($this->clock),
            $this->audit($this->db(), $this->clock),
            $this->clock,
            300,
            5,
            1800,
            1800,
            604800,
        );
    }

    protected function tearDown(): void
    {
        $this->cleanContent();
    }

    public function testPasswordRules(): void
    {
        $p = static fn (string $pw): ?string => Password::problem($pw, 'njeri.kamau@example.com', '+254712345678', 'Njeri', 'Kamau');

        self::assertNull($p(self::PASSWORD));
        self::assertNotNull($p('short'), 'under 12 characters');
        self::assertNotNull($p('Password1234'), 'common, any case');
        self::assertNotNull($p('kodihub2026!!'), 'common word plus digits');
        self::assertNotNull($p('aaaaaaaaaaaaaaaa'), 'too few distinct characters');
        self::assertNotNull($p('my-njeri.kamau-pass'), 'built from the email');
        self::assertNotNull($p('call0712345678x'), 'built from the phone');
        self::assertNotNull($p(str_repeat('ab3d!', 30)), 'over 128 characters');
        self::assertSame('a@b.co', Password::normalizeEmail('  A@B.CO '));
        self::assertNull(Password::normalizeEmail('not-an-email'));
    }

    public function testSignInChecksPasswordAndSaysTheSameForEveryFailure(): void
    {
        [$staff] = $this->staffWithPassword('moderator');

        self::assertSame($staff->id, $this->auth->checkPassword(' ' . strtoupper((string) $staff->email), self::PASSWORD, $this->request())->id);

        $messages = [];
        foreach ([
            [$staff->email, 'wrong password here'],
            ['nobody-' . bin2hex(random_bytes(4)) . '@example.com', self::PASSWORD],
            ['garbage', self::PASSWORD],
            [$staff->email, ''],
        ] as [$email, $password]) {
            try {
                $this->auth->checkPassword($email, $password, $this->request());
                self::fail('should refuse');
            } catch (AuthError $e) {
                $messages[] = $e->getMessage();
            }
        }
        self::assertCount(1, array_unique($messages), 'unknown email and wrong password look the same');

        // Field agents sign in by phone: a hash on their row is ignored.
        $this->users->syncRoles($staff->id, ['field_agent']);
        try {
            $this->auth->checkPassword($staff->email, self::PASSWORD, $this->request());
            self::fail('field agents do not use passwords');
        } catch (AuthError $e) {
            self::assertSame(AuthError::badPassword()->getMessage(), $e->getMessage());
        }

        // Nor does a caretaker with a hash (e.g. demoted staff).
        $this->users->syncRoles($staff->id, ['caretaker']);
        $this->expectExceptionObject(AuthError::badPassword());
        $this->auth->checkPassword($staff->email, self::PASSWORD, $this->request());
    }

    public function testFiveWrongPasswordsLockEvenTheRightOne(): void
    {
        [$staff] = $this->staffWithPassword('admin');

        for ($i = 0; $i < AuthService::PASSWORD_MAX_ATTEMPTS; $i++) {
            try {
                $this->auth->checkPassword($staff->email, 'wrong password ' . $i, $this->request());
            } catch (AuthError) {
            }
        }
        $state = $this->users->passwordState($staff->id);
        self::assertNotNull($state['locked_until']);
        self::assertSame('password_locked', $this->lastTemplate($staff->phone->e164()));

        try {
            $this->auth->checkPassword($staff->email, self::PASSWORD, $this->request());
            self::fail('locked accounts refuse the right password');
        } catch (AuthError $e) {
            self::assertSame(AuthError::badPassword()->getMessage(), $e->getMessage());
        }

        // After the lockout it works again and the count resets.
        $this->db()->prepare('UPDATE users SET password_locked_until = ? WHERE id = ?')
            ->execute([$this->clock->now()->modify('-1 minute')->format('Y-m-d H:i:s'), $staff->id]);
        self::assertSame($staff->id, $this->auth->checkPassword($staff->email, self::PASSWORD, $this->request())->id);
        self::assertSame(0, $this->users->passwordState($staff->id)['failed']);
    }

    public function testChangingCredentialsNeedsTotpAndSignsOutOtherDevices(): void
    {
        $staff = $this->enrolledStaff('editor');
        $secret = $this->secrets[$staff->id];
        $email = 'editor-' . bin2hex(random_bytes(4)) . '@example.com';

        // Field agents have no password to change.
        $agent = $this->enrolledStaff('field_agent');
        try {
            $this->auth->updateCredentials($agent, $email, self::PASSWORD, self::PASSWORD, $this->totp($this->secrets[$agent->id]), new Session(new FileSessionStore(sys_get_temp_dir() . '/kh-test-sessions'), 'x', [], 60, false), $this->request());
            self::fail('field agents sign in by phone');
        } catch (AuthError $e) {
            self::assertStringContainsString('office staff', $e->getMessage());
        }
        $store = new FileSessionStore(sys_get_temp_dir() . '/kh-test-sessions');
        $here = new Session($store, $store->newId(), [], 1800, false);
        $there = new Session($store, $store->newId(), [], 1800, false);
        $this->auth->login($staff, $here, $this->request());
        $this->auth->login($staff, $there, $this->request());
        array_push($this->fxSessions, $here->id(), $there->id());

        foreach ([
            ['bad-email', self::PASSWORD, self::PASSWORD, $this->totp($secret)],
            [$email, 'short', 'short', $this->totp($secret)],
            [$email, self::PASSWORD, self::PASSWORD . 'x', $this->totp($secret)],
            [$email, self::PASSWORD, self::PASSWORD, '000000'],
        ] as [$e, $pw, $confirm, $code]) {
            try {
                $this->auth->updateCredentials($staff, $e, $pw, $confirm, $code, $here, $this->request());
                self::fail('should refuse');
            } catch (AuthError) {
            }
        }
        self::assertFalse($this->reloadUser($staff)->hasPassword);

        self::assertSame('saved', $this->auth->updateCredentials($staff, $email, self::PASSWORD, self::PASSWORD, $this->totp($secret), $here, $this->request()));
        $after = $this->reloadUser($staff);
        self::assertTrue($after->hasPassword);
        self::assertSame($email, $after->email);
        self::assertNotNull($this->authSessions->find($here->id()));
        self::assertNull($this->authSessions->find($there->id()), 'other devices are signed out');
        self::assertSame('password_changed', $this->lastTemplate($staff->phone->e164()));
        $hash = (string) self::scalar($this->db(), 'SELECT password_hash FROM users WHERE id = ?', [$staff->id]);
        self::assertStringStartsWith('$argon2id$', $hash);
        self::assertStringNotContainsString(self::PASSWORD, (string) self::scalar(
            $this->db(),
            "SELECT CAST(changes AS CHAR) FROM audit_logs WHERE action = 'user.credentials_changed' AND entity_id = ? ORDER BY id DESC LIMIT 1",
            [$staff->publicId],
        ));

        // Email only (blank password keeps it); another account's email is refused.
        [$other] = $this->staffWithPassword('editor');
        try {
            $this->auth->updateCredentials($after, $other->email, '', '', $this->totp($secret), $here, $this->request());
            self::fail('taken email');
        } catch (AuthError $e) {
            self::assertStringContainsString('another account', $e->getMessage());
        }
        self::assertSame('unchanged', $this->auth->updateCredentials($after, $email, '', '', $this->totp($secret), $here, $this->request()));
        $store->delete($here->id());
        $store->delete($there->id());
    }

    public function testSetupLinkSetsThePasswordOnceAndExpires(): void
    {
        $staff = $this->staff('moderator');
        $this->users->setEmail($staff->id, 'mod-' . bin2hex(random_bytes(5)) . '@example.com', null, $this->clock->now());
        $staff = $this->reloadUser($staff);
        $actor = AuditActor::system('test');

        // Phone accounts never get one.
        try {
            $this->auth->issueSetupLink($this->caretaker(), $actor);
            self::fail('caretakers have no password');
        } catch (AuthError) {
        }

        $token = $this->auth->issueSetupLink($staff, $actor);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $token);
        self::assertFalse(self::scalar($this->db(), 'SELECT 1 FROM users WHERE password_setup_hash = ?', [$token]), 'only a keyed hash is stored');
        self::assertSame($staff->id, $this->auth->setupLinkUser($token)?->id);
        self::assertNull($this->auth->setupLinkUser('x' . substr($token, 1)));
        self::assertNull($this->auth->setupLinkUser('../../etc'));

        foreach ([['short', 'short'], [self::PASSWORD, self::PASSWORD . 'x']] as [$pw, $confirm]) {
            try {
                $this->auth->completeSetup($token, $pw, $confirm, $this->request());
                self::fail('should refuse');
            } catch (AuthError) {
            }
        }
        self::assertNotNull($this->auth->setupLinkUser($token), 'a refused password does not use up the link');

        $done = $this->auth->completeSetup($token, self::PASSWORD, self::PASSWORD, $this->request());
        self::assertTrue($done->hasPassword);
        self::assertSame($staff->id, $this->auth->checkPassword($staff->email, self::PASSWORD, $this->request())->id);
        try {
            $this->auth->completeSetup($token, 'another long passphrase', 'another long passphrase', $this->request());
            self::fail('a link works once');
        } catch (AuthError $e) {
            self::assertSame(AuthError::badSetupLink()->getMessage(), $e->getMessage());
        }

        // A newer link replaces the older one, and links expire.
        $old = $this->auth->issueSetupLink($staff, $actor);
        $new = $this->auth->issueSetupLink($staff, $actor);
        self::assertNull($this->auth->setupLinkUser($old));
        $this->db()->prepare('UPDATE users SET password_setup_expires_at = ? WHERE id = ?')
            ->execute([$this->clock->now()->modify('-1 second')->format('Y-m-d H:i:s'), $staff->id]);
        self::assertNull($this->auth->setupLinkUser($new));
        $this->expectExceptionObject(AuthError::badSetupLink());
        $this->auth->completeSetup($new, 'another long passphrase', 'another long passphrase', $this->request());
    }

    public function testBackOfficeCannotGrantOfficeRoles(): void
    {
        $admin = $this->staff('admin');
        $target = $this->caretaker();
        $service = new AdminService($this->users, $this->authSessions, $this->notifications($this->db(), $this->clock), $this->audit($this->db(), $this->clock), $this->lookups($this->db()), $this->clock);
        $actor = new AuditActor($admin->id, null, 'test');

        foreach (['admin', 'moderator', 'editor'] as $office) {
            try {
                $service->setRoles($admin, $target, ['caretaker', $office], $actor);
                self::fail("granted {$office} from the web");
            } catch (\App\Core\Http\HttpException $e) {
                self::assertStringContainsString('staff:create', $e->getMessage());
            }
        }
        self::assertSame(['caretaker'], $this->reloadUser($target)->roles);

        // Field-side roles still change here; an office role already held is kept untouched.
        self::assertSame('saved', $service->setRoles($admin, $target, ['caretaker', 'field_agent'], $actor));
        $mod = $this->staff('moderator');
        self::assertSame('saved', $service->setRoles($admin, $mod, ['caretaker'], $actor));
        $roles = $this->reloadUser($mod)->roles;
        sort($roles);
        self::assertSame(['caretaker', 'moderator'], $roles);
        self::assertSame('unchanged', $service->setRoles($admin, $this->reloadUser($mod), ['caretaker'], $actor));
    }

    public function testPasswordSignInOverHttpStillNeedsTotp(): void
    {
        $kernel = new Kernel(dirname(__DIR__, 2));
        $kernel->boot();
        $box = $kernel->container()->get('secretbox');
        self::assertInstanceOf(SecretBox::class, $box);
        $staff = $this->enrolledStaff('admin', $box);
        $email = 'admin-' . bin2hex(random_bytes(4)) . '@example.com';
        $this->users->setEmail($staff->id, $email, null, $this->clock->now());
        $this->users->setPasswordHash($staff->id, Password::hash(self::PASSWORD), null, $this->clock->now());

        $cookies = [];
        $server = ['REMOTE_ADDR' => '10.78.' . random_int(0, 255) . '.' . random_int(1, 254)];
        $send = function (string $method, string $path, array $body = [], array $query = []) use ($kernel, &$cookies, $server): Response {
            $response = $kernel->handle(new Request($method, $path, $query, $body, [], $cookies, $server));
            foreach ($response->cookies() as $cookie) {
                [$pair] = explode(';', $cookie, 2);
                [$name, $value] = explode('=', $pair, 2);
                $cookies[rawurldecode($name)] = rawurldecode($value);
                if ($value !== '') {
                    $this->fxSessions[] = rawurldecode($value);
                }
            }

            return $response;
        };
        $token = static function (Response $r): string {
            preg_match('/name="_token" value="([^"]+)"/', $r->body(), $m);

            return $m[1] ?? '';
        };

        $form = $send('GET', '/login/password');
        self::assertSame(200, $form->status());
        self::assertSame('no-store', $form->headers()['Cache-Control'] ?? null);
        // Browsers read "/\evil.com" as "//evil.com": an unsafe next is dropped and
        // the account lands on its own home, /admin for an admin (design §17).
        $base = ['_token' => $token($form), 'rendered_at' => (string) (time() - 10), 'next' => '/\\evil.com'];

        $wrong = $send('POST', '/login/password', $base + ['email' => $email, 'password' => 'nope nope nope']);
        self::assertSame(422, $wrong->status());
        self::assertStringNotContainsString('nope nope nope', $wrong->body(), 'the password is never echoed');

        $ok = $send('POST', '/login/password', ['_token' => $token($wrong)] + $base + ['email' => $email, 'password' => self::PASSWORD]);
        self::assertSame(303, $ok->status());
        self::assertSame('/login/totp', $ok->headers()['Location'] ?? null);
        // Not signed in yet: the admin page still bounces to /login.
        self::assertSame(303, $send('GET', '/admin')->status());

        $totpForm = $send('GET', '/login/totp');
        $done = $send('POST', '/login/totp', ['_token' => $token($totpForm), 'code' => Totp::code($this->secrets[$staff->id], time())]);
        self::assertSame(303, $done->status());
        self::assertSame('/admin', $done->headers()['Location'] ?? null);
        self::assertSame(200, $send('GET', '/admin')->status());
        $security = $send('GET', '/account/security');
        self::assertSame(200, $security->status());
        $weak = $send('POST', '/account/security', [
            '_token' => $token($security), 'email' => $email, 'password' => 'Password1234', 'password_confirm' => 'Password1234',
            'code' => Totp::code($this->secrets[$staff->id], time()),
        ]);
        self::assertSame(422, $weak->status());
        self::assertStringContainsString('too common', $weak->body());
        self::assertStringNotContainsString('Password1234', $weak->body(), 'passwords are never echoed');
        $strong = $send('POST', '/account/security', [
            '_token' => $token($weak), 'email' => $email, 'password' => 'river tea lantern ninety', 'password_confirm' => 'river tea lantern ninety',
            'code' => Totp::code($this->secrets[$staff->id], time() + 30), // sign-in spent this step's code
        ]);
        self::assertSame(303, $strong->status());
        self::assertSame('/account/security?done=saved', $strong->headers()['Location'] ?? null);
        self::assertStringContainsString('Other devices were signed out', $send('GET', '/account/security', [], ['done' => 'saved'])->body());
        self::assertSame('password', (string) self::scalar(
            $this->db(),
            "SELECT JSON_UNQUOTE(JSON_EXTRACT(changes, '$.method')) FROM audit_logs WHERE action = 'user.logged_in' AND entity_id = ? ORDER BY id DESC LIMIT 1",
            [$staff->publicId],
        ));

        // Caretakers have no security page.
        self::assertSame(403, $this->browserAs($this->caretaker())['get']('/account/security')->status());
    }

    public function testSetupLinkOverHttpThenAuthenticatorThenSignedIn(): void
    {
        [$send, $token, $kernel] = $this->anonymousBrowser();
        $auth = $kernel->container()->get('auth');
        self::assertInstanceOf(AuthService::class, $auth);
        $staff = $this->staff('editor');
        $email = 'editor-' . bin2hex(random_bytes(5)) . '@example.com';
        $this->users->setEmail($staff->id, $email, null, $this->clock->now());
        $link = $auth->issueSetupLink($this->reloadUser($staff), AuditActor::system('test'));

        self::assertSame(410, $send('GET', '/staff/setup/' . str_repeat('A', 43))->status(), 'unknown link');
        $page = $send('GET', '/staff/setup/' . $link);
        self::assertSame(200, $page->status());
        self::assertSame('no-referrer', $page->headers()['Referrer-Policy'] ?? null);
        self::assertSame('no-store', $page->headers()['Cache-Control'] ?? null);
        self::assertStringContainsString($email, $page->body());

        $mismatch = $send('POST', '/staff/setup/' . $link, ['_token' => $token($page), 'password' => self::PASSWORD, 'password_confirm' => 'nope']);
        self::assertSame(422, $mismatch->status());
        $ok = $send('POST', '/staff/setup/' . $link, ['_token' => $token($mismatch), 'password' => self::PASSWORD, 'password_confirm' => self::PASSWORD]);
        self::assertSame(303, $ok->status());
        self::assertSame('/login/totp', $ok->headers()['Location'] ?? null);
        self::assertSame(303, $send('GET', '/admin')->status(), 'not signed in before the authenticator');

        // First sign-in enrolls the authenticator, labelled with the email, then lands on the workspace.
        $enroll = $send('GET', '/login/totp');
        self::assertSame(1, preg_match('/<code class="u-code-block">([A-Z2-7]+)<\/code>/', $enroll->body(), $m));
        self::assertStringContainsString(rawurlencode($email), $enroll->body());
        $done = $send('POST', '/login/totp', ['_token' => $token($enroll), 'code' => Totp::code($m[1] ?? '', time())]);
        self::assertSame(303, $done->status());
        self::assertSame('/admin', $done->headers()['Location'] ?? null);
        self::assertSame(200, $send('GET', '/admin')->status());
        self::assertSame('setup_link', (string) self::scalar(
            $this->db(),
            "SELECT JSON_UNQUOTE(JSON_EXTRACT(changes, '$.method')) FROM audit_logs WHERE action = 'user.logged_in' AND entity_id = ? ORDER BY id DESC LIMIT 1",
            [$staff->publicId],
        ));
        self::assertSame(410, $send('GET', '/staff/setup/' . $link)->status(), 'used up');
    }

    public function testPhoneSignInOverHttp(): void
    {
        [$send, $token, $kernel] = $this->anonymousBrowser();
        $hasher = $kernel->container()->get('hasher');
        self::assertInstanceOf(Hasher::class, $hasher);
        $phone = self::freshPhone();
        $this->fxPhones[] = $phone;
        $national = '0' . substr($phone, 4, 3) . ' ' . substr($phone, 7, 3) . ' ' . substr($phone, 10);

        $form = $send('GET', '/login');
        $sent = $send('POST', '/login/code', ['_token' => $token($form), 'phone' => $national, 'rendered_at' => (string) (time() - 10), 'next' => '/']);
        self::assertSame(303, $sent->status());
        self::assertSame('/login/verify', $sent->headers()['Location'] ?? null);

        // The code page counts down to "Send a new code"; asking early is refused.
        $verify = $send('GET', '/login/verify');
        self::assertStringContainsString('Send a new code in', $verify->body());
        self::assertSame(429, $send('POST', '/login/resend', ['_token' => $token($verify)])->status());

        // Swap in a code we know (only its hash is stored), then type it the way people paste it.
        $this->db()->prepare('UPDATE login_codes SET code_hash = ? WHERE phone_e164 = ?')
            ->execute([$hasher->keyed('login|' . $phone . '|246810'), $phone]);
        $in = $send('POST', '/login/verify', ['_token' => $token($verify), 'code' => '246 810', 'first_name' => 'Jane', 'last_name' => 'Muthoni']);
        self::assertSame(303, $in->status());
        self::assertSame('/my', $in->headers()['Location'] ?? null);
        self::assertSame(200, $send('GET', '/my')->status());
        $this->db()->prepare('DELETE FROM login_codes WHERE phone_e164 = ?')->execute([$phone]);
    }

    public function testAnAuthenticatorCodeWorksOnce(): void
    {
        $staff = $this->enrolledStaff('moderator');
        $code = $this->totp($this->secrets[$staff->id]);

        $this->auth->verifyTotp($staff, $code, $this->request());
        try {
            $this->auth->verifyTotp($staff, $code, $this->request());
            self::fail('a used code was accepted again');
        } catch (AuthError) {
            self::addToAssertionCount(1);
        }

        // An older step (still inside the drift window) is refused once a newer one was used.
        $previous = Totp::code($this->secrets[$staff->id], $this->clock->now()->getTimestamp() - 30);
        $this->expectException(AuthError::class);
        $this->auth->verifyTotp($staff, $previous, $this->request());
    }

    public function testSessionsHaveAnAbsoluteAgeAndStaffAreBoundToTheirBrowser(): void
    {
        $staff = $this->enrolledStaff('moderator');
        $caretaker = $this->reloadUser($this->caretaker());
        $hasher = new Hasher('0000000000000000000000000000000000000000000000000000000000000001');
        $now = $this->clock->now();
        $row = static fn (string $createdAgo, string $ua): array => [
            'last_seen_at' => \App\Shared\Support\Time::toDb($now),
            'expires_at' => \App\Shared\Support\Time::toDb($now->modify('+10 minutes')),
            'created_at' => \App\Shared\Support\Time::toDb($now->modify('-' . $createdAgo)),
            'user_agent_hash' => $hasher->keyed('ua|' . $ua),
        ];

        self::assertTrue($this->auth->sessionIsValid($staff, $row('1 hour', 'phpunit'), $this->request()));
        self::assertFalse($this->auth->sessionIsValid($staff, $row('13 hours', 'phpunit'), $this->request()), 'staff: 12 h at most');
        self::assertFalse($this->auth->sessionIsValid($staff, $row('1 hour', 'Other browser'), $this->request()), 'staff cookie from another browser');

        // Caretakers keep their session across browser updates, for 30 days.
        self::assertTrue($this->auth->sessionIsValid($caretaker, $row('20 days', 'Other browser'), $this->request()));
        self::assertFalse($this->auth->sessionIsValid($caretaker, $row('31 days', 'phpunit'), $this->request()));
    }

    /**
     * A signed-out browser that keeps its cookies, plus a CSRF token reader.
     *
     * @return array{0: \Closure(string, string, array<string, string>=): Response, 1: \Closure(Response): string, 2: Kernel}
     */
    private function anonymousBrowser(): array
    {
        $kernel = new Kernel(dirname(__DIR__, 2));
        $kernel->boot();
        $cookies = [];
        $server = ['REMOTE_ADDR' => '10.79.' . random_int(0, 255) . '.' . random_int(1, 254)];
        $send = function (string $method, string $path, array $body = []) use ($kernel, &$cookies, $server): Response {
            $response = $kernel->handle(new Request($method, $path, [], $body, ['User-Agent' => 'phpunit'], $cookies, $server));
            foreach ($response->cookies() as $cookie) {
                [$pair] = explode(';', $cookie, 2);
                [$name, $value] = explode('=', $pair, 2);
                $cookies[rawurldecode($name)] = rawurldecode($value);
                if ($value !== '') {
                    $this->fxSessions[] = rawurldecode($value);
                }
            }

            return $response;
        };
        $token = static function (Response $r): string {
            preg_match('/name="_token" value="([^"]+)"/', $r->body(), $m);

            return $m[1] ?? '';
        };

        return [$send, $token, $kernel];
    }

    /** @var array<int, string> */
    private array $secrets = [];

    /** @return array{0: User} */
    private function staffWithPassword(string $role): array
    {
        $user = $this->staff($role);
        $this->users->setEmail($user->id, $role . '-' . bin2hex(random_bytes(5)) . '@example.com', null, $this->clock->now());
        $this->users->setPasswordHash($user->id, Password::hash(self::PASSWORD), null, $this->clock->now());

        return [$this->reloadUser($user)];
    }

    private function enrolledStaff(string $role, ?SecretBox $box = null): User
    {
        $user = $this->staff($role);
        $secret = Totp::generateSecret();
        $this->users->setTotpSecret($user->id, ($box ?? $this->box())->seal($secret), $this->clock->now());
        $this->secrets[$user->id] = $secret;

        return $this->reloadUser($user);
    }

    private function reloadUser(User $user): User
    {
        $found = $this->users->find($user->id);
        self::assertNotNull($found);

        return $found;
    }

    /** Code for the service calls, which run on the frozen clock. */
    private function totp(string $secret): string
    {
        return Totp::code($secret, $this->clock->now()->getTimestamp());
    }

    private function request(): Request
    {
        return new Request('POST', '/login/password', server: ['REMOTE_ADDR' => '127.0.0.1'], headers: ['User-Agent' => 'phpunit']);
    }

    private function lastTemplate(string $phone): mixed
    {
        return self::scalar($this->db(), 'SELECT template_code FROM notifications WHERE phone_e164 = ? ORDER BY id DESC LIMIT 1', [$phone]);
    }
}
