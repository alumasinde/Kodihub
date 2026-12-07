<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Kernel;
use App\Modules\Accounts\User;
use App\Modules\Accounts\UserRepository;
use App\Modules\Buildings\BuildingData;
use App\Modules\Buildings\BuildingRepository;
use App\Modules\Listings\Listing;
use App\Modules\Listings\ListingData;
use App\Modules\Listings\ListingRepository;
use App\Modules\Seo\AreaRepository;
use App\Shared\Lookups\LookupTable;
use App\Shared\Support\FrozenClock;
use App\Shared\Support\Phone;
use App\Shared\Support\PublicId;
use App\Shared\Support\Time;

/**
 * Caretakers with live units, and a Kernel "browser" that keeps its session
 * cookie and CSRF token. Cleans up every row it made. Needs SharedServices.
 */
trait ListingFixtures
{
    private FrozenClock $clock;
    private UserRepository $users;
    private BuildingRepository $buildings;
    private ListingRepository $listings;

    /** @var list<int> */
    private array $fxListingIds = [];
    /** @var list<int> */
    private array $fxBuildingIds = [];
    /** @var list<string> */
    private array $fxPhones = [];
    /** @var array<int, int> caretaker id => building id */
    private array $fxBuildingByOwner = [];

    private function bootFixtures(): void
    {
        // Wall-clock now: Kernel requests run on the real clock.
        $this->clock = new FrozenClock(date('Y-m-d H:i:s'));
        $db = $this->db();
        $this->users = new UserRepository($db, $this->lookups($db));
        $this->buildings = new BuildingRepository($db, \App\Shared\Support\Geo\SpatialSql::detect($db));
        $this->listings = new ListingRepository($db, \App\Shared\Support\Geo\SpatialSql::detect($db), $this->lookups($db));
    }

    private function cleanFixtures(): void
    {
        $db = $this->db();
        foreach ($this->fxPhones as $phone) {
            $db->prepare('DELETE FROM inbound_messages WHERE sender = :p')->execute(['p' => $phone]);
            $db->prepare('DELETE FROM notifications WHERE phone_e164 = :p')->execute(['p' => $phone]);
        }
        if ($this->fxListingIds !== []) {
            $ids = implode(',', $this->fxListingIds);
            foreach (['renewals', 'reports', 'lead_events', 'moderation_flags', 'listing_photos', 'listings'] as $table) {
                $column = $table === 'listings' ? 'id' : 'listing_id';
                $db->exec("DELETE FROM {$table} WHERE {$column} IN ({$ids})");
            }
        }
        if ($this->fxBuildingIds !== []) {
            $db->exec('DELETE FROM buildings WHERE id IN (' . implode(',', $this->fxBuildingIds) . ')');
        }
        foreach ($this->fxPhones as $phone) {
            $db->prepare('DELETE us FROM upload_sessions us JOIN users u ON u.id = us.user_id WHERE u.phone_e164 = :p')->execute(['p' => $phone]);
            $db->prepare('DELETE ur FROM user_roles ur JOIN users u ON u.id = ur.user_id WHERE u.phone_e164 = :p')->execute(['p' => $phone]);
            $db->prepare('DELETE FROM users WHERE phone_e164 = :p')->execute(['p' => $phone]);
        }
    }

    private function caretaker(int $trust = 0): User
    {
        $phone = self::freshPhone();
        $this->fxPhones[] = $phone;
        $user = $this->users->create((new PublicId($this->clock))->generate(), 'Mary', 'Wanjiku', Phone::parse($phone), null, $this->clock->now());
        $this->users->addRole($user->id, 'caretaker');
        $this->db()->prepare('UPDATE users SET trust_score = ? WHERE id = ?')->execute([$trust, $user->id]);

        return $user;
    }

    /** An active unit last confirmed $verifiedAgo (default: a day ago, so live). */
    private function unit(User $caretaker, string $verifiedAgo = '-1 day', int $viewingFee = 0): Listing
    {
        if (!isset($this->fxBuildingByOwner[$caretaker->id])) {
            $data = BuildingData::fromInput(['name' => 'Report Court', 'lat' => '-1.2009', 'lng' => '36.7820', 'area' => 'ruaka'], $this->lookups($this->db()), new AreaRepository($this->db()));
            $building = $this->buildings->create((new PublicId($this->clock))->generate(), $data, $caretaker->id, $caretaker->id, $this->clock->now());
            $this->fxBuildingIds[] = $building->id;
            $this->fxBuildingByOwner[$caretaker->id] = $building->id;
        }
        $unit = ListingData::fromInput(['category' => '1br', 'rent' => '18000', 'deposit_months' => '1', 'agent_fee' => '0', 'viewing_fee' => (string) $viewingFee], $this->lookups($this->db()));
        $listing = $this->listings->create(
            (new PublicId($this->clock))->generate(),
            $this->fxBuildingByOwner[$caretaker->id],
            $this->lookups($this->db())->id(LookupTable::PROPERTY_CATEGORIES, '1br'),
            'active',
            $unit,
            $caretaker->id,
            $this->clock->now(),
            false,
        );
        $this->fxListingIds[] = $listing->id;
        $this->db()->prepare('UPDATE listings SET last_verified_at = ? WHERE id = ?')
            ->execute([Time::toDb($this->clock->now()->modify($verifiedAgo)), $listing->id]);

        return $this->fresh($listing);
    }

    private function fresh(Listing $listing): Listing
    {
        $again = $this->listings->findByPublicId($listing->publicId);
        self::assertNotNull($again);

        return $again;
    }

    /**
     * A renter's browser against the real Kernel: opens the listing page to get
     * a session + CSRF token, then POSTs with them. Own IP and User-Agent, so
     * rate limits from other runs never leak in.
     *
     * @return \Closure(string, array<string, string>): Response
     */
    private function renter(Listing $listing): \Closure
    {
        $kernel = new Kernel(dirname(__DIR__, 2));
        $kernel->boot();
        $server = ['REMOTE_ADDR' => '10.' . random_int(0, 255) . '.' . random_int(0, 255) . '.' . random_int(1, 254)];
        $headers = ['User-Agent' => 'TestRenter/' . bin2hex(random_bytes(6))];

        $page = $kernel->handle(new Request('GET', $listing->url(), [], [], $headers, [], $server));
        self::assertSame(200, $page->status(), 'listing page');
        if (preg_match('/name="_token" id="listing-csrf" value="([^"]+)"/', $page->body(), $t) !== 1) {
            self::fail('No CSRF field on the listing page.');
        }
        $cookies = [];
        foreach ($page->cookies() as $set) {
            [$pair] = explode(';', $set, 2);
            [$name, $value] = explode('=', $pair, 2);
            $cookies[rawurldecode($name)] = rawurldecode($value);
        }
        $token = $t[1];

        return static fn (string $path, array $body): Response => $kernel->handle(
            new Request('POST', $path, [], $body + ['_token' => $token], $headers + ['HX-Request' => 'true'], $cookies, $server)
        );
    }
}
