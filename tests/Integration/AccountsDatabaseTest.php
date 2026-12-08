<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Core\Http\FileSessionStore;
use App\Core\Http\Request;
use App\Core\Http\Session;
use App\Core\Security\Hasher;
use App\Modules\Accounts\AuthError;
use App\Modules\Accounts\AuthService;
use App\Modules\Accounts\AuthSessionRepository;
use App\Modules\Accounts\LoginCodeRepository;
use App\Modules\Accounts\Totp;
use App\Modules\Accounts\UserRepository;
use App\Shared\Support\FrozenClock;
use App\Shared\Support\Phone;
use App\Shared\Support\PublicId;
use App\Shared\Support\SystemClock;
use App\Shared\Support\Time;
use DateTimeImmutable;
use PDO;

/** Login codes, sessions, sign-up and sign-in, TOTP — against the real schema. */
final class AccountsDatabaseTest extends DatabaseTestCase
{
    use SharedServices;

    private const KEY = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    private FrozenClock $clock;
    private Hasher $hasher;
    private UserRepository $users;
    private LoginCodeRepository $codes;
    private AuthSessionRepository $sessions;

    /** @var list<string> Phones this test run created — only these get cleaned up. */
    private array $usedPhones = [];

    private function phone(): Phone
    {
        $phone = Phone::parse(self::freshPhone());
        $this->usedPhones[] = $phone->e164();

        return $phone;
    }

    protected function setUp(): void
    {
        $this->clock = new FrozenClock('2026-12-07 09:00:00');
        $this->hasher = new Hasher(self::KEY);
        $db = $this->db();
        $this->users = new UserRepository($db, $this->lookups($db));
        $this->codes = new LoginCodeRepository($db);
        $this->sessions = new AuthSessionRepository($db);
    }

    private function service(): AuthService
    {
        return new AuthService(
            $this->users,
            $this->codes,
            $this->sessions,
            $this->notifications($this->db(), $this->clock),
            $this->hasher,
            $this->box(),
            new PublicId($this->clock),
            $this->audit($this->db(), $this->clock),
            $this->clock,
            300,   // code ttl
            5,     // max attempts
            1800,  // lockout
            1800,  // staff idle
            604800 // caretaker idle
        );
    }

    private function request(): Request
    {
        return new Request('POST', '/login/verify', server: ['REMOTE_ADDR' => '127.0.0.1'], headers: ['User-Agent' => 'phpunit']);
    }

    private function seedCode(Phone $phone, string $code, ?DateTimeImmutable $expires = null): void
    {
        $now = $this->clock->now();
        $this->codes->create(
            $phone->e164(),
            $this->hasher->keyed('login|' . $phone->e164() . '|' . $code),
            $this->hasher->keyed('ip|127.0.0.1'),
            $expires ?? $now->modify('+300 seconds'),
            $now,
        );
    }

    public function testRequestCodeStoresHashAndQueuesSms(): void
    {
        $before = (int) self::scalar($this->db(), 'SELECT COUNT(*) FROM jobs');
        $phone = $this->phone();
        $this->service()->requestCode($phone, $this->request());

        $row = $this->codes->latestFor($phone->e164());
        self::assertNotNull($row);
        self::assertSame(64, strlen((string) $row['code_hash'])); // HMAC, never the code itself
        self::assertSame(0, (int) $row['attempts']);
        self::assertSame($before + 1, (int) self::scalar($this->db(), 'SELECT COUNT(*) FROM jobs'));
    }

    public function testVerifyCreatesProbationCaretakerOnFirstLogin(): void
    {
        $phone = $this->phone();
        $this->seedCode($phone, '112233');

        $user = $this->service()->verify($phone, '112233', $this->request(), 'Achieng', 'Owuor');

        self::assertSame('Achieng Owuor', $user->fullName());
        self::assertTrue($user->hasRole('caretaker'));
        self::assertTrue($user->hasPermission('listing.create'));
        self::assertFalse($user->isStaff());
        self::assertNotNull($this->users->find($user->id)?->phoneVerifiedAt);
        self::assertNull($this->codes->latestFor($phone->e164())); // code consumed
    }

    public function testVerifyNeedsNamesForNewNumbers(): void
    {
        $phone = $this->phone();
        $this->seedCode($phone, '112233');

        $this->expectExceptionObject(AuthError::namesRequired());
        $this->service()->verify($phone, '112233', $this->request());
    }

