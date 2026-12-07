<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Core\Http\HttpException;
use App\Modules\Listings\Listing;
use App\Modules\Renewals\RenewalInboundRouter;
use App\Modules\Renewals\RenewalRepository;
use App\Modules\Renewals\RenewalService;
use App\Modules\Reports\ReportRepository;
use App\Modules\Reports\ReportService;
use App\Shared\Audit\AuditActor;
use App\Shared\Notifications\NotificationRepository;
use App\Shared\Support\Phone;
use App\Shared\Support\Time;

/**
 * Reports (M14, design §10 flow C): two "taken" reports hide the listing
 * (`disputed`), the caretaker gets the 1/2 SMS, "1" restores it, "2" takes it
 * down; a viewing-fee report drops the Free viewing badge. Both cost trust.
 */
final class ReportsDatabaseTest extends DatabaseTestCase
{
    use SharedServices;
    use ListingFixtures;

    private NotificationRepository $notifRepo;
    private AuditActor $actor;
    private string $salt;

    protected function setUp(): void
    {
        $this->bootFixtures();
        $this->notifRepo = new NotificationRepository($this->db(), $this->lookups($this->db()));
        $this->actor = new AuditActor(null, null, 'test');
        $this->salt = bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        $this->cleanFixtures();
    }

    public function testTwoTakenReportsDisputeAndReplyOneRestores(): void
    {
        $caretaker = $this->caretaker(trust: 3);
        $listing = $this->unit($caretaker);
        $service = $this->reportService();

        self::assertSame(ReportService::RECORDED, $service->report($listing, 'taken', $this->visitor('a'), 'someone moved in', $this->actor));
        self::assertSame('active', $this->fresh($listing)->statusCode, 'one report is not enough');
        self::assertSame(ReportService::DUPLICATE, $service->report($listing, 'taken', $this->visitor('a'), null, $this->actor), 'one per visitor');

        self::assertSame(ReportService::DISPUTED, $service->report($listing, 'taken', $this->visitor('b'), null, $this->actor));
        $disputed = $this->fresh($listing);
        self::assertSame('disputed', $disputed->statusCode);
        self::assertFalse($disputed->isLive($this->clock->now()), 'hidden from the map');
        self::assertSame(2, $this->trust($caretaker->id), 'a dispute costs trust');

        // The caretaker was asked the 1/2 question, with a link.
        self::assertSame('dispute_check', $this->lastTemplate($caretaker->phone->e164()));
        self::assertSame(1, $this->openRenewals($listing));

        // A third report on a disputed listing changes nothing more.
        self::assertSame(ReportService::RECORDED, $service->report($listing, 'taken', $this->visitor('c'), null, $this->actor));
        self::assertSame(2, $this->trust($caretaker->id));

        // "1": back on the map, confirmed now, reports closed.
        $this->clock->advance('+1 hour');
        self::assertTrue($this->router()->route($this->inbound($caretaker->phone, '1'), $caretaker->phone, '1'));
        $restored = $this->fresh($listing);
        self::assertSame('active', $restored->statusCode);
        self::assertTrue($restored->isLive($this->clock->now()));
        self::assertSame(Time::toDb($this->clock->now()), self::scalar($this->db(), 'SELECT last_verified_at FROM listings WHERE id = ?', [$listing->id]));
        self::assertNull(self::scalar($this->db(), 'SELECT disputed_at FROM listings WHERE id = ?', [$listing->id]));
        self::assertSame(0, (int) self::scalar($this->db(), 'SELECT COUNT(*) FROM reports WHERE listing_id = ? AND resolved_at IS NULL', [$listing->id]));
    }

    public function testReplyTwoConfirmsTaken(): void
    {
        $caretaker = $this->caretaker();
        $listing = $this->unit($caretaker);
        $this->dispute($listing);

        self::assertTrue($this->router()->route($this->inbound($caretaker->phone, '2'), $caretaker->phone, '2'));
        self::assertSame('taken', $this->fresh($listing)->statusCode);
        self::assertSame(0, (int) self::scalar($this->db(), 'SELECT COUNT(*) FROM reports WHERE listing_id = ? AND resolved_at IS NULL', [$listing->id]));
        self::assertSame(0, $this->trust($caretaker->id), 'trust floors at zero');
    }

    public function testReportsMoreThan48HoursApartDoNotDispute(): void
    {
        $listing = $this->unit($this->caretaker());
        $service = $this->reportService();

        $service->report($listing, 'taken', $this->visitor('a'), null, $this->actor);
        $this->clock->advance('+49 hours');
        self::assertSame(ReportService::RECORDED, $service->report($listing, 'taken', $this->visitor('b'), null, $this->actor));
        self::assertSame('active', $this->fresh($listing)->statusCode);
    }

    public function testDisputeWaitsBehindAnOpenQuestionThenGoesFirst(): void
    {
        $caretaker = $this->caretaker();
        $due = $this->unit($caretaker, '-6 days -1 hour');
        $other = $this->unit($caretaker);
        self::assertNotNull($this->renewalService()->askNext($caretaker->id));
        self::assertSame('renewal_check', $this->lastTemplate($caretaker->phone->e164()));

        // Disputed while another question is open: one open question per phone, so it waits.
        $this->dispute($other);
        self::assertSame(0, $this->openRenewals($other));

        // Answering the first question asks about the dispute next.
        self::assertTrue($this->router()->route($this->inbound($caretaker->phone, '1'), $caretaker->phone, '1'));
        self::assertSame('active', $this->fresh($due)->statusCode);
        self::assertSame(1, $this->openRenewals($other));
        self::assertSame('dispute_check', $this->lastTemplate($caretaker->phone->e164()));
    }

