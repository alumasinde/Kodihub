<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Kernel;
use App\Modules\Accounts\User;
use App\Modules\Accounts\UserRepository;
use App\Modules\Buildings\Building;
use App\Modules\Buildings\BuildingData;
use App\Modules\Buildings\BuildingRepository;
use App\Modules\Buildings\BuildingService;
use App\Modules\Listings\Listing;
use App\Modules\Listings\ListingData;
use App\Modules\Listings\ListingFilter;
use App\Modules\Listings\ListingRepository;
use App\Modules\Listings\ListingService;
use App\Modules\Moderation\DuplicateGuard;
use App\Modules\Moderation\ModerationRepository;
use App\Modules\Seo\AreaRepository;
use App\Shared\Audit\AuditActor;
use App\Shared\Lookups\LookupTable;
use App\Shared\Storage\Uploads\UploadRepository;
use App\Shared\Support\FrozenClock;
use App\Shared\Support\Geo\BoundingBox;
use App\Shared\Support\Geo\GeoPoint;
use App\Shared\Support\Geo\SpatialSql;
use App\Shared\Support\Phone;
use App\Shared\Support\PublicId;
use App\Shared\Support\Time;
use DateTimeImmutable;
use PDO;

/** Listings: the computed-live rule, bbox, move-in cost, ownership, leads/reports. */
final class ListingsDatabaseTest extends DatabaseTestCase
{
    use SharedServices;

    private FrozenClock $clock;
    private UserRepository $users;
    private BuildingRepository $buildings;
    private ListingRepository $listings;

    /** @var list<string> */
    private array $usedPhones = [];
    /** @var list<int> */
    private array $buildingIds = [];
    /** @var list<int> */
    private array $listingIds = [];

    protected function setUp(): void
    {
        $this->clock = new FrozenClock('2026-12-07 09:00:00');
        $db = $this->db();
        $this->users = new UserRepository($db, $this->lookups($db));
        $this->buildings = new BuildingRepository($db, SpatialSql::detect($db));
        $this->listings = new ListingRepository($db, SpatialSql::detect($db), $this->lookups($db));
    }

    protected function tearDown(): void
    {
        if ($this->listingIds !== []) {
            $ids = implode(',', $this->listingIds);
            $this->db()->exec("DELETE FROM lead_events WHERE listing_id IN ({$ids})");
            $this->db()->exec("DELETE FROM reports WHERE listing_id IN ({$ids})");
            $this->db()->exec("DELETE FROM listing_photos WHERE listing_id IN ({$ids})");
            $this->db()->exec("DELETE FROM listings WHERE id IN ({$ids})");
        }
        if ($this->buildingIds !== []) {
            $ids = implode(',', $this->buildingIds);
            $this->db()->exec("DELETE FROM building_fibre_providers WHERE building_id IN ({$ids})");
            $this->db()->exec("DELETE FROM buildings WHERE id IN ({$ids})");
        }
        foreach ($this->usedPhones as $phone) {
            $this->db()->prepare(
                'DELETE ur FROM user_roles ur JOIN users u ON u.id = ur.user_id WHERE u.phone_e164 = :p'
            )->execute(['p' => $phone]);
            $this->db()->prepare('DELETE FROM users WHERE phone_e164 = :p')->execute(['p' => $phone]);
        }
    }

    private function caretaker(?string $role = 'caretaker'): User
    {
        $phone = self::freshPhone();
        $this->usedPhones[] = $phone;
        $user = $this->users->create(
            (new PublicId($this->clock))->generate(),
            'Test',
            'Caretaker',
            Phone::parse($phone),
            null,
            $this->clock->now(),
        );
        if ($role !== null) {
            $this->users->addRole($user->id, $role);
        }

        return $this->users->findByPhone(Phone::parse($phone)) ?? $user;
    }

    private function building(User $owner): Building
    {
        $data = BuildingData::fromInput([
            'name' => 'Ruaka Heights',
            'lat' => '-1.2009',
            'lng' => '36.7820',
            'area' => 'ruaka',
        ], $this->lookups($this->db()), new AreaRepository($this->db()));

        $service = new BuildingService(
            $this->buildings,
            $this->queue($this->db(), $this->clock),
            new PublicId($this->clock),
            $this->audit($this->db(), $this->clock),
            $this->clock,
        );
        $building = $service->create($owner, $data, new AuditActor($owner->id, null, 'test'));
        $this->buildingIds[] = $building->id;

        return $building;
    }

