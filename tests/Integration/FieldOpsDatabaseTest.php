<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Modules\Accounts\User;
use App\Modules\Accounts\UserRepository;
use App\Modules\Buildings\BuildingData;
use App\Modules\Buildings\BuildingRepository;
use App\Modules\FieldOps\FieldInboundRouter;
use App\Modules\FieldOps\Onboarding;
use App\Modules\FieldOps\OnboardingRepository;
use App\Modules\FieldOps\OnboardingService;
use App\Modules\Listings\ListingData;
use App\Modules\Listings\ListingRepository;
use App\Modules\Listings\ListingService;
use App\Modules\Moderation\DuplicateGuard;
use App\Modules\Moderation\ModerationRepository;
use App\Modules\Seo\AreaRepository;
use App\Shared\Audit\AuditActor;
use App\Shared\Notifications\NotificationRepository;
use App\Shared\Storage\Uploads\UploadRepository;
use App\Shared\Support\FrozenClock;
use App\Shared\Support\Geo\SpatialSql;
use App\Shared\Support\Phone;
use App\Shared\Support\PublicId;

/** FieldOps (M12): agent onboards caretaker + building + unit, consent YES puts it live. */
final class FieldOpsDatabaseTest extends DatabaseTestCase
{
    use SharedServices;

    private FrozenClock $clock;
    private UserRepository $users;
    private BuildingRepository $buildings;
    private ListingRepository $listings;
    private OnboardingRepository $onboardings;
    private NotificationRepository $notifRepo;

    /** @var list<int> */
    private array $onboardingIds = [];
    /** @var list<int> */
    private array $listingIds = [];
    /** @var list<int> */
    private array $buildingIds = [];
    /** @var list<string> */
    private array $usedPhones = [];

    protected function setUp(): void
    {
        $this->clock = new FrozenClock('2026-12-08 09:00:00');
        $db = $this->db();
        $this->users = new UserRepository($db, $this->lookups($db));
        $this->buildings = new BuildingRepository($db, SpatialSql::detect($db));
        $this->listings = new ListingRepository($db, SpatialSql::detect($db), $this->lookups($db));
        $this->onboardings = new OnboardingRepository($db);
        $this->notifRepo = new NotificationRepository($db, $this->lookups($db));
    }

    protected function tearDown(): void
    {
        if ($this->onboardingIds !== []) {
            $ids = implode(',', $this->onboardingIds);
            $this->db()->exec("DELETE FROM field_onboardings WHERE id IN ({$ids})");
        }
        foreach ($this->usedPhones as $phone) {
            $this->db()->prepare(
                'DELETE c FROM consents c JOIN users u ON u.id = c.user_id WHERE u.phone_e164 = :p'
            )->execute(['p' => $phone]);
            $this->db()->prepare('DELETE FROM notifications WHERE phone_e164 = :p')->execute(['p' => $phone]);
            $this->db()->prepare('DELETE FROM inbound_messages WHERE sender = :p')->execute(['p' => $phone]);
        }
        if ($this->listingIds !== []) {
            $ids = implode(',', $this->listingIds);
            $this->db()->exec("DELETE FROM listing_photos WHERE listing_id IN ({$ids})");
            $this->db()->exec("DELETE FROM listings WHERE id IN ({$ids})");
        }
        if ($this->buildingIds !== []) {
            $ids = implode(',', $this->buildingIds);
            $this->db()->exec("DELETE FROM buildings WHERE id IN ({$ids})");
        }
        foreach ($this->usedPhones as $phone) {
            $this->db()->prepare(
                'DELETE ur FROM user_roles ur JOIN users u ON u.id = ur.user_id WHERE u.phone_e164 = :p'
            )->execute(['p' => $phone]);
            $this->db()->prepare('DELETE FROM users WHERE phone_e164 = :p')->execute(['p' => $phone]);
        }
    }