    public function testViewingFeeReportDropsTheBadgeOnce(): void
    {
        $caretaker = $this->caretaker(trust: 3);
        $listing = $this->unit($caretaker);
        self::assertTrue($listing->hasFreeViewing());
        $service = $this->reportService();

        $service->report($listing, 'viewing_fee', $this->visitor('a'), null, $this->actor);
        $flagged = $this->fresh($listing);
        self::assertFalse($flagged->hasFreeViewing());
        self::assertNotNull($flagged->viewingFeeReportedAt);
        self::assertSame(2, $this->trust($caretaker->id));
        self::assertSame('active', $flagged->statusCode, 'still listed, only the badge goes');

        $service->report($listing, 'viewing_fee', $this->visitor('b'), null, $this->actor);
        self::assertSame(2, $this->trust($caretaker->id), 'penalised once per listing');
    }

    public function testOnlyPublicListingsWithAKnownReason(): void
    {
        $caretaker = $this->caretaker();
        $listing = $this->unit($caretaker);
        $service = $this->reportService();

        foreach (['pending_review', 'taken'] as $status) {
            $this->listings->setStatus($listing->id, $status, $caretaker->id, $this->clock->now());
            try {
                $service->report($listing, 'taken', $this->visitor($status), null, $this->actor);
                self::fail("reported a {$status} listing");
            } catch (HttpException $e) {
                self::assertSame(404, $e->status());
            }
        }
        $this->listings->setStatus($listing->id, 'active', $caretaker->id, $this->clock->now());
        try {
            $service->report($listing, 'nonsense', $this->visitor('x'), null, $this->actor);
            self::fail('unknown reason accepted');
        } catch (HttpException $e) {
            self::assertSame(400, $e->status());
        }
        self::assertSame(0, (int) self::scalar($this->db(), 'SELECT COUNT(*) FROM reports WHERE listing_id = ?', [$listing->id]));

        // Notes are cleaned: no control characters, collapsed spaces, 500 chars.
        $service->report($listing, 'scam', $this->visitor('y'), "  asked\x00 for\x1b[31m\n\n money " . str_repeat('x', 600), $this->actor);
        $note = (string) self::scalar($this->db(), 'SELECT note FROM reports WHERE listing_id = ?', [$listing->id]);
        self::assertStringStartsWith('asked for [31m money x', $note);
        self::assertSame(500, mb_strlen($note));
    }

    public function testReportOverHttp(): void
    {
        $listing = $this->unit($this->caretaker());
        $post = $this->renter($listing);
        $path = '/l/' . $listing->publicId . '/report';

        $first = $post($path, ['reason' => 'taken']);
        self::assertSame(200, $first->status());
        self::assertStringContainsString('our team will check', $first->body());
        self::assertStringContainsString('already reported', $post($path, ['reason' => 'taken'])->body());
        self::assertSame(1, (int) self::scalar($this->db(), 'SELECT COUNT(*) FROM reports WHERE listing_id = ?', [$listing->id]));
        self::assertSame(400, $post($path, ['reason' => 'bogus'])->status());
    }

    private function dispute(Listing $listing): void
    {
        $service = $this->reportService();
        $service->report($listing, 'taken', $this->visitor('d1'), null, $this->actor);
        self::assertSame(ReportService::DISPUTED, $service->report($listing, 'taken', $this->visitor('d2'), null, $this->actor));
    }

    private function reportService(): ReportService
    {
        return new ReportService(
            new ReportRepository($this->db(), $this->lookups($this->db())),
            $this->listings,
            $this->users,
            $this->renewalService(),
            $this->lookups($this->db()),
            $this->audit($this->db(), $this->clock),
            $this->clock,
        );
    }

    private function renewalService(): RenewalService
    {
        return new RenewalService(
            new RenewalRepository($this->db(), $this->lookups($this->db())),
            $this->listings,
            new ReportRepository($this->db(), $this->lookups($this->db())),
            $this->users,
            $this->notifications($this->db(), $this->clock, $this->notifRepo),
            $this->audit($this->db(), $this->clock),
            $this->clock,
            'http://kodihub.test',
        );
    }

    private function router(): RenewalInboundRouter
    {
        return new RenewalInboundRouter($this->renewalService());
    }

    private function inbound(Phone $phone, string $body): int
    {
        $id = $this->notifRepo->insertInbound('sms', $phone->e164(), $body, 'test-' . bin2hex(random_bytes(8)), $this->clock->now(), $this->clock->now());
        self::assertNotNull($id);

        return $id;
    }

    private function trust(int $userId): int
    {
        return (int) self::scalar($this->db(), 'SELECT trust_score FROM users WHERE id = ?', [$userId]);
    }

    private function lastTemplate(string $phone): mixed
    {
        return self::scalar($this->db(), 'SELECT template_code FROM notifications WHERE phone_e164 = ? ORDER BY id DESC LIMIT 1', [$phone]);
    }

    private function openRenewals(Listing $listing): int
    {
        return (int) self::scalar($this->db(), 'SELECT COUNT(*) FROM renewals WHERE listing_id = ? AND answered_at IS NULL', [$listing->id]);
    }

    /** Same seed, same renter within one test; fresh per test run. */
    private function visitor(string $seed): string
    {
        return hash('sha256', $this->salt . '|' . $seed);
    }
}
