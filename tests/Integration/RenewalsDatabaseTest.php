<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Core\Http\Request;
use App\Core\Kernel;
use App\Modules\Accounts\User;
use App\Modules\Accounts\UserRepository;
use App\Modules\Buildings\BuildingData;
use App\Modules\Buildings\BuildingRepository;
use App\Modules\Listings\Listing;
use App\Modules\Listings\ListingData;
use App\Modules\Listings\ListingRepository;
use App\Modules\Renewals\Renewal;
use App\Modules\Renewals\RenewalInboundRouter;
use App\Modules\Renewals\RenewalRepository;
use App\Modules\Renewals\RenewalService;
use App\Modules\Reports\ReportRepository;
use App\Modules\Seo\AreaRepository;
use App\Shared\Audit\AuditActor;
use App\Shared\Lookups\LookupTable;
use App\Shared\Notifications\NotificationRepository;
use App\Shared\Support\FrozenClock;
use App\Shared\Support\Geo\SpatialSql;
use App\Shared\Support\Phone;
use App\Shared\Support\PublicId;
use App\Shared\Support\Time;

/**
 * Renewals (M13, design §10 flow B): day-6 question, one open question per
 * phone, reply 1 confirms, reply 2 marks taken, GET on /r/{token} is read-only.
 */
final class RenewalsDatabaseTest extends DatabaseTestCase
{
    use SharedServices;

    private FrozenClock $clock;
    private UserRepository $users;
    private BuildingRepository $buildings;
    private ListingRepository $listings;
    private RenewalRepository $renewals;
    private NotificationRepository $notifRepo;

    /** @var list<int> */
    private array $listingIds = [];
    /** @var list<int> */
    private array $buildingIds = [];
    /** @var list<string> */
    private array $phones = [];
    /** @var array<int, int> caretaker id => building id */
    private array $buildingByOwner = [];

    protected function setUp(): void
    {
        // Wall-clock "now": the Kernel requests below run on the real clock.
        $this->clock = new FrozenClock(date('Y-m-d H:i:s'));
        $db = $this->db();
        $this->users = new UserRepository($db, $this->lookups($db));
        $this->buildings = new BuildingRepository($db, SpatialSql::detect($db));
        $this->listings = new ListingRepository($db, SpatialSql::detect($db), $this->lookups($db));
        $this->renewals = new RenewalRepository($db, $this->lookups($db));
        $this->notifRepo = new NotificationRepository($db, $this->lookups($db));
    }

    protected function tearDown(): void
    {
        $db = $this->db();
        foreach ($this->phones as $phone) {
            $db->prepare('DELETE FROM inbound_messages WHERE sender = :p')->execute(['p' => $phone]);
            $db->prepare('DELETE FROM notifications WHERE phone_e164 = :p')->execute(['p' => $phone]);
        }
        if ($this->listingIds !== []) {
            $ids = implode(',', $this->listingIds);
            $db->exec("DELETE FROM renewals WHERE listing_id IN ({$ids})");
            $db->exec("DELETE FROM listings WHERE id IN ({$ids})");
        }
        if ($this->buildingIds !== []) {
            $db->exec('DELETE FROM buildings WHERE id IN (' . implode(',', $this->buildingIds) . ')');
        }
        foreach ($this->phones as $phone) {
            $db->prepare('DELETE ur FROM user_roles ur JOIN users u ON u.id = ur.user_id WHERE u.phone_e164 = :p')->execute(['p' => $phone]);
            $db->prepare('DELETE FROM users WHERE phone_e164 = :p')->execute(['p' => $phone]);
        }
    }

    public function testAsksOnDaySixNotDayFive(): void
    {
        $caretaker = $this->caretaker();
        $listing = $this->unit($caretaker, '-5 days');

        self::assertNull($this->service()->askNext($caretaker->id), 'day 5: not due yet');
        self::assertNotContains($caretaker->id, $this->due());

        $this->verifiedAt($listing, '-6 days -1 hour');
        self::assertContains($caretaker->id, $this->due());
        $renewalId = $this->service()->askNext($caretaker->id);
        self::assertNotNull($renewalId);

        // The SMS carries the unit and a 43-char link token; only its hash is stored.
        self::assertSame('renewal_check', self::scalar($this->db(), 'SELECT template_code FROM notifications WHERE phone_e164 = ? ORDER BY id DESC LIMIT 1', [$caretaker->phone->e164()]));
        $token = $this->lastToken();
        self::assertSame(hash('sha256', $token), self::scalar($this->db(), 'SELECT token_hash FROM renewals WHERE id = ?', [$renewalId]));

        // Asked once per cycle: no second question about the same confirmation.
        $this->answerDirect($renewalId, Renewal::TAKEN); // closes the open slot without re-verifying
        $this->listings->setStatus($listing->id, 'active', $caretaker->id, $this->clock->now());
        self::assertNull($this->service()->askNext($caretaker->id));
    }