    public function testConsentYesPutsListingLive(): void
    {
        $agent = $this->agent();
        $caretakerPhone = self::freshPhone();
        $this->usedPhones[] = $caretakerPhone;

        $service = $this->service();
        $result = $service->onboard(
            $agent,
            $this->buildingData(),
            $this->unitData(),
            'Jane',
            'Doe',
            Phone::parse($caretakerPhone),
            new AuditActor($agent->id, null, 'test'),
        );

        $onboarding = $result['onboarding'];
        $listing = $result['listing'];
        // addRole() lands after the user row loads — refetch for the role check.
        $caretaker = $this->users->find($result['caretaker']->id);
        self::assertNotNull($caretaker);
        $this->onboardingIds[] = $onboarding->id;
        $this->listingIds[] = $listing->id;
        $this->buildingIds[] = $onboarding->buildingId;

        // A caretaker account exists with the role; the listing waits for consent.
        self::assertSame(Onboarding::AWAITING, $onboarding->status);
        self::assertSame($caretakerPhone, $caretaker->phone->e164());
        self::assertTrue($caretaker->hasRole('caretaker'));
        self::assertFalse($listing->isLive($this->clock->now()));
        self::assertSame('pending_review', $listing->statusCode);

        // The consent SMS was queued for the caretaker's number.
        $queued = self::scalar($this->db(), 'SELECT template_code FROM notifications WHERE phone_e164 = ? ORDER BY id DESC LIMIT 1', [$caretakerPhone]);
        self::assertSame('consent', $queued);

        // A YES reply records consent and puts the listing live, field verified.
        $inboundId = $this->inbound($caretakerPhone, 'YES');
        $handled = $this->router()->route($inboundId, Phone::parse($caretakerPhone), 'YES');
        self::assertTrue($handled);

        $after = $this->onboardings->find($onboarding->id);
        self::assertNotNull($after);
        self::assertSame(Onboarding::CONSENTED, $after->status);
        self::assertNotNull($after->consentId);
        self::assertSame($inboundId, $after->inboundMessageId);

        $consent = self::scalar($this->db(), 'SELECT purpose FROM consents WHERE id = ?', [$after->consentId]);
        self::assertSame('listing', $consent);

        $live = $this->listings->findByPublicId($listing->publicId);
        self::assertNotNull($live);
        self::assertTrue($live->isLive($this->clock->now()));
        self::assertNotNull($live->fieldVerifiedAt);
    }

    public function testConsentNoDeclinesAndKeepsPending(): void
    {
        $agent = $this->agent();
        $caretakerPhone = self::freshPhone();
        $this->usedPhones[] = $caretakerPhone;

        $result = $this->service()->onboard(
            $agent, $this->buildingData(), $this->unitData(),
            'John', 'Kamau', Phone::parse($caretakerPhone),
            new AuditActor($agent->id, null, 'test'),
        );
        $this->onboardingIds[] = $result['onboarding']->id;
        $this->listingIds[] = $result['listing']->id;
        $this->buildingIds[] = $result['onboarding']->buildingId;

        $inboundId = $this->inbound($caretakerPhone, 'NO');
        self::assertTrue($this->router()->route($inboundId, Phone::parse($caretakerPhone), 'NO'));

        $after = $this->onboardings->find($result['onboarding']->id);
        self::assertSame(Onboarding::DECLINED, $after?->status);

        $still = $this->listings->findByPublicId($result['listing']->publicId);
        self::assertNotNull($still);
        self::assertFalse($still->isLive($this->clock->now()));
    }

