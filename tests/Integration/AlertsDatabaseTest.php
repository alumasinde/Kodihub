<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Modules\Alerts\AlertCriteria;
use App\Modules\Alerts\AlertCriteriaFactory;
use App\Modules\Alerts\AlertMatcher;
use App\Modules\Alerts\AlertRepository;
use App\Modules\Alerts\AlertsInboundRouter;
use App\Modules\Alerts\AlertService;
use App\Modules\Alerts\AlertSubscriber;
use App\Modules\Listings\ListingRepository;
use App\Modules\Seo\AreaRepository;
use App\Modules\Seo\LandmarkRepository;
use App\Shared\Audit\AuditActor;
use App\Shared\Notifications\NotificationRepository;
use App\Shared\Notifications\SmsKeywords;
use App\Shared\Storage\LocalStorage;
use App\Shared\Support\FrozenClock;
use App\Shared\Support\Geo\GeoPoint;
use App\Shared\Support\Geo\SpatialSql;
use App\Shared\Support\Phone;
use PDO;

/** Renter alerts (design §16), end to end on the real schema; everything is rolled back. */
final class AlertsDatabaseTest extends DatabaseTestCase
{
    use SharedServices;

    private const APP_URL = 'https://kodihub.test';

    private PDO $pdo;
    private FrozenClock $clock;
    private SpatialSql $spatial;
    private NotificationRepository $notifRepo;
    private AlertRepository $repo;
    private AlertService $service;
    private AlertMatcher $matcher;
    private AlertsInboundRouter $router;
    private AlertCriteriaFactory $criteria;
    private ListingRepository $listings;
    private GeoPoint $centre;
    private string $areaSlug;

    protected function setUp(): void
    {
        $this->pdo = $this->db();
        $stmt = $this->pdo->prepare(
            'SELECT slug, centre_lat, centre_lng FROM areas WHERE is_active = 1 AND centre_lat IS NOT NULL AND radius_m >= 1000 ORDER BY id LIMIT 1'
        );
        $stmt->execute();
        $area = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($area)) {
            self::markTestSkipped('No seeded area with a centre (run php bin/console areas:seed).');
        }
        $this->areaSlug = (string) $area['slug'];
        $this->centre = new GeoPoint((float) $area['centre_lat'], (float) $area['centre_lng']);

        $this->pdo->beginTransaction();
        $this->clock = new FrozenClock('2026-12-08 07:00:00'); // 10:00 Nairobi: outside quiet hours
        $this->spatial = SpatialSql::detect($this->pdo);
        $lookups = $this->lookups($this->pdo);
        $this->notifRepo = new NotificationRepository($this->pdo, $lookups);
        $notifications = $this->notifications($this->pdo, $this->clock, $this->notifRepo);
        $this->repo = new AlertRepository($this->pdo, $this->spatial, $lookups);
        $this->service = new AlertService($this->repo, $notifications, $this->notifRepo, $this->audit($this->pdo, $this->clock), $this->clock, self::APP_URL, 'test-app-key');
        $this->listings = new ListingRepository($this->pdo, $this->spatial, $lookups);
        $this->matcher = new AlertMatcher($this->repo, $this->service, $this->listings, $notifications, new LocalStorage(sys_get_temp_dir()), $this->clock, self::APP_URL);
        $this->router = new AlertsInboundRouter($this->service);
        $this->criteria = new AlertCriteriaFactory($lookups, new AreaRepository($this->pdo), new LandmarkRepository($this->pdo, $this->spatial));
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    // ---- helpers -------------------------------------------------------------------------

    /** @param array<string, string> $input */
    private function signUp(Phone $phone, array $input = []): void
    {
        $criteria = $this->criteria->fromInput($input + ['area' => $this->areaSlug, 'kind' => 'house']);
        $this->service->subscribe('Achieng', 'Odhiambo', $phone, 'sms', $criteria, AuditActor::system('test'));
    }

    private function reply(Phone $phone, string $text): bool
    {
        $id = $this->notifRepo->insertInbound('sms', $phone->e164(), $text, 'test-' . bin2hex(random_bytes(8)), $this->clock->now(), $this->clock->now());
        self::assertNotNull($id);

        return $this->router->route($id, $phone, (new SmsKeywords())->normalise($text));
    }