    /** @param array<string, mixed> $over */
    private function input(array $over = []): ListingData
    {
        return ListingData::fromInput($over + [
            'category' => '1br',
            'rent' => '18000',
            'deposit_months' => '1',
            'water_deposit' => '1500',
            'power_deposit' => '2000',
            'agent_fee' => '0',
            'viewing_fee' => '0',
            'floor' => '3rd',
        ], $this->lookups($this->db()));
    }

    private function service(): ListingService
    {
        return new ListingService(
            $this->listings,
            new UploadRepository($this->db(), $this->lookups($this->db())),
            new DuplicateGuard(new ModerationRepository($this->db())),
            $this->lookups($this->db()),
            new PublicId($this->clock),
            $this->audit($this->db(), $this->clock),
            $this->clock,
        );
    }

    private function track(Listing $l): Listing
    {
        $this->listingIds[] = $l->id;

        return $l;
    }

    public function testCaretakerPostWaitsForReview(): void
    {
        $owner = $this->caretaker();
        $listing = $this->track($this->service()->create($owner, $this->building($owner), $this->input(), new AuditActor($owner->id, null, 'test')));

        $this->assertSame('pending_review', $listing->statusCode);
        $this->assertFalse($listing->isLive($this->clock->now()));
        $this->assertNull($listing->fieldVerifiedAt);

        // rent * (1 + deposit) + water + power + agent
        $this->assertSame(18000 * 2 + 1500 + 2000, $listing->moveInCost());

        $count = $this->db()->prepare("SELECT COUNT(*) FROM audit_logs WHERE action = 'listing.created' AND entity_id = :id");
        $count->execute(['id' => $listing->publicId]);
        $this->assertSame(1, (int) $count->fetchColumn());
    }

    public function testFieldVerifiedPostGoesLive(): void
    {
        $agent = $this->caretaker('field_agent');
        $listing = $this->track($this->service()->create($agent, $this->building($agent), $this->input(), new AuditActor($agent->id, null, 'test')));

        $this->assertSame('active', $listing->statusCode);
        $this->assertTrue($listing->isLive($this->clock->now()));
        $this->assertNotNull($listing->fieldVerifiedAt);
        $this->assertNotNull($listing->lastVerifiedAt);
    }