    public function testOneOpenQuestionPerPhone(): void
    {
        $caretaker = $this->caretaker();
        $older = $this->unit($caretaker, '-6 days -5 hours');
        $this->unit($caretaker, '-6 days -1 hour');

        $first = $this->service()->askNext($caretaker->id);
        self::assertNotNull($first);
        self::assertSame($older->id, $this->renewals->find($first)?->listingId, 'oldest confirmation first');

        self::assertNull($this->service()->askNext($caretaker->id), 'a question is already open');
        self::assertNotContains($caretaker->id, $this->due());
        self::assertSame(1, (int) self::scalar($this->db(), 'SELECT COUNT(*) FROM renewals WHERE listing_id IN (' . implode(',', $this->listingIds) . ')'));

        // After the open window, the next unit may be asked.
        $this->clock->advance('+73 hours');
        self::assertNotNull($this->service()->askNext($caretaker->id));
    }

    public function testReplyOneConfirmsAndReplyTwoMarksTaken(): void
    {
        $caretaker = $this->caretaker();
        $a = $this->unit($caretaker, '-6 days -5 hours');
        $b = $this->unit($caretaker, '-6 days -1 hour');
        $phone = $caretaker->phone;

        $firstId = $this->service()->askNext($caretaker->id);
        self::assertNotNull($firstId);
        $this->clock->advance('+2 hours');

        // "1" confirms unit A: last_verified_at resets to now, it stays live.
        $inbound = $this->inbound($phone, '1');
        self::assertTrue($this->router()->route($inbound, $phone, '1'));
        $first = $this->renewals->find($firstId);
        self::assertSame('vacant', $first?->answerCode);
        self::assertSame($firstId, (int) self::scalar($this->db(), 'SELECT matched_renewal_id FROM inbound_messages WHERE id = ?', [$inbound]));
        self::assertSame(Time::toDb($this->clock->now()), self::scalar($this->db(), 'SELECT last_verified_at FROM listings WHERE id = ?', [$a->id]));
        self::assertTrue($this->listings->findByPublicId($a->publicId)?->isLive($this->clock->now()));

        // Answering freed the slot: unit B was asked straight away.
        $secondId = (int) self::scalar($this->db(), 'SELECT id FROM renewals WHERE listing_id = ? AND answered_at IS NULL', [$b->id]);
        self::assertGreaterThan(0, $secondId);

        // "2" marks unit B taken: off the map.
        $inbound2 = $this->inbound($phone, '2');
        self::assertTrue($this->router()->route($inbound2, $phone, '2 TAKEN'));
        $after = $this->listings->findByPublicId($b->publicId);
        self::assertSame('taken', $after?->statusCode);
        self::assertFalse($after->isLive($this->clock->now()));
        self::assertSame('taken', $this->renewals->find($secondId)?->answerCode);

        // Nothing open any more: a stray "1" goes to the help reply.
        self::assertFalse($this->router()->route($this->inbound($phone, '1'), $phone, '1'));
    }

    public function testWhatsAppButtonsAnswerThatQuestionOnlyFromTheCaretakersPhone(): void
    {
        $caretaker = $this->caretaker();
        $a = $this->unit($caretaker, '-6 days -1 hour');
        $renewalId = $this->service()->askNext($caretaker->id);
        self::assertNotNull($renewalId);

        $stranger = Phone::parse(self::freshPhone());
        $this->phones[] = $stranger->e164();
        self::assertFalse($this->router()->routePayload($this->inbound($stranger, 'Taken'), $stranger, $renewalId, 't'), 'not their question');
        self::assertFalse($this->router()->routePayload($this->inbound($caretaker->phone, 'x'), $caretaker->phone, $renewalId, 'x'), 'unknown answer');

        self::assertTrue($this->router()->routePayload($this->inbound($caretaker->phone, 'Still vacant'), $caretaker->phone, $renewalId, 'v'));
        self::assertSame('vacant', $this->renewals->find($renewalId)?->answerCode);
        self::assertSame('whatsapp', self::scalar($this->db(), 'SELECT c.code FROM renewals r JOIN renewal_channels c ON c.id = r.channel_id WHERE r.id = ?', [$renewalId]));
        self::assertTrue($this->listings->findByPublicId($a->publicId)?->isLive($this->clock->now()));

        // A second tap (or the other button) changes nothing and gets no help text.
        self::assertTrue($this->router()->routePayload($this->inbound($caretaker->phone, 'Taken'), $caretaker->phone, $renewalId, 't'));
        self::assertSame('vacant', $this->renewals->find($renewalId)?->answerCode);
    }

