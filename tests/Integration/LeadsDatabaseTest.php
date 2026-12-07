<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Modules\Leads\LeadRepository;
use App\Modules\Leads\LeadService;

/**
 * Leads (M15, design §8): reveal returns the caretaker's number, writes a
 * lead event, counts repeat taps once, hands out nothing for listings that
 * are not live, and 429s past the rate limit.
 */
final class LeadsDatabaseTest extends DatabaseTestCase
{
    use SharedServices;
    use ListingFixtures;

    private LeadRepository $leads;

    protected function setUp(): void
    {
        $this->bootFixtures();
        $this->leads = new LeadRepository($this->db(), $this->lookups($this->db()));
    }

    protected function tearDown(): void
    {
        $this->cleanFixtures();
    }

    public function testRevealReturnsPhoneAndLogsOneLeadPerRenterPerDay(): void
    {
        $caretaker = $this->caretaker();
        $listing = $this->unit($caretaker);
        $service = new LeadService($this->leads, $this->clock);
        $renter = str_repeat('a', 64);

        $first = $service->reveal($listing, 'call', $renter);
        self::assertSame($caretaker->phone->e164(), $first);
        self::assertSame($first, $service->reveal($listing, 'call', $renter), 'a repeat tap still gets the number');
        self::assertSame(1, $this->leadCount($listing->id), 'a repeat tap is not a new lead');

        $service->reveal($listing, 'whatsapp', $renter);
        $service->reveal($listing, 'call', str_repeat('b', 64));
        self::assertSame(3, $this->leadCount($listing->id));

        $this->clock->advance('+25 hours');
        $service->reveal($listing, 'call', $renter);
        self::assertSame(4, $this->leadCount($listing->id));

        // The caretaker's page counts renters, not taps.
        self::assertSame([$listing->id => 2], $this->leads->rentersPerListing([$listing->id], $this->clock->now()->modify('-7 days')));
    }

    public function testNothingIsHandedOutForListingsThatAreNotLive(): void
    {
        $caretaker = $this->caretaker();
        $stale = $this->unit($caretaker, '-8 days');
        $disputed = $this->unit($caretaker);
        $this->listings->markDisputed($disputed->id, $this->clock->now());
        $service = new LeadService($this->leads, $this->clock);

        self::assertNull($service->reveal($stale, 'call', str_repeat('c', 64)));
        self::assertNull($service->reveal($this->fresh($disputed), 'call', str_repeat('c', 64)));

        // Suspended caretaker: no number, no lead.
        $live = $this->unit($caretaker);
        $this->users->suspend($caretaker->id, null, $this->clock->now());
        self::assertNull($service->reveal($live, 'call', str_repeat('c', 64)));

        foreach ([$stale, $disputed, $live] as $l) {
            self::assertSame(0, $this->leadCount($l->id));
        }
    }

    public function testRevealOverHttpIsRateLimited(): void
    {
        $caretaker = $this->caretaker();
        $listing = $this->unit($caretaker);
        $post = $this->renter($listing);
        $path = '/l/' . $listing->publicId . '/reveal';

        $first = $post($path, ['channel' => 'call']);
        self::assertSame(200, $first->status());
        self::assertStringContainsString('tel:' . $caretaker->phone->e164(), $first->body());
        self::assertStringContainsString('no-store', $first->headers()['Cache-Control'] ?? '');
        self::assertSame(1, $this->leadCount($listing->id));

        // 20 an hour per renter: the 21st is refused before the number is read.
        for ($i = 2; $i <= 20; ++$i) {
            self::assertSame(200, $post($path, ['channel' => 'whatsapp'])->status(), "reveal {$i}");
        }
        $refused = $post($path, ['channel' => 'call']);
        self::assertSame(429, $refused->status());
        self::assertArrayHasKey('Retry-After', $refused->headers());
        self::assertStringNotContainsString($caretaker->phone->e164(), $refused->body());

        // Not live: 404, and the number never appears.
        $other = $this->unit($caretaker, '-8 days');
        $postOther = $this->renter($this->unit($caretaker));
        self::assertSame(404, $postOther('/l/' . $other->publicId . '/reveal', ['channel' => 'call'])->status());
    }

    private function leadCount(int $listingId): int
    {
        return (int) self::scalar($this->db(), 'SELECT COUNT(*) FROM lead_events WHERE listing_id = ?', [$listingId]);
    }
}