    public function testFiveWrongCodesLockThePhone(): void
    {
        $phone = $this->phone();
        $this->seedCode($phone, '654321');
        $auth = $this->service();

        for ($i = 0; $i < 5; $i++) {
            try {
                $auth->verify($phone, '000000', $this->request(), 'Ann', 'Wambui');
                self::fail("attempt {$i} should fail");
            } catch (AuthError $e) {
                self::assertSame(AuthError::badCode()->getMessage(), $e->getMessage());
            }
        }

        // The 5th failure locks: correct code, new code requests — all refused.
        $this->expectExceptionObject(AuthError::locked());
        $auth->verify($phone, '654321', $this->request(), 'Ann', 'Wambui');
    }

    public function testLockedPhoneCannotRequestNewCode(): void
    {
        $phone = $this->phone();
        $this->seedCode($phone, '654321');
        $auth = $this->service();

        for ($i = 0; $i < 5; $i++) {
            try {
                $auth->verify($phone, '999999', $this->request(), 'Ann', 'Wambui');
            } catch (AuthError) {
            }
        }

        $this->expectExceptionObject(AuthError::locked());
        $auth->requestCode($phone, $this->request());
    }

    public function testLockExpiresAfterThirtyMinutes(): void
    {
        $phone = $this->phone();
        $this->seedCode($phone, '654321');
        $auth = $this->service();

        for ($i = 0; $i < 5; $i++) {
            try {
                $auth->verify($phone, '999999', $this->request(), 'Ann', 'Wambui');
            } catch (AuthError) {
            }
        }

        $this->clock->set($this->clock->now()->modify('+1801 seconds'));
        self::assertNull($this->codes->lockedUntil($phone->e164(), 5, 1800, $this->clock->now()));
    }

    public function testExpiredCodeIsRejected(): void
    {
        $phone = $this->phone();
        $this->seedCode($phone, '654321', $this->clock->now()->modify('-1 seconds'));

        $this->expectExceptionObject(AuthError::expired());
        $this->service()->verify($phone, '654321', $this->request(), 'Ann', 'Wambui');
    }

    public function testLoginCreatesSessionRowAndSignsOutOthers(): void
    {
        $phone = $this->phone();
        $this->seedCode($phone, '445566');
        $auth = $this->service();
        $user = $auth->verify($phone, '445566', $this->request(), 'Baraka', 'Mwangi');

        $dir = sys_get_temp_dir() . '/kh-test-sessions';
        $store = new FileSessionStore($dir);
        $deviceA = new Session($store, $store->newId(), [], 604800, false);
        $deviceB = new Session($store, $store->newId(), [], 604800, false);

        $auth->login($user, $deviceA, $this->request());
        $auth->login($user, $deviceB, $this->request());

        self::assertSame($user->id, $deviceA->get('user_id'));
        self::assertCount(2, $this->sessions->forUser($user->id));
        self::assertNotNull($this->sessions->find($deviceA->id()));

        $closed = $auth->logoutOthers($user->id, $deviceB);
        self::assertSame(1, $closed);
        self::assertNull($this->sessions->find($deviceA->id()));
        self::assertNotNull($this->sessions->find($deviceB->id()));
    }

    public function testStaffTotpEnrollmentAndVerification(): void
    {
        $phone = $this->phone();
        $this->seedCode($phone, '778899');
        $auth = $this->service();
        $user = $auth->verify($phone, '778899', $this->request(), 'Njeri', 'Kamau');
        $this->users->setRoles($user->id, 'field_agent');
        $user = $this->users->find($user->id);
        self::assertNotNull($user);
        self::assertTrue($user->isStaff());
        self::assertFalse($user->totpEnrolled);

        // Enroll: fresh secret → confirm with its own code → sealed into the row.
        $secret = Totp::generateSecret();
        try {
            $auth->enrollTotp($user, $secret, '000000', $this->request());
            self::fail('bad confirmation should throw');
        } catch (AuthError) {
        }
        $auth->enrollTotp($user, $secret, Totp::code($secret, $this->clock->now()->getTimestamp()), $this->request());
        self::assertTrue($this->users->find($user->id)?->totpEnrolled);

        // Now a wrong code fails and a right one passes.
        try {
            $auth->verifyTotp($user, '000000', $this->request());
            self::fail('bad totp should throw');
        } catch (AuthError) {
        }
        // The enrollment code's step is spent: sign-in takes the next one (codes are single-use).
        $auth->verifyTotp($user, Totp::code($secret, $this->clock->now()->getTimestamp() + 30), $this->request());
        self::assertNotNull($this->users->totpSecret($user->id));
    }