    public function testRepliesOnlyMatchTheirOwnPhone(): void
    {
        $caretaker = $this->caretaker();
        $this->unit($caretaker, '-6 days -1 hour');
        self::assertNotNull($this->service()->askNext($caretaker->id));

        $stranger = Phone::parse(self::freshPhone());
        $this->phones[] = $stranger->e164();
        self::assertFalse($this->router()->route($this->inbound($stranger, '1'), $stranger, '1'));

        // Not a 1/2 answer: "12", "100", words.
        foreach (['12', '100', 'YES', 'HELLO'] as $text) {
            self::assertFalse($this->router()->route($this->inbound($caretaker->phone, $text), $caretaker->phone, $text), $text);
        }
    }

    public function testLinkGetChangesNothingAndPostAnswersOnce(): void
    {
        $caretaker = $this->caretaker();
        $listing = $this->unit($caretaker, '-6 days -1 hour');
        $renewalId = $this->service()->askNext($caretaker->id);
        self::assertNotNull($renewalId);
        $token = $this->lastToken();
        $verifiedBefore = self::scalar($this->db(), 'SELECT last_verified_at FROM listings WHERE id = ?', [$listing->id]);

        $kernel = new Kernel(dirname(__DIR__, 2));
        $kernel->boot();

        // GET shows the question and changes nothing, however often it is fetched.
        for ($i = 0; $i < 3; ++$i) {
            $page = $kernel->handle(new Request('GET', '/r/' . $token));
            self::assertSame(200, $page->status());
        }
        self::assertStringContainsString('Yes, still vacant', $page->body());
        self::assertStringContainsString('no-store', $page->headers()['Cache-Control'] ?? '');
        self::assertStringContainsString('noindex', $page->headers()['X-Robots-Tag'] ?? '');
        self::assertNull(self::scalar($this->db(), 'SELECT answered_at FROM renewals WHERE id = ?', [$renewalId]));
        self::assertSame($verifiedBefore, self::scalar($this->db(), 'SELECT last_verified_at FROM listings WHERE id = ?', [$listing->id]));

        // Unknown or malformed tokens: 404. POST without CSRF: 403.
        self::assertSame(404, $kernel->handle(new Request('GET', '/r/' . str_repeat('A', 43)))->status());
        self::assertSame(404, $kernel->handle(new Request('GET', '/r/short'))->status());
        self::assertSame(403, $kernel->handle(new Request('POST', '/r/' . $token, [], ['answer' => 'taken']))->status());
        self::assertNull(self::scalar($this->db(), 'SELECT answered_at FROM renewals WHERE id = ?', [$renewalId]));

        // The POST path: first answer wins.
        $renewal = $this->service()->findByToken($token);
        self::assertNotNull($renewal);
        $actor = new AuditActor(null, null, 'test');
        self::assertSame(RenewalService::ANSWERED, $this->service()->answerFromLink($renewal, Renewal::VACANT, $actor));
        self::assertSame(RenewalService::ALREADY, $this->service()->answerFromLink($renewal, Renewal::TAKEN, $actor));
        self::assertSame('active', $this->listings->findByPublicId($listing->publicId)?->statusCode);
        self::assertSame('link', self::scalar($this->db(), 'SELECT c.code FROM renewals r JOIN renewal_channels c ON c.id = r.channel_id WHERE r.id = ?', [$renewalId]));

        self::assertStringContainsString('Confirmed vacant', $kernel->handle(new Request('GET', '/r/' . $token))->body());
    }

    public function testExpiredLinkAndInactiveListingChangeNothing(): void
    {
        $caretaker = $this->caretaker();
        $listing = $this->unit($caretaker, '-6 days -1 hour');
        self::assertNotNull($this->service()->askNext($caretaker->id));
        $renewal = $this->service()->findByToken($this->lastToken());
        self::assertNotNull($renewal);
        $actor = new AuditActor(null, null, 'test');

        $this->clock->advance('+8 days');
        self::assertSame(RenewalService::EXPIRED, $this->service()->answerFromLink($renewal, Renewal::VACANT, $actor));
        $this->clock->advance('-8 days');

        $this->db()->prepare('UPDATE listings SET deleted_at = NOW() WHERE id = ?')->execute([$listing->id]);
        self::assertSame(RenewalService::INACTIVE, $this->service()->answerFromLink($renewal, Renewal::VACANT, $actor));
        self::assertNull(self::scalar($this->db(), 'SELECT answered_at FROM renewals WHERE id = ?', [$renewal->id]));
    }