    /**
     * A confirmed alert for a fresh phone; the clock then moves on so later listings count.
     *
     * @param array<string, string> $input
     */
    private function subscribed(array $input = []): Phone
    {
        $phone = Phone::parse(self::freshPhone());
        $this->signUp($phone, $input);
        self::assertTrue($this->reply($phone, 'yes'));
        $this->clock->advance('+1 minute');

        return $phone;
    }

    /** A unit that goes live now (field-verified, the YES path). Returns the listing id. */
    private function goLive(GeoPoint $at, string $category = '1br', int $rent = 15000, bool $live = true): int
    {
        $this->pdo->prepare(
            'INSERT INTO buildings (public_id, name, location, area_id, created_at)
             VALUES (:pid, :name, ' . $this->spatial->geometryFromText(':loc') . ', (SELECT id FROM areas WHERE slug = :area), :now)'
        )->execute([
            'pid' => strtoupper(bin2hex(random_bytes(13))),
            'name' => 'Alert Court',
            'loc' => $this->spatial->pointWkt($at),
            'area' => $this->areaSlug,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);
        $buildingId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            "INSERT INTO listings (public_id, building_id, category_id, status_id, rent, created_at)
             VALUES (:pid, :building, (SELECT id FROM property_categories WHERE code = :category),
                     (SELECT id FROM listing_statuses WHERE code = 'pending_review'), :rent, :now)"
        )->execute([
            'pid' => strtoupper(bin2hex(random_bytes(13))),
            'building' => $buildingId,
            'category' => $category,
            'rent' => $rent,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);
        $id = (int) $this->pdo->lastInsertId();
        if ($live) {
            $this->listings->activateFieldVerified($id, $this->clock->now());
        }

        return $id;
    }

    private function sent(Phone $phone, string $code): int
    {
        return (int) self::scalar($this->pdo, 'SELECT COUNT(*) FROM notifications WHERE phone_e164 = ? AND template_code = ?', [$phone->e164(), $code]);
    }

    private function wentLive(int $listingId): ?string
    {
        $v = self::scalar($this->pdo, 'SELECT went_live_at FROM listings WHERE id = ?', [$listingId]);

        return $v === false || $v === null ? null : (string) $v;
    }

    private function near(float $metresNorth): GeoPoint
    {
        return new GeoPoint($this->centre->lat + $metresNorth / 111_320, $this->centre->lng);
    }

    // ---- tests ---------------------------------------------------------------------------

    public function testSignUpAsksForYesAndYesConfirmsWithAPhoneOnlyConsent(): void
    {
        $phone = Phone::parse(self::freshPhone());
        $this->signUp($phone, ['category' => '1br', 'max_move_in' => '40,000']);

        self::assertSame(1, $this->sent($phone, 'alert_confirm'));
        $subscriber = $this->repo->subscriberByPhone($phone->e164());
        self::assertInstanceOf(AlertSubscriber::class, $subscriber);
        self::assertNull($subscriber->consentId, 'no consent before YES');
        self::assertSame([], $this->repo->alertsFor($subscriber->id), 'pending alerts are not listed');

        self::assertTrue($this->reply($phone, 'Yes please'));
        $subscriber = $this->repo->subscriberByPhone($phone->e164());
        self::assertInstanceOf(AlertSubscriber::class, $subscriber);
        $stmt = $this->pdo->prepare('SELECT user_id, phone_e164, purpose, withdrawn_at FROM consents WHERE id = ?');
        $stmt->execute([$subscriber->consentId]);
        $consent = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertSame(['user_id' => null, 'phone_e164' => $phone->e164(), 'purpose' => 'alerts', 'withdrawn_at' => null], $consent);
        self::assertSame(1, $this->sent($phone, 'alert_on'));

        $alerts = $this->repo->alertsFor($subscriber->id);
        self::assertCount(1, $alerts);
        self::assertStringStartsWith('1 Bedroom in ', $alerts[0]->label);
        self::assertStringEndsWith('under KSh 40,000 move-in', $alerts[0]->label);
        self::assertSame('on', $alerts[0]->state($this->clock->now()));

        // The manage link from alert_on opens this subscriber, and only with the exact token.
        $token = $this->service->token($subscriber);
        self::assertSame($subscriber->id, $this->service->subscriberForToken($token)?->id);
        self::assertNull($this->service->subscriberForToken(strrev($token)));
        self::assertNull($this->service->subscriberForToken('short'));
        self::assertSame(hash('sha256', $token), $subscriber->tokenHash, 'only the hash is stored');

        // A second YES is not an alert reply any more.
        self::assertFalse($this->reply($phone, 'YES'));
    }

    public function testAUnitGoingLiveInTheBoxAlertsOnceAndNothingElseDoes(): void
    {
        $phone = $this->subscribed(['max_move_in' => '50000']);

        $match = $this->goLive($this->near(200), '1br', 15000);         // move-in 30,000
        $this->goLive($this->near(200), '1br', 40000);                    // move-in 80,000: over budget
        $this->goLive($this->near(200), 'shop', 10000);                   // a shop: wrong kind
        $this->goLive($this->near(60_000), '1br', 15000);                 // 60 km away
        $this->clock->advance('+1 minute');

        self::assertSame(['matched' => 1, 'sent' => 1], $this->matcher->run());
        self::assertSame(1, $this->sent($phone, 'alert_match'));
        self::assertSame(1, (int) self::scalar($this->pdo, 'SELECT COUNT(*) FROM alert_deliveries WHERE listing_id = ?', [$match]));

        $this->clock->advance('+5 minutes');
        self::assertSame(['matched' => 0, 'sent' => 0], $this->matcher->run(), 'never twice');
    }

    public function testOnlyListingsThatWentLiveAfterTheYesCount(): void
    {
        $this->goLive($this->near(100));
        $this->clock->advance('+1 minute');
        $phone = $this->subscribed();

        self::assertSame(0, $this->matcher->run()['sent'], 'old stock is on the page they signed up from');
        self::assertSame(0, $this->sent($phone, 'alert_match'));
    }

    public function testAWeeklyConfirmationKeepsWentLiveButALapsedUnitComingBackMovesIt(): void
    {
        $id = $this->goLive($this->near(100));
        $first = $this->wentLive($id);
        self::assertSame($this->clock->now()->format('Y-m-d H:i:s'), $first);

        $this->clock->advance('+6 days');
        $this->listings->markVerified($id, $this->clock->now());
        self::assertSame($first, $this->wentLive($id), 'still live: a renewal is not news');

        $this->clock->advance('+8 days'); // lapsed: off the map
        $this->listings->markVerified($id, $this->clock->now());
        self::assertSame($this->clock->now()->format('Y-m-d H:i:s'), $this->wentLive($id), 'back on the map');

        $pending = $this->goLive($this->near(100), live: false);
        self::assertNull($this->wentLive($pending));
        $anyUser = (int) self::scalar($this->pdo, 'SELECT MIN(id) FROM users');
        $this->listings->setStatus($pending, 'taken', $anyUser, $this->clock->now());
        self::assertNull($this->wentLive($pending), 'only going active counts');
    }

    public function testSeveralMatchesGoInOneMessageAndTwoADayIsTheMost(): void
    {
        $phone = $this->subscribed();
        $this->goLive($this->near(100));
        $this->goLive($this->near(300));
        $this->clock->advance('+1 minute');
        self::assertSame(['matched' => 2, 'sent' => 1], $this->matcher->run());
        self::assertSame(1, $this->sent($phone, 'alert_matches'));

        $this->goLive($this->near(400));
        $this->clock->advance('+5 minutes');
        self::assertSame(1, $this->matcher->run()['sent']);
        self::assertSame(1, $this->sent($phone, 'alert_match'));

        $waiting = $this->goLive($this->near(500));
        $this->clock->advance('+5 minutes');
        self::assertSame(0, $this->matcher->run()['sent'], 'two alert messages a day at most');
        self::assertSame(0, (int) self::scalar($this->pdo, 'SELECT COUNT(*) FROM alert_deliveries WHERE listing_id = ?', [$waiting]), 'it waits, not dropped');
    }

    public function testStopEndsAlertsAndStartDoesNotRestartThem(): void
    {
        $phone = $this->subscribed();
        // What InboundSmsService does on STOP.
        $this->notifRepo->suppress('sms', $phone->e164(), 'stop', $this->clock->now());
        $this->notifRepo->withdrawConsents($phone->e164(), 'sms', $this->clock->now());

        $this->goLive($this->near(100));
        $this->clock->advance('+1 minute');
        self::assertSame(0, $this->matcher->run()['matched']);

        $this->notifRepo->unsuppress('sms', $phone->e164()); // START
        $this->clock->advance('+1 minute');
        self::assertSame(0, $this->matcher->run()['matched'], 'START lifts the block; alerts need a new YES');

        // And the web cannot undo a STOP either.
        $subscriber = $this->repo->subscriberByPhone($phone->e164());
        self::assertInstanceOf(AlertSubscriber::class, $subscriber);
        $alert = $this->repo->alertsFor($subscriber->id)[0];
        self::assertTrue($this->service->change($subscriber, $alert->id, 'pause', AuditActor::system('test')));
        self::assertFalse($this->service->change($subscriber, $alert->id, 'resume', AuditActor::system('test')));
    }

    public function testSignUpGuardsAgainstSmsBombing(): void
    {
        $phone = Phone::parse(self::freshPhone());
        $this->signUp($phone);
        $this->clock->advance('+3 minutes');
        $this->signUp($phone, ['kind' => 'shop']);
        self::assertSame(1, $this->sent($phone, 'alert_confirm'), 'a repeat within 10 minutes updates the ask, sends nothing');
        $subscriber = $this->repo->subscriberByPhone($phone->e164());
        self::assertInstanceOf(AlertSubscriber::class, $subscriber);
        self::assertStringStartsWith('Shops', (string) $this->repo->pendingAlert($subscriber->id, $this->clock->now()->modify('-1 hour'))?->label);

        $this->clock->advance('+20 minutes');
        $this->signUp($phone);
        $this->clock->advance('+20 minutes');
        $this->signUp($phone);
        self::assertSame(3, $this->sent($phone, 'alert_confirm'));
        $this->clock->advance('+20 minutes');
        $this->signUp($phone);
        self::assertSame(3, $this->sent($phone, 'alert_confirm'), 'three unanswered asks: no more');

        $stopped = Phone::parse(self::freshPhone());
        $this->notifRepo->suppress('sms', $stopped->e164(), 'stop', $this->clock->now());
        $this->signUp($stopped);
        self::assertSame(0, $this->sent($stopped, 'alert_confirm'), 'a number that said STOP is never asked from the web');
    }

    public function testAFourthAlertIsRefusedAndExpiryEndsAnAlertWithOneMessage(): void
    {
        $phone = $this->subscribed();
        foreach (['shop', 'house', 'shop'] as $i => $kind) {
            $this->clock->advance('+11 minutes');
            $this->signUp($phone, ['kind' => $kind]);
            self::assertTrue($this->reply($phone, 'YES'));
        }
        self::assertSame(3, $this->sent($phone, 'alert_on'));
        self::assertSame(1, $this->sent($phone, 'alert_full'));

        $this->clock->advance('+61 days');
        self::assertSame(3, $this->service->expire(100));
        self::assertGreaterThanOrEqual(1, $this->sent($phone, 'alert_ended'));
        self::assertSame(0, $this->service->expire(100));
    }

    public function testCriteriaAreCheckedServerSide(): void
    {
        foreach ([
            [['kind' => 'castle'], 'Choose a type of place.'],
            [['max_move_in' => '-5'], 'Enter the most you can pay'],
            [['area' => '', 'bbox' => '1,2,3'], 'Choose an area'],
            [['area' => '', 'bbox' => '-0.1,51.4,0.1,51.6'], 'Nairobi and Kiambu only'],
            [['area' => 'no-such-area'], 'not available'],
        ] as [$input, $message]) {
            try {
                $this->criteria->fromInput($input + ['area' => $this->areaSlug, 'kind' => 'house']);
                self::fail('accepted ' . json_encode($input));
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
        // A whole-region box is cut down to the map API's limit.
        $wide = $this->criteria->fromInput(['bbox' => '36.0,-2.0,38.0,0.0', 'kind' => 'house']);
        self::assertLessThanOrEqual(1.0001, $wide->box->north - $wide->box->south);
        self::assertSame('Houses in your map area', $wide->label);
        self::assertSame('1 Bedroom near X under KSh 1,000 move-in', AlertCriteria::label('1 Bedroom', 'near X', 1000));
        self::assertSame('07•• ••• 678', AlertSubscriber::mask('+254712345678'));
    }
}
