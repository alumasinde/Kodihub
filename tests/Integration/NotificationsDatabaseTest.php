<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Shared\Notifications\Http\SmsWebhookController;
use App\Shared\Notifications\Http\WebhookGuard;
use App\Shared\Notifications\InboundRouter;
use App\Shared\Notifications\InboundSmsService;
use App\Shared\Notifications\Jobs\RouteInboundJob;
use App\Shared\Notifications\Jobs\SendNotificationJob;
use App\Shared\Notifications\NotificationRepository;
use App\Shared\Notifications\Recipient;
use App\Shared\Notifications\SendResult;
use App\Shared\Notifications\SmsKeywords;
use App\Shared\Support\FrozenClock;
use App\Shared\Support\Phone;
use App\Tests\Fakes\FakeChannel;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/** Every test runs inside a transaction that is rolled back. */
final class NotificationsDatabaseTest extends DatabaseTestCase
{
    use SharedServices;

    private PDO $pdo;
    private FrozenClock $clock;
    private NotificationRepository $repo;
    private Phone $phone;

    protected function setUp(): void
    {
        $this->pdo = $this->db();
        $this->pdo->beginTransaction();
        // 10:00 in Nairobi: outside quiet hours.
        $this->clock = new FrozenClock('2026-12-06 07:00:00');
        $this->repo = new NotificationRepository($this->pdo, $this->lookups($this->pdo));
        $this->phone = Phone::parse(self::freshPhone());
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    /** @return array<string, mixed> */
    private function row(int $id): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT n.*, s.code AS status FROM notifications n JOIN notification_statuses s ON s.id = n.status_id WHERE n.id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);