    public function testCappedSmsLeavesNoOpenQuestion(): void
    {
        $caretaker = $this->caretaker();
        $listing = $this->unit($caretaker, '-6 days -1 hour');

        // Daily cap 0: the SMS is suppressed, so the question never reached the phone.
        self::assertNull($this->service(cap: 0)->askNext($caretaker->id));
        self::assertSame(0, (int) self::scalar($this->db(), 'SELECT COUNT(*) FROM renewals WHERE listing_id = ?', [$listing->id]));
        self::assertNotNull($this->service()->askNext($caretaker->id), 'a later run asks again');
    }

    public function testSuspendedCaretakersAreNotAsked(): void
    {
        $caretaker = $this->caretaker();
        $this->unit($caretaker, '-6 days -1 hour');
        $this->users->suspend($caretaker->id, null, $this->clock->now());

        self::assertNotContains($caretaker->id, $this->due());
        self::assertNull($this->service()->askNext($caretaker->id));
    }

    private function service(int $cap = 5): RenewalService
    {
        return new RenewalService(
            $this->renewals,
            $this->listings,
            new ReportRepository($this->db(), $this->lookups($this->db())),
            $this->users,
            $this->notifications($this->db(), $this->clock, $this->notifRepo, $cap),
            $this->audit($this->db(), $this->clock),
            $this->clock,
            'http://kodihub.test',
        );
    }

    private function router(): RenewalInboundRouter
    {
        return new RenewalInboundRouter($this->service());
    }

    /** @return list<int> caretakers the batch would ask now */
    private function due(): array
    {
        $now = $this->clock->now();

        return $this->renewals->dueCaretakers($now->modify('-6 days'), $now->modify('-14 days'), $now->modify('-72 hours'), 100_000);
    }

    private function caretaker(): User
    {
        $phone = self::freshPhone();
        $this->phones[] = $phone;
        $user = $this->users->create((new PublicId($this->clock))->generate(), 'Mary', 'Wanjiku', Phone::parse($phone), null, $this->clock->now());
        $this->users->addRole($user->id, 'caretaker');

        return $user;
    }

    private function unit(User $caretaker, string $verifiedAgo): Listing
    {
        if (!isset($this->buildingByOwner[$caretaker->id])) {
            $data = BuildingData::fromInput(['name' => 'Renewal Court', 'lat' => '-1.2009', 'lng' => '36.7820', 'area' => 'ruaka'], $this->lookups($this->db()), new AreaRepository($this->db()));
            $building = $this->buildings->create((new PublicId($this->clock))->generate(), $data, $caretaker->id, $caretaker->id, $this->clock->now());
            $this->buildingIds[] = $building->id;
            $this->buildingByOwner[$caretaker->id] = $building->id;
        }
        $unit = ListingData::fromInput(['category' => '1br', 'rent' => '18000', 'deposit_months' => '1', 'agent_fee' => '0', 'viewing_fee' => '0'], $this->lookups($this->db()));
        $listing = $this->listings->create(
            (new PublicId($this->clock))->generate(),
            $this->buildingByOwner[$caretaker->id],
            $this->lookups($this->db())->id(LookupTable::PROPERTY_CATEGORIES, '1br'),
            'active',
            $unit,
            $caretaker->id,
            $this->clock->now(),
            false,
        );
        $this->listingIds[] = $listing->id;
        $this->verifiedAt($listing, $verifiedAgo);

        return $listing;
    }

    private function verifiedAt(Listing $listing, string $ago): void
    {
        $this->db()->prepare('UPDATE listings SET last_verified_at = ? WHERE id = ?')
            ->execute([Time::toDb($this->clock->now()->modify($ago)), $listing->id]);
    }

    private function answerDirect(int $renewalId, string $answer): void
    {
        $this->renewals->markAnswered($renewalId, $answer, 'sms', $this->clock->now());
    }

    /** The link token, read back from the sealed SMS body in the queue. */
    private function lastToken(): string
    {
        $body = $this->box()->open($this->lastJob($this->db())->string('body'));
        if (preg_match('#/r/([A-Za-z0-9_-]{43})(?![A-Za-z0-9_-])#', $body, $m) !== 1) {
            self::fail('No renewal link in: ' . $body);
        }

        return $m[1];
    }

    private function inbound(Phone $phone, string $body): int
    {
        $id = $this->notifRepo->insertInbound('sms', $phone->e164(), $body, 'test-' . bin2hex(random_bytes(8)), $this->clock->now(), $this->clock->now());
        self::assertNotNull($id);

        return $id;
    }
}