    public function testWhatsAppYesButtonConsentsToThatOnboardingOnly(): void
    {
        $agent = $this->agent();
        $caretakerPhone = self::freshPhone();
        $this->usedPhones[] = $caretakerPhone;
        $result = $this->service()->onboard(
            $agent, $this->buildingData(), $this->unitData(),
            'Faith', 'Njeri', Phone::parse($caretakerPhone),
            new AuditActor($agent->id, null, 'test'),
        );
        $onboarding = $result['onboarding'];
        $this->onboardingIds[] = $onboarding->id;
        $this->listingIds[] = $result['listing']->id;
        $this->buildingIds[] = $onboarding->buildingId;

        $stranger = self::freshPhone();
        $this->usedPhones[] = $stranger;
        self::assertFalse($this->router()->routePayload($this->inbound($stranger, 'Yes'), Phone::parse($stranger), $onboarding->id, 'y'));
        self::assertSame(Onboarding::AWAITING, $this->onboardings->find($onboarding->id)?->status);

        $tap = $this->notifRepo->insertInbound('whatsapp', $caretakerPhone, 'Yes', 'wamid.' . bin2hex(random_bytes(8)), $this->clock->now(), $this->clock->now(), 'v1.c.tap');
        self::assertNotNull($tap);
        self::assertTrue($this->router()->routePayload($tap, Phone::parse($caretakerPhone), $onboarding->id, 'y'));
        $after = $this->onboardings->find($onboarding->id);
        self::assertNotNull($after);
        self::assertSame(Onboarding::CONSENTED, $after->status);
        self::assertNotNull($after->consentId);
        self::assertSame('whatsapp', self::scalar(
            $this->db(), 'SELECT nc.code FROM consents c JOIN notification_channels nc ON nc.id = c.channel_id WHERE c.id = ?', [$after->consentId],
        ), 'the consent records where the answer came from');
        self::assertNotNull(self::scalar($this->db(), 'SELECT went_live_at FROM listings WHERE id = ?', [$result['listing']->id]));

        // A late "No" tap on an answered ask changes nothing.
        self::assertTrue($this->router()->routePayload($this->inbound($caretakerPhone, 'No'), Phone::parse($caretakerPhone), $onboarding->id, 'n'));
        self::assertSame(Onboarding::CONSENTED, $this->onboardings->find($onboarding->id)?->status);
    }

    public function testUnrelatedYesIsNotOurs(): void
    {
        // Nobody asked this number anything — the router passes it on.
        $phone = self::freshPhone();
        self::assertFalse($this->router()->route($this->inbound($phone, 'YES'), Phone::parse($phone), 'YES'));
        self::assertFalse($this->router()->route(1, Phone::parse($phone), 'HELLO'));
    }

    private function agent(): User
    {
        $phone = self::freshPhone();
        $this->usedPhones[] = $phone;
        $agent = $this->users->create(
            (new PublicId($this->clock))->generate(),
            'Field',
            'Agent',
            Phone::parse($phone),
            null,
            $this->clock->now(),
        );
        $this->users->addRole($agent->id, 'field_agent');

        return $this->users->find($agent->id) ?? $agent;
    }

    private function buildingData(): BuildingData
    {
        return BuildingData::fromInput([
            'name' => 'Field Court',
            'lat' => '-1.2009',
            'lng' => '36.7820',
            'area' => 'ruaka',
        ], $this->lookups($this->db()), new AreaRepository($this->db()));
    }

    private function unitData(): ListingData
    {
        return ListingData::fromInput([
            'category' => '1br',
            'rent' => '20000',
            'deposit_months' => '1',
            'agent_fee' => '0',
            'viewing_fee' => '0',
        ], $this->lookups($this->db()));
    }

    private function service(): OnboardingService
    {
        return new OnboardingService(
            $this->users,
            $this->buildings,
            $this->listings,
            new ListingService(
                $this->listings,
                new UploadRepository($this->db(), $this->lookups($this->db())),
                new DuplicateGuard(new ModerationRepository($this->db())),
                $this->lookups($this->db()),
                new PublicId($this->clock),
                $this->audit($this->db(), $this->clock),
                $this->clock,
            ),
            $this->onboardings,
            $this->lookups($this->db()),
            $this->notifications($this->db(), $this->clock, $this->notifRepo),
            new PublicId($this->clock),
            $this->audit($this->db(), $this->clock),
            $this->clock,
        );
    }

    private function router(): FieldInboundRouter
    {
        return new FieldInboundRouter(
            $this->onboardings,
            $this->listings,
            $this->lookups($this->db()),
            $this->audit($this->db(), $this->clock),
            $this->clock,
            $this->db(),
        );
    }

    private function inbound(string $phone, string $body): int
    {
        $id = $this->notifRepo->insertInbound('sms', $phone, $body, 'test-' . bin2hex(random_bytes(8)), $this->clock->now(), $this->clock->now());
        self::assertNotNull($id);

        return $id;
    }
}
