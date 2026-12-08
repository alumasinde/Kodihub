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
use App\Modules\Buildings\Building;
use App\Modules\Buildings\BuildingData;
use App\Modules\Listings\Listing;
use App\Modules\Listings\ListingData;
use App\Modules\Listings\ListingService;
use App\Modules\Moderation\DuplicateGuard;
use App\Modules\Moderation\ModerationRepository;
use App\Modules\Moderation\ModerationService;
use App\Modules\Seo\AreaRepository;
use App\Shared\Audit\AuditActor;
use App\Shared\Notifications\NotificationRepository;
use App\Shared\Storage\Image\ExifData;
use App\Shared\Storage\Image\ProcessedImage;
use App\Shared\Storage\Uploads\UploadOwner;
use App\Shared\Storage\Uploads\UploadRepository;
use App\Shared\Support\Phone;
use App\Shared\Support\PublicId;
use App\Shared\Support\Time;

/**
 * Moderation (M16, design §8 anti-fraud): probation listings queue for review;
 * approve goes live and earns trust, reject costs trust, and a rejection at
 * zero suspends the account and alerts staff. Content and duplicate checks run
 * at post time.
 */
final class ModerationDatabaseTest extends DatabaseTestCase
{
    use SharedServices;
    use ListingFixtures;

    private ModerationRepository $flags;
    private NotificationRepository $notifRepo;
    private AuthSessionRepository $sessions;
    private AuditActor $actor;

    /** @var list<string> Session ids created for HTTP checks. */
    private array $fxSessionIds = [];
    private ?FileSessionStore $fxStore = null;