    public function testAFreshCodeDoesNotGiveFreshGuesses(): void
    {
        $phone = $this->phone();
        $auth = $this->service();
        $this->seedCode($phone, '111111');
        for ($i = 0; $i < 4; $i++) {
            try {
                $auth->verify($phone, '000000', $this->request(), 'Ann', 'Wambui');
            } catch (AuthError) {
            }
        }
        // A new code a minute later: the four wrong tries still count for the phone.
        $this->clock->set($this->clock->now()->modify('+61 seconds'));
        $this->seedCode($phone, '222222');
        try {
            $auth->verify($phone, '000000', $this->request(), 'Ann', 'Wambui');
            self::fail('fifth wrong try');
        } catch (AuthError) {
        }
        $this->expectExceptionObject(AuthError::locked());
        $auth->verify($phone, '222222', $this->request(), 'Ann', 'Wambui');
    }

    public function testACodeWorksOnce(): void
    {
        $phone = $this->phone();
        $this->seedCode($phone, '424242');
        $auth = $this->service();
        $auth->verify($phone, '424242', $this->request(), 'Ann', 'Wambui');

        $this->expectExceptionObject(AuthError::badCode());
        $auth->verify($phone, '424242', $this->request());
    }

    public function testSendsAreCappedPerPhone(): void
    {
        $phone = $this->phone();
        $auth = $this->service();
        $auth->requestCode($phone, $this->request());
        try {
            $auth->requestCode($phone, $this->request());
            self::fail('one a minute');
        } catch (AuthError $e) {
            self::assertSame(AuthError::tooManySends()->getMessage(), $e->getMessage());
        }
        for ($i = 0; $i < AuthService::SENDS_PER_HOUR - 1; $i++) {
            $this->clock->set($this->clock->now()->modify('+61 seconds'));
            $auth->requestCode($phone, $this->request());
        }
        $this->clock->set($this->clock->now()->modify('+61 seconds'));
        $this->expectExceptionObject(AuthError::tooManySends());
        $auth->requestCode($phone, $this->request());
    }

    public function testOfficeStaffNeverSignInByPhone(): void
    {
        $phone = $this->phone();
        $this->seedCode($phone, '313131');
        $auth = $this->service();
        $user = $auth->verify($phone, '313131', $this->request(), 'Wanjiru', 'Admin');
        $this->users->setRoles($user->id, 'admin');

        // Asking for a code looks the same, but no SMS goes out.
        $sms = fn (): int => (int) self::scalar($this->db(), "SELECT COUNT(*) FROM notifications WHERE phone_e164 = ? AND template_code = 'login_code'", [$phone->e164()]);
        $before = $sms();
        $this->clock->set($this->clock->now()->modify('+61 seconds'));
        $auth->requestCode($phone, $this->request());
        self::assertSame($before, $sms(), 'no login code for an office staff number');

        // Even the right code (were it known) does not sign them in.
        $this->clock->set($this->clock->now()->modify('+61 seconds'));
        $this->seedCode($phone, '515151');
        $this->expectExceptionObject(AuthError::badCode());
        $auth->verify($phone, '515151', $this->request());
    }

    public function testSuspendedUserCannotVerify(): void
    {
        $phone = $this->phone();
        $this->seedCode($phone, '556677');
        $auth = $this->service();
        $user = $auth->verify($phone, '556677', $this->request(), 'Otieno', 'Odhiambo');

        $this->users->suspend($user->id, null, $this->clock->now());

        $this->seedCode($phone, '990011');
        $this->expectExceptionObject(AuthError::suspended());
        $auth->verify($phone, '990011', $this->request());
    }

    protected function tearDown(): void
    {
        if ($this->usedPhones === []) {
            return;
        }

        $db = $this->db();
        $in = implode(',', array_fill(0, count($this->usedPhones), '?'));
        $db->prepare("DELETE FROM sessions WHERE user_id IN (SELECT id FROM users WHERE phone_e164 IN ({$in}))")->execute($this->usedPhones);
        $db->prepare("DELETE FROM user_roles WHERE user_id IN (SELECT id FROM users WHERE phone_e164 IN ({$in}))")->execute($this->usedPhones);
        $db->prepare("DELETE FROM users WHERE phone_e164 IN ({$in})")->execute($this->usedPhones);
        $db->prepare("DELETE FROM login_codes WHERE phone_e164 IN ({$in})")->execute($this->usedPhones);
    }
}