    public function testAnotherCaretakerCannotListInTheBuilding(): void
    {
        $owner = $this->caretaker();
        $other = $this->caretaker();
        $building = $this->building($owner);

        try {
            $this->service()->create($other, $building, $this->input(), new AuditActor($other->id, null, 'test'));
            $this->fail('listed in a foreign building');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->status());
        }
    }

    public function testLiveQueryHonoursStatusFreshnessAndBox(): void
    {
        $agent = $this->caretaker('field_agent');
        $building = $this->building($agent);
        $live = $this->track($this->service()->create($agent, $building, $this->input(), new AuditActor($agent->id, null, 'test')));

        $box = BoundingBox::around($building->location, 2000);
        $cutoff = $this->clock->now()->modify('-' . Listing::LIVE_DAYS . ' days');

        $found = $this->listings->live(new ListingFilter($box), $cutoff);
        $this->assertContains($live->publicId, array_map(static fn (Listing $l): string => $l->publicId, $found));

        // Verified too long ago -> off the map even while status stays 'active'.
        $this->listings->markVerified($live->id, $this->clock->now()->modify('-8 days'));
        $this->assertNotContains($live->publicId, array_map(static fn (Listing $l): string => $l->publicId, $this->listings->live(new ListingFilter($box), $cutoff)));

        // Back in the window -> back on the map (the late renewal case).
        $this->listings->markVerified($live->id, $this->clock->now());
        $this->assertContains($live->publicId, array_map(static fn (Listing $l): string => $l->publicId, $this->listings->live(new ListingFilter($box), $cutoff)));

        // Not active -> off the map.
        $this->listings->setStatus($live->id, 'taken', $agent->id, $this->clock->now());
        $this->assertNotContains($live->publicId, array_map(static fn (Listing $l): string => $l->publicId, $this->listings->live(new ListingFilter($box), $cutoff)));

        // Outside the viewport -> not returned.
        $far = BoundingBox::around(new GeoPoint(-0.1, 36.9), 1000);
        $this->assertNotContains($live->publicId, array_map(static fn (Listing $l): string => $l->publicId, $this->listings->live(new ListingFilter($far), $cutoff)));
    }

    public function testDeletedListingsAndSuspendedCaretakersAreNotLive(): void
    {
        $agent = $this->caretaker('field_agent');
        $building = $this->building($agent);
        $live = $this->track($this->service()->create($agent, $building, $this->input(), new AuditActor($agent->id, null, 'test')));
        $box = BoundingBox::around($building->location, 2000);
        $cutoff = $this->clock->now()->modify('-' . Listing::LIVE_DAYS . ' days');
        $ids = fn (): array => array_map(static fn (Listing $l): string => $l->publicId, $this->listings->live(new ListingFilter($box), $cutoff));

        $this->assertContains($live->publicId, $ids());

        // A suspended caretaker's vacancies leave the map at once, status untouched.
        $this->db()->prepare('UPDATE users SET suspended_at = :now WHERE id = :id')->execute(['now' => '2026-12-07 09:00:00', 'id' => $agent->id]);
        $this->assertNotContains($live->publicId, $ids());
        $this->db()->prepare('UPDATE users SET suspended_at = NULL WHERE id = :id')->execute(['id' => $agent->id]);
        $this->assertContains($live->publicId, $ids());

        // Soft-deleted -> gone.
        $this->db()->prepare('UPDATE listings SET deleted_at = :now WHERE id = :id')->execute(['now' => '2026-12-07 09:00:00', 'id' => $live->id]);
        $this->assertNotContains($live->publicId, $ids());
    }

    public function testUnreviewedListingIsInvisibleToThePublic(): void
    {
        $owner = $this->caretaker();
        $pending = $this->track($this->service()->create($owner, $this->building($owner), $this->input(), new AuditActor($owner->id, null, 'test')));
        $this->assertSame('pending_review', $pending->statusCode);
        $this->assertTrue($pending->isUnderReview());

        $kernel = new Kernel(dirname(__DIR__, 2));
        $kernel->boot();
        $get = static fn (string $path): Response => $kernel->handle(new Request('GET', $path));

        // 404 on both forms: the bare id must not 301 either, or the redirect leaks that it exists.
        $this->assertSame(404, $get($pending->url())->status());
        $this->assertSame(404, $get('/l/' . $pending->publicId)->status());

        // Approved and fresh -> public.
        $this->listings->setStatus($pending->id, 'active', $owner->id, $this->clock->now());
        $this->listings->markVerified($pending->id, new DateTimeImmutable());
        $page = $get($pending->url());
        $this->assertSame(200, $page->status());
        $this->assertStringNotContainsString('Waiting for review', $page->body());
    }

    public function testProbationCapsPostsAtFivePerDay(): void
    {
        $owner = $this->caretaker();
        $building = $this->building($owner);
        $post = fn (): Listing => $this->track($this->service()->create($owner, $building, $this->input(), new AuditActor($owner->id, null, 'test')));

        for ($i = 0; $i < ListingService::PROBATION_DAILY_LIMIT; $i++) {
            $post();
        }

        try {
            $post();
            $this->fail('The sixth probation post in a day must be refused.');
        } catch (HttpException $e) {
            $this->assertSame(429, $e->status());
            // The oldest post (just now) frees a slot in 24 hours.
            $this->assertSame((string) (24 * 3600), $e->headers()['Retry-After']);
        }

        // Deleting a post does not hand the slot back.
        $this->db()->prepare('UPDATE listings SET deleted_at = :now WHERE id = :id')
            ->execute(['now' => Time::toDb($this->clock->now()), 'id' => $this->listingIds[0]]);
        try {
            $post();
            $this->fail('A deleted post must still count toward the cap.');
        } catch (HttpException $e) {
            $this->assertSame(429, $e->status());
        }

        // A day later the window has rolled past every post.
        $this->clock->advance('+1 day +1 second');
        $this->assertSame('pending_review', $post()->statusCode);
    }

    public function testTrustedCaretakersAreNotHeldToTheProbationCap(): void
    {
        $owner = $this->caretaker();
        $this->db()->prepare('UPDATE users SET trust_score = :t WHERE id = :id')
            ->execute(['t' => ListingService::TRUSTED_SCORE, 'id' => $owner->id]);
        $owner = $this->users->find($owner->id);
        $this->assertNotNull($owner);
        $building = $this->building($owner);

        for ($i = 0; $i <= ListingService::PROBATION_DAILY_LIMIT; $i++) {
            $listing = $this->track($this->service()->create($owner, $building, $this->input(), new AuditActor($owner->id, null, 'test')));
            $this->assertSame('active', $listing->statusCode);
        }
    }

    public function testCardsCarryTheirCoverPhotoFromOneQuery(): void
    {
        $agent = $this->caretaker('field_agent');
        $listing = $this->track($this->service()->create($agent, $this->building($agent), $this->input(), new AuditActor($agent->id, null, 'test')));
        $driver = $this->lookups($this->db())->id(LookupTable::STORAGE_DRIVERS, 'local');
        $second = 'photos/' . (new PublicId($this->clock))->generate() . '.webp';
        $cover = 'photos/' . (new PublicId($this->clock))->generate() . '.webp';
        $this->listings->addPhoto($listing->id, $driver, $second, 960, 640, 1000, null, null, null, 1, $this->clock->now());
        $this->listings->addPhoto($listing->id, $driver, $cover, 960, 640, 1000, null, null, null, 0, $this->clock->now());

        $found = array_values(array_filter(
            $this->listings->live(new ListingFilter(BoundingBox::around($listing->location, 2000)), $this->clock->now()->modify('-7 days')),
            static fn (Listing $l): bool => $l->id === $listing->id,
        ));

        $this->assertCount(1, $found);
        $this->assertSame($cover, $found[0]->firstPhoto());
        $this->assertSame([$cover], $found[0]->photoKeys);
    }

    public function testFilters(): void
    {
        $agent = $this->caretaker('field_agent');
        $building = $this->building($agent);
        $direct = $this->track($this->service()->create($agent, $building, $this->input(), new AuditActor($agent->id, null, 'test')));
        $agented = $this->track($this->service()->create($agent, $building, $this->input(['agent_fee' => '3000', 'viewing_fee' => '500']), new AuditActor($agent->id, null, 'test')));
        $box = BoundingBox::around($building->location, 2000);
        $cutoff = $this->clock->now()->modify('-' . Listing::LIVE_DAYS . ' days');
        $ids = static fn (array $ls): array => array_map(static fn (Listing $l): string => $l->publicId, $ls);

        $this->assertContains($direct->publicId, $ids($this->listings->live(new ListingFilter($box, directOnly: true), $cutoff)));
        $this->assertNotContains($agented->publicId, $ids($this->listings->live(new ListingFilter($box, directOnly: true), $cutoff)));

        $this->assertContains($direct->publicId, $ids($this->listings->live(new ListingFilter($box, freeViewingOnly: true), $cutoff)));
        $this->assertNotContains($agented->publicId, $ids($this->listings->live(new ListingFilter($box, freeViewingOnly: true), $cutoff)));

        // move-in cap: direct = 39,500, agented = 42,500
        $capped = $this->listings->live(new ListingFilter($box, maxMoveIn: 40000), $cutoff);
        $this->assertContains($direct->publicId, $ids($capped));
        $this->assertNotContains($agented->publicId, $ids($capped));

        $this->assertNotContains($direct->publicId, $ids($this->listings->live(new ListingFilter($box, kind: 'business-premises'), $cutoff)));
        $this->assertNotContains($direct->publicId, $ids($this->listings->live(new ListingFilter($box, category: 'shop'), $cutoff)));
    }

    public function testListingDataRejectsBadInput(): void
    {
        foreach ([
            'bad category' => ['category' => 'penthouse'],
            'low rent' => ['rent' => '500'],
            'rent text' => ['rent' => 'cheap'],
            'deposit over 6' => ['deposit_months' => '9'],
        ] as $name => $over) {
            try {
                $this->input($over);
                $this->fail("accepted {$name}");
            } catch (HttpException $e) {
                $this->assertSame(400, $e->status(), $name);
            }
        }

        // Anti-fraud: phones and links stay out of descriptions.
        foreach (['Call 0712 345 678', 'see https://wa.me/2547', 'text +254712345678'] as $text) {
            try {
                $this->input(['description' => $text]);
                $this->fail("accepted contact info: {$text}");
            } catch (HttpException $e) {
                $this->assertSame(400, $e->status(), $text);
            }
        }
    }

    public function testEditUpdatesFieldsAndWritesAnAuditRow(): void
    {
        $owner = $this->caretaker();
        $building = $this->building($owner);
        $listing = $this->track($this->service()->create($owner, $building, $this->input(), new AuditActor($owner->id, null, 'test')));

        $fresh = $this->service()->update($owner, $listing, $building, $this->input([
            'rent' => '21500',
            'floor' => '5th',
            'description' => 'Bright corner unit.',
        ]), new AuditActor($owner->id, null, 'test'));

        $this->assertSame(21500, $fresh->rent);
        $this->assertSame('5th', $fresh->floor);
        $this->assertSame('Bright corner unit.', $fresh->description);
        // A probation post keeps waiting for review — nothing new to approve.
        $this->assertSame('pending_review', $fresh->statusCode);

        $audit = self::scalar($this->db(), "SELECT COUNT(*) FROM audit_logs WHERE action = 'listing.updated' AND entity_id = ?", [$listing->publicId]);
        $this->assertSame(1, (int) $audit);
    }

    public function testEditResubmitsARejectedListing(): void
    {
        $owner = $this->caretaker();
        $building = $this->building($owner);
        $listing = $this->track($this->service()->create($owner, $building, $this->input(), new AuditActor($owner->id, null, 'test')));
        $this->listings->setStatus($listing->id, 'rejected', $owner->id, $this->clock->now());

        $fresh = $this->service()->update($owner, $listing, $building, $this->input(), new AuditActor($owner->id, null, 'test'));

        // Fixed it and saved — the unit goes back to the queue, never straight live.
        $this->assertSame('pending_review', $fresh->statusCode);
    }

    public function testProbationEditPullsALiveListingBackToReview(): void
    {
        $owner = $this->caretaker();
        $building = $this->building($owner);
        $listing = $this->track($this->service()->create($owner, $building, $this->input(), new AuditActor($owner->id, null, 'test')));
        // A moderator approved it — now the caretaker swaps the content.
        $this->listings->setStatus($listing->id, 'active', $owner->id, $this->clock->now());
        $listing = $this->listings->findByPublicId($listing->publicId) ?? $listing;
        $this->assertTrue($listing->isLive($this->clock->now()));

        $fresh = $this->service()->update($owner, $listing, $building, $this->input(['rent' => '25000']), new AuditActor($owner->id, null, 'test'));

        $this->assertSame('pending_review', $fresh->statusCode);
        $this->assertFalse($fresh->isLive($this->clock->now()));
    }

    public function testTrustedEditOfALiveListingStaysLive(): void
    {
        $owner = $this->caretaker();
        $this->users->raiseTrust($owner->id, ListingService::TRUSTED_SCORE, 100, $this->clock->now());
        $owner = $this->users->find($owner->id) ?? $owner;
        $building = $this->building($owner);
        // Trusted posts go straight live (design §8).
        $listing = $this->track($this->service()->create($owner, $building, $this->input(), new AuditActor($owner->id, null, 'test')));
        $this->assertSame('active', $listing->statusCode);

        $fresh = $this->service()->update($owner, $listing, $building, $this->input(['rent' => '25000']), new AuditActor($owner->id, null, 'test'));

        $this->assertSame('active', $fresh->statusCode);
        $this->assertTrue($fresh->isLive($this->clock->now()));
    }

    public function testEditOfSomeoneElsesUnitIsForbidden(): void
    {
        $owner = $this->caretaker();
        $other = $this->caretaker();
        $building = $this->building($owner);
        $listing = $this->track($this->service()->create($owner, $building, $this->input(), new AuditActor($owner->id, null, 'test')));

        try {
            $this->service()->update($other, $listing, $building, $this->input(), new AuditActor($other->id, null, 'test'));
            $this->fail('edited another caretaker\'s unit');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->status());
        }
    }

    public function testEditRemovesPhotosAndKeepsTheRest(): void
    {
        $owner = $this->caretaker();
        $building = $this->building($owner);
        $listing = $this->track($this->service()->create($owner, $building, $this->input(), new AuditActor($owner->id, null, 'test')));
        $driver = $this->lookups($this->db())->id(LookupTable::STORAGE_DRIVERS, 'local');
        $this->listings->addPhoto($listing->id, $driver, 'a.webp', 800, 600, 1000, null, null, null, 0, $this->clock->now());
        $this->listings->addPhoto($listing->id, $driver, 'b.webp', 800, 600, 1000, null, null, null, 1, $this->clock->now());

        $photos = $this->listings->photosForEdit($listing->id);
        $this->assertSame(['a.webp', 'b.webp'], array_column($photos, 'storage_key'));

        // Only ids on this listing delete — a forged foreign id cannot strip it.
        $foreign = $this->track($this->service()->create($owner, $building, $this->input(), new AuditActor($owner->id, null, 'test')));
        $this->listings->addPhoto($foreign->id, $driver, 'c.webp', 800, 600, 1000, null, null, null, 0, $this->clock->now());
        $foreignPhoto = $this->listings->photosForEdit($foreign->id)[0];

        $this->assertSame(1, $this->listings->removePhotos($listing->id, [$photos[0]['id'], $foreignPhoto['id']]));
        $this->assertSame(['b.webp'], array_column($this->listings->photosForEdit($listing->id), 'storage_key'));
        $this->assertSame(['c.webp'], array_column($this->listings->photosForEdit($foreign->id), 'storage_key'));
    }
}