    protected function setUp(): void
    {
        $this->bootFixtures();
        $db = $this->db();
        $this->flags = new ModerationRepository($db);
        $this->notifRepo = new NotificationRepository($db, $this->lookups($db));
        $this->sessions = new AuthSessionRepository($db);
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

    public function testProbationPostQueuesForReview(): void
    {
        $caretaker = $this->caretaker();
        $listing = $this->post($caretaker, ['floor' => 'G', 'rent' => '19000']);

        self::assertSame('pending_review', $listing->statusCode);
        $queue = array_column($this->flags->queue(), 'public_id');
        self::assertContains($listing->publicId, $queue);
    }

    public function testDescriptionWithAPhoneNumberIsRejected(): void
    {
        try {
            $this->input(['description' => 'New bedsitter, very nice. Call 0712345678 to view.']);
            self::fail('a phone number in the description passed');
        } catch (HttpException $e) {
            self::assertSame(400, $e->status());
        }
        try {
            $this->input(['description' => 'Pay viewing fee of KSh 500 before you come.']);
            self::fail('advance-fee wording passed');
        } catch (HttpException $e) {
            self::assertSame(400, $e->status());
        }
    }

    public function testIdenticalUnitsByOneCaretakerAreAllowed(): void
    {
        // A building has many identical vacancies: the same account reposting
        // identical values is normal and not a flag.
        $caretaker = $this->caretaker();
        $this->post($caretaker, ['floor' => '2nd', 'rent' => '21000']);
        $second = $this->post($caretaker, ['floor' => '2nd', 'rent' => '21000']);
        self::assertSame('pending_review', $second->statusCode);
        self::assertSame([], $this->flagCodes($second));

        $other = $this->post($caretaker, ['floor' => '3rd', 'rent' => '21000']);
        self::assertSame('pending_review', $other->statusCode);
    }

    public function testCrossAccountDuplicateFlagsForReview(): void
    {
        $caretaker = $this->caretaker();
        $this->post($caretaker, ['floor' => 'G', 'rent' => '22000']);

        // An admin can post into someone else's building (building.manage): the
        // identical unit is not an error, but it flags the post for the queue.
        $admin = $this->moderator('admin');
        $listing = $this->post($admin, ['floor' => 'G', 'rent' => '22000'], $this->buildingOf($caretaker));

        self::assertSame('pending_review', $listing->statusCode, 'even staff trust cannot skip a duplicate flag');
        self::assertSame('duplicate', $this->flagCodes($listing)[0] ?? null);
    }

    public function testPhotoReuseAcrossAccountsFlagsForReview(): void
    {
        $ownerA = $this->caretaker();
        $existing = $this->post($ownerA, ['floor' => '1st', 'rent' => '23000']);
        $this->addPhoto($existing, 'aaaaaaaaaaaaaaa0');

        // B is trusted (auto-live) but posts a photo that is one bit off A's.
        $ownerB = $this->caretaker(trust: 9);
        $upload = $this->readyUpload($ownerB, 'aaaaaaaaaaaaaaa1');
        $listing = $this->post($ownerB, ['floor' => '4th', 'rent' => '24000', 'photos' => [$upload]]);

        self::assertSame('pending_review', $listing->statusCode, 'reused photo pushes even a trusted post into review');
        self::assertSame('photo_reuse', $this->flagCodes($listing)[0] ?? null);
    }

    public function testApproveGoesLiveAndEarnsTrust(): void
    {
        $caretaker = $this->caretaker();
        $listing = $this->post($caretaker, ['floor' => '5th', 'rent' => '25000']);
        $moderator = $this->moderator();

        self::assertSame('approved', $this->reviewService()->review($moderator, $listing->publicId, 'approve', null, $this->actor));

        $fresh = $this->fresh($listing);
        self::assertSame('active', $fresh->statusCode);
        self::assertTrue($fresh->isLive($this->clock->now()));
        self::assertSame(1, $this->trust($caretaker->id), 'an approval earns trust');
    }

    public function testThreeApprovalsEndProbation(): void
    {
        $caretaker = $this->caretaker();
        $moderator = $this->moderator();
        $service = $this->reviewService();

        foreach (['A1', 'A2', 'A3'] as $floor) {
            $listing = $this->post($caretaker, ['floor' => $floor, 'rent' => '26000']);
            $service->review($moderator, $listing->publicId, 'approve', null, $this->actor);
        }
        self::assertSame(3, $this->trust($caretaker->id));

        $next = $this->post($caretaker, ['floor' => 'A4', 'rent' => '26000']);
        self::assertSame('active', $next->statusCode, 'three approvals end probation');
    }

    public function testRejectCostsTrustAndSuspendsAtZero(): void
    {
        $moderator = $this->moderator();
        $extra = $this->moderator(); // a second staff phone, to prove the alert goes to staff
        $service = $this->reviewService();

        // A caretaker with a buffer loses one point, stays.
        $trusted = $this->caretaker(trust: 2);
        $ok = $this->post($trusted, ['floor' => 'B1', 'rent' => '27000']);
        self::assertSame('rejected', $service->review($moderator, $ok->publicId, 'reject', 'suspect photos', $this->actor));
        self::assertSame('rejected', $this->fresh($ok)->statusCode);
        self::assertSame(1, $this->trust($trusted->id));
        self::assertNull(self::scalar($this->db(), 'SELECT suspended_at FROM users WHERE id = ?', [$trusted->id]));
        self::assertSame('listing_rejected', $this->lastTemplate($trusted->phone->e164()));

        // A fresh scammer has nothing to lose: the same rejection suspends.
        $scammer = $this->caretaker();
        $bad = $this->post($scammer, ['floor' => 'B2', 'rent' => '27000']);
        $service->review($moderator, $bad->publicId, 'reject', 'fake listing', $this->actor);
        self::assertNotNull(self::scalar($this->db(), 'SELECT suspended_at FROM users WHERE id = ?', [$scammer->id]));
        self::assertSame('listing_rejected', $this->lastTemplate($scammer->phone->e164()));
        self::assertSame('moderation_alert', $this->lastTemplate($extra->phone->e164()), 'staff are alerted');
    }

    public function testReviewOnlyWorksOnPendingListings(): void
    {
        $caretaker = $this->caretaker();
        $listing = $this->post($caretaker, ['floor' => 'C1', 'rent' => '28000']);
        $moderator = $this->moderator();
        $service = $this->reviewService();

        $service->review($moderator, $listing->publicId, 'approve', null, $this->actor);
        try {
            $service->review($moderator, $listing->publicId, 'reject', 'late', $this->actor);
            self::fail('reviewed an already-approved listing');
        } catch (HttpException $e) {
            self::assertSame(404, $e->status());
        }
    }

    public function testQueuePageOverHttp(): void
    {
        $caretaker = $this->caretaker();
        $this->post($caretaker, ['floor' => 'G', 'rent' => '29000']);
        $flagged = $this->post($this->moderator('admin'), ['floor' => 'G', 'rent' => '29000'], $this->buildingOf($caretaker));

        $moderator = $this->moderator();
        [$kernel, $sessionId] = $this->signIn($moderator);
        $server = ['REMOTE_ADDR' => '10.9.9.9'];
        $cookies = ['KH_SID' => $sessionId];

        $page = $kernel->handle(new Request('GET', '/moderation', [], [], [], $cookies, $server));
        self::assertSame(200, $page->status());
        self::assertStringContainsString($caretaker->phone->e164(), $page->body());
        self::assertStringContainsString('Duplicate:', $page->body());
        preg_match('/name="_token" value="([^"]+)"/', $page->body(), $t);
        $token = $t[1] ?? '';
        self::assertNotSame('', $token, 'no CSRF token on the queue page');

        // A caretaker sees nothing: the permission check fires first.
        [$k2, $sid2] = $this->signIn($caretaker);
        $denied = $k2->handle(new Request('GET', '/moderation', [], [], [], ['KH_SID' => $sid2], $server));
        self::assertSame(403, $denied->status());

        $approve = $kernel->handle(new Request(
            'POST', '/moderation/listings/' . $flagged->publicId . '/approve',
            [], ['_token' => $token], [], $cookies, $server,
        ));
        self::assertSame(303, $approve->status());
        self::assertSame('active', $this->fresh($flagged)->statusCode);
        self::assertSame(0, (int) self::scalar($this->db(), 'SELECT COUNT(*) FROM moderation_flags WHERE resolved_at IS NULL AND listing_id = ?', [$flagged->id]));
    }

    private function moderator(string $role = 'moderator'): User
    {
        $user = $this->caretaker();
        $this->users->setRoles($user->id, $role);
        $this->users->markPhoneVerified($user->id, $this->clock->now());
        $found = $this->users->find($user->id);
        self::assertNotNull($found);

        return $found;
    }

    /** The caretaker's fixture building (created on first post/unit). */
    private function buildingOf(User $owner): Building
    {
        $id = $this->fxBuildingByOwner[$owner->id] ?? null;
        self::assertNotNull($id, 'post a unit first so the building exists');
        $building = $this->buildings->findById($id);
        self::assertNotNull($building);

        return $building;
    }

    /**
     * Post through the real service (the duplicate checks run here).
     *
     * @param array<string, mixed> $over
     */
    private function post(User $owner, array $over = [], ?Building $building = null): Listing
    {
        // Fixture users keep their creation-time trust; the service reads the model.
        $owner = $this->users->find($owner->id) ?? $owner;
        $building ??= isset($this->fxBuildingByOwner[$owner->id])
            ? $this->buildingOf($owner)
            : $this->makeBuilding($owner);
        $listing = $this->service()->create($owner, $building, $this->input($over), $this->actor);
        $this->fxListingIds[] = $listing->id;

        return $this->fresh($listing);
    }

    private function makeBuilding(User $owner): Building
    {
        $data = BuildingData::fromInput(
            ['name' => 'Flag Court', 'lat' => '-1.2011', 'lng' => '36.7810', 'area' => 'ruaka'],
            $this->lookups($this->db()),
            new AreaRepository($this->db()),
        );
        $building = $this->buildings->create((new PublicId($this->clock))->generate(), $data, $owner->id, $owner->id, $this->clock->now());
        $this->fxBuildingIds[] = $building->id;
        $this->fxBuildingByOwner[$owner->id] = $building->id;

        return $building;
    }

    /** @param array<string, mixed> $over */
    private function input(array $over = []): ListingData
    {
        return ListingData::fromInput($over + [
            'category' => '1br',
            'rent' => '18000',
            'deposit_months' => '1',
            'water_deposit' => '0',
            'power_deposit' => '0',
            'agent_fee' => '0',
            'viewing_fee' => '0',
        ], $this->lookups($this->db()));
    }

    private function service(): ListingService
    {
        return new ListingService(
            $this->listings,
            new UploadRepository($this->db(), $this->lookups($this->db())),
            new DuplicateGuard($this->flags),
            $this->lookups($this->db()),
            new PublicId($this->clock),
            $this->audit($this->db(), $this->clock),
            $this->clock,
        );
    }

    private function reviewService(): ModerationService
    {
        return new ModerationService(
            $this->flags,
            $this->listings,
            $this->users,
            $this->notifications($this->db(), $this->clock, $this->notifRepo),
            $this->audit($this->db(), $this->clock),
            $this->clock,
        );
    }

    /** A listing photo row with a chosen hash, as the pipeline would have written it. */
    private function addPhoto(Listing $listing, string $phash): void
    {
        $driver = $this->lookups($this->db())->id('storage_drivers', 'local');
        $this->listings->addPhoto(
            $listing->id, $driver, 'photos/test-' . bin2hex(random_bytes(4)) . '.webp',
            960, 1280, 1000, $phash, null, null, 0, $this->clock->now(),
        );
    }

    /** A ready upload session for $owner carrying a chosen photo hash. */
    private function readyUpload(User $owner, string $phash): string
    {
        $uploads = new UploadRepository($this->db(), $this->lookups($this->db()));
        $upload = $uploads->create(
            (new PublicId($this->clock))->generate(),
            UploadOwner::user($owner->id),
            'incoming/test-' . bin2hex(random_bytes(4)),
            'local',
            $this->clock->now()->modify('+1 hour'),
            $this->clock->now(),
        );
        $uploads->markUploaded($upload->id, $this->clock->now());
        $uploads->markProcessing($upload->id);
        $image = new ProcessedImage('webp', 'thumb', 960, 1280, $phash, new ExifData());
        self::assertTrue($uploads->markReady($upload->id, 'photos/' . $upload->publicId . '.webp', 'photos/' . $upload->publicId . '_thumb.webp', $image, $this->clock->now()));

        return $upload->publicId;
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

    /** @return list<string> */
    private function flagCodes(Listing $listing): array
    {
        return array_column($this->flags->openFlags([$listing->id])[$listing->id] ?? [], 'code');
    }

    private function trust(int $userId): int
    {
        return (int) self::scalar($this->db(), 'SELECT trust_score FROM users WHERE id = ?', [$userId]);
    }

    private function lastTemplate(string $phone): mixed
    {
        return self::scalar($this->db(), 'SELECT template_code FROM notifications WHERE phone_e164 = ? ORDER BY id DESC LIMIT 1', [$phone]);
    }
}