        return $row;
    }

    private function jobCount(): int
    {
        return (int) self::scalar($this->pdo, 'SELECT COUNT(*) FROM jobs');
    }

    private function sendJob(FakeChannel $channel, int $maxAttempts = 5): SendNotificationJob
    {
        return new SendNotificationJob($this->repo, $this->policy(), ['sms' => $channel], $this->box(), $this->clock, $maxAttempts);
    }

    public function testSendWritesARowAndQueuesASealedJob(): void
    {
        $outcome = $this->notifications($this->pdo, $this->clock, $this->repo)
            ->send(Recipient::phone($this->phone), 'login_code', ['code' => '482913']);

        self::assertTrue($outcome->queued());
        $row = $this->row($outcome->notificationId);
        self::assertSame('queued', $row['status']);
        self::assertSame('login_code', $row['template_code']);
        self::assertSame($this->phone->e164(), $row['phone_e164']);

        $job = $this->lastJob($this->pdo);
        self::assertSame('notification.send', $job->name);
        self::assertSame('high', $job->queue);
        $raw = (string) self::scalar($this->pdo, 'SELECT payload FROM jobs WHERE id = ?', [$job->id]);
        self::assertStringNotContainsString('482913', $raw, 'the login code is never stored in plain text');
        self::assertSame('KodiHub: your login code is 482913. It expires in 5 minutes.', $this->box()->open($job->string('body')));
    }

    public function testQuietHoursDelayAllButCriticalMessages(): void
    {
        $this->clock->set('2026-12-06 19:30:00'); // 22:30 Nairobi
        $service = $this->notifications($this->pdo, $this->clock, $this->repo);

        $later = $service->send(Recipient::phone($this->phone), 'test');
        self::assertSame(8 * 3600 + 1800, $later->delaySeconds);
        $available = (string) self::scalar($this->pdo, 'SELECT available_at FROM jobs ORDER BY id DESC LIMIT 1');
        self::assertSame('2026-12-07 04:00:00', $available, '07:00 Nairobi');

        self::assertSame(0, $service->send(Recipient::phone($this->phone), 'login_code', ['code' => '1'])->delaySeconds);
    }

    public function testOptedOutRecipientsAreSuppressedExceptForCriticalMessages(): void
    {
        $this->repo->suppress('sms', $this->phone->e164(), 'stop', $this->clock->now());
        $service = $this->notifications($this->pdo, $this->clock, $this->repo);
        $jobs = $this->jobCount();

        $outcome = $service->send(Recipient::phone($this->phone), 'renewal_check', ['unit' => '1BR', 'link' => 'https://x.test/r/1']);
        self::assertSame(['suppressed', 'opted_out'], [$outcome->status, $outcome->reason]);
        self::assertSame('suppressed', $this->row($outcome->notificationId)['status']);
        self::assertSame($jobs, $this->jobCount(), 'nothing queued');

        self::assertTrue($service->send(Recipient::phone($this->phone), 'login_code', ['code' => '1'])->queued());
    }

    public function testDailyCapCountsOnlyNonCriticalMessages(): void
    {
        $service = $this->notifications($this->pdo, $this->clock, $this->repo, cap: 3);
        $to = Recipient::phone($this->phone);

        $service->send($to, 'login_code', ['code' => '1']);
        foreach (range(1, 3) as $_) {
            self::assertTrue($service->send($to, 'test')->queued());
        }
        $fourth = $service->send($to, 'test');
        self::assertSame('daily_cap', $fourth->reason);
        self::assertTrue($service->send($to, 'login_code', ['code' => '2'])->queued());

        $this->clock->advance('+24 hours');
        self::assertTrue($service->send($to, 'test')->queued(), 'the window slides');
    }

    public function testUnknownTemplateAndMissingParamsAreRefused(): void
    {
        $service = $this->notifications($this->pdo, $this->clock, $this->repo);

        try {
            $service->send(Recipient::phone($this->phone), 'marketing_blast');
            self::fail('unknown template sent');
        } catch (InvalidArgumentException) {
        }

        $this->expectExceptionMessage('needs {code}');
        $service->send(Recipient::phone($this->phone), 'login_code');
    }

    public function testDatabaseTemplateOverridesConfigCopy(): void
    {
        $channel = $this->lookups($this->pdo)->id('notification_channels', 'sms');
        $this->pdo->prepare(
            "INSERT INTO notification_templates (code, channel_id, locale, body, created_at) VALUES ('test', ?, 'sw', 'Ujumbe wa majaribio kutoka {app.name}.', NOW())"
        )->execute([$channel]);

        $this->notifications($this->pdo, $this->clock, $this->repo)->send(Recipient::phone($this->phone), 'test', [], 'sw');

        self::assertSame('Ujumbe wa majaribio kutoka KodiHub.', $this->box()->open($this->lastJob($this->pdo)->string('body')));
    }

    public function testJobSendsOnceAndRecordsTheProviderRef(): void
    {
        $id = $this->notifications($this->pdo, $this->clock, $this->repo)->send(Recipient::phone($this->phone), 'test')->notificationId;
        $job = $this->lastJob($this->pdo);
        $channel = new FakeChannel(SendResult::sent('ATXid_' . bin2hex(random_bytes(6)), '0.8000'));

        $this->sendJob($channel)->handle($job);
        $this->sendJob($channel)->handle($job);

        self::assertCount(1, $channel->sent, 'a re-run never sends twice');
        self::assertSame('KodiHub: test message. Delivery works.', $channel->sent[0]->body);
        $row = $this->row($id);
        self::assertSame(['sent', '0.8000'], [$row['status'], $row['cost']]);
        self::assertNotNull($row['sent_at']);
    }

    public function testRetryableFailureThrowsUntilTheLastAttempt(): void
    {
        $id = $this->notifications($this->pdo, $this->clock, $this->repo)->send(Recipient::phone($this->phone), 'test')->notificationId;
        $channel = new FakeChannel(SendResult::retryLater('405 InsufficientBalance'));

        try {
            $this->sendJob($channel, 3)->handle($this->lastJob($this->pdo, 2));
            self::fail('should ask the worker to retry');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('InsufficientBalance', $e->getMessage());
        }
        self::assertSame('queued', $this->row($id)['status']);

        $this->sendJob($channel, 3)->handle($this->lastJob($this->pdo, 3));
        self::assertSame(['failed', '405 InsufficientBalance'], [$this->row($id)['status'], $this->row($id)['failed_reason']]);
    }

    public function testPermanentFailureClosesTheRow(): void
    {
        $id = $this->notifications($this->pdo, $this->clock, $this->repo)->send(Recipient::phone($this->phone), 'test')->notificationId;

        $this->sendJob(new FakeChannel(SendResult::failed('403 InvalidPhoneNumber')))->handle($this->lastJob($this->pdo));

        self::assertSame('failed', $this->row($id)['status']);
    }

    public function testStaleLoginCodeIsDroppedNotSent(): void
    {
        $id = $this->notifications($this->pdo, $this->clock, $this->repo)->send(Recipient::phone($this->phone), 'login_code', ['code' => '1'])->notificationId;
        $this->clock->advance('+301 seconds');
        $channel = new FakeChannel(SendResult::sent('x'));

        $this->sendJob($channel)->handle($this->lastJob($this->pdo));

        self::assertSame([], $channel->sent);
        self::assertSame('failed', $this->row($id)['status']);
    }

    public function testStopWhileWaitingSuppressesTheQueuedMessage(): void
    {
        $id = $this->notifications($this->pdo, $this->clock, $this->repo)->send(Recipient::phone($this->phone), 'test')->notificationId;
        $this->repo->suppress('sms', $this->phone->e164(), 'stop', $this->clock->now());
        $channel = new FakeChannel(SendResult::sent('x'));

        $this->sendJob($channel)->handle($this->lastJob($this->pdo));

        self::assertSame([], $channel->sent);
        self::assertSame(['suppressed', 'opted_out'], [$this->row($id)['status'], $this->row($id)['failed_reason']]);
    }

    public function testDeliveryReportsMoveForwardOnly(): void
    {
        $id = $this->notifications($this->pdo, $this->clock, $this->repo)->send(Recipient::phone($this->phone), 'test')->notificationId;
        $ref = 'ATXid_' . bin2hex(random_bytes(6));
        $this->sendJob(new FakeChannel(SendResult::sent($ref)))->handle($this->lastJob($this->pdo));

        self::assertTrue($this->repo->recordDelivery($ref, true, null, $this->clock->now()));
        self::assertFalse($this->repo->recordDelivery($ref, false, 'late failure', $this->clock->now()), 'delivered stays delivered');
        self::assertFalse($this->repo->recordDelivery('ATXid_unknown', true, null, $this->clock->now()));
        self::assertSame('delivered', $this->row($id)['status']);
    }

    private function inbound(): InboundSmsService
    {
        return new InboundSmsService(
            $this->repo,
            $this->notifications($this->pdo, $this->clock, $this->repo),
            new SmsKeywords('KODI'),
            $this->queue($this->pdo, $this->clock),
            $this->audit($this->pdo, $this->clock),
            $this->clock,
        );
    }

    private function sms(string $text, ?string $ref = null): \App\Shared\Notifications\InboundSms
    {
        return new \App\Shared\Notifications\InboundSms($ref ?? 'ATXid_' . bin2hex(random_bytes(8)), $this->phone->e164(), $text, $this->clock->now());
    }

    public function testInboundIsStoredOnceAndQueuedForRouting(): void
    {
        $sms = $this->sms('KODI 1');

        self::assertTrue($this->inbound()->receive($sms));
        self::assertFalse($this->inbound()->receive($sms), 'provider retry');

        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM inbound_messages WHERE provider_ref = ?');
        $stmt->execute([$sms->providerRef]);
        self::assertSame(1, (int) $stmt->fetchColumn());
        self::assertSame('notification.inbound', $this->lastJob($this->pdo)->name);
    }

    public function testStopOptsOutWithdrawsConsentAndConfirms(): void
    {
        $this->pdo->prepare(
            "INSERT INTO users (public_id, first_name, last_name, phone_e164, created_at) VALUES (?, 'Amina', 'Otieno', ?, NOW())"
        )->execute([strtoupper(bin2hex(random_bytes(13))), $this->phone->e164()]);
        $userId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO consents (user_id, purpose, channel_id, given_at) VALUES (?, 'caretaker', ?, NOW())")
            ->execute([$userId, $this->lookups($this->pdo)->id('notification_channels', 'sms')]);

        $this->inbound()->receive($this->sms('stop'));

        self::assertTrue($this->repo->isSuppressed('sms', $this->phone->e164()));
        self::assertNotNull(self::scalar($this->pdo, 'SELECT withdrawn_at FROM consents WHERE user_id = ?', [$userId]));
        self::assertSame('KodiHub: you are opted out. Reply START to opt back in.', $this->box()->open($this->lastJob($this->pdo)->string('body')));
        $audit = self::scalar($this->pdo, "SELECT changes FROM audit_logs WHERE action = 'notification.opted_out' ORDER BY id DESC LIMIT 1");
        self::assertIsString($audit);
        self::assertStringNotContainsString($this->phone->e164(), $audit, 'phone is masked in the audit log');

        $this->inbound()->receive($this->sms('Kodi start'));
        self::assertFalse($this->repo->isSuppressed('sms', $this->phone->e164()));
    }

    public function testUnclaimedReplyGetsHelpAndClaimedOneDoesNot(): void
    {
        $this->inbound()->receive($this->sms('KODI 1'));
        $routeJob = $this->lastJob($this->pdo);
        $notifications = $this->notifications($this->pdo, $this->clock, $this->repo);

        $claimed = new class implements InboundRouter {
            public ?string $text = null;

            public function route(int $inboundId, Phone $from, string $text): bool
            {
                $this->text = $text;

                return true;
            }
        };
        (new RouteInboundJob($this->repo, $notifications, new SmsKeywords('KODI'), [$claimed]))->handle($routeJob);
        self::assertSame('1', $claimed->text, 'routers see the reply without the keyword');
        self::assertSame($routeJob->id, $this->lastJob($this->pdo)->id, 'no reply queued');

        (new RouteInboundJob($this->repo, $notifications, new SmsKeywords('KODI'), []))->handle($routeJob);
        self::assertStringContainsString('reply 1 = still vacant', $this->box()->open($this->lastJob($this->pdo)->string('body')));
    }

    public function testWebhookControllerStoresAndRejects(): void
    {
        $controller = new SmsWebhookController(
            new WebhookGuard(['127.0.0.1'], 'hook-secret', 'production'),
            $this->inbound(),
            $this->repo,
            $this->clock,
        );
        $ref = 'ATXid_' . bin2hex(random_bytes(8));
        $request = static fn (array $body, array $query = ['secret' => 'hook-secret'], string $ip = '127.0.0.1'): Request
            => new Request('POST', '/hooks/sms/inbound', $query, $body, [], [], ['REMOTE_ADDR' => $ip]);

        $ok = $controller->inbound($request(['id' => $ref, 'from' => $this->phone->e164(), 'text' => "KODI 2\x07", 'date' => '2026-12-06 06:59:00']), []);
        self::assertSame('{"status":"stored"}', $ok->body());
        self::assertSame('{"status":"duplicate"}', $controller->inbound($request(['id' => $ref, 'from' => $this->phone->e164(), 'text' => 'x']), [])->body());

        $stmt = $this->pdo->prepare('SELECT body, received_at FROM inbound_messages WHERE provider_ref = ?');
        $stmt->execute([$ref]);
        self::assertSame(['body' => 'KODI 2', 'received_at' => '2026-12-06 06:59:00'], $stmt->fetch(PDO::FETCH_ASSOC));

        foreach ([
            [$request(['from' => '+254700000000', 'text' => 'x']), 400],
            [$request(['id' => 'a', 'from' => 'b'], ['secret' => 'nope']), 403],
            [$request(['id' => 'a', 'from' => 'b'], ['secret' => 'hook-secret'], '10.0.0.9'), 403],
        ] as [$bad, $status]) {
            try {
                $controller->inbound($bad, []);
                self::fail('accepted a bad webhook');
            } catch (HttpException $e) {
                self::assertSame($status, $e->status());
            }
        }
    }
}
