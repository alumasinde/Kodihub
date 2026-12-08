<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Shared\Notifications\ButtonPayload;
use App\Shared\Notifications\Http\WhatsAppWebhookController;
use App\Shared\Notifications\InboundWhatsAppService;
use App\Shared\Notifications\Jobs\SendNotificationJob;
use App\Shared\Notifications\NotificationRepository;
use App\Shared\Notifications\NotificationService;
use App\Shared\Notifications\QuietHours;
use App\Shared\Notifications\Recipient;
use App\Shared\Notifications\SendResult;
use App\Shared\Notifications\SmsKeywords;
use App\Shared\Notifications\TemplateRenderer;
use App\Shared\Notifications\TemplateRepository;
use App\Shared\Notifications\WhatsAppFallback;
use App\Shared\Notifications\WhatsAppPreferences;
use App\Shared\Notifications\WhatsAppRouting;
use App\Shared\Notifications\WhatsAppTemplateMessage;
use App\Shared\Support\FrozenClock;
use App\Shared\Support\Phone;
use App\Tests\Fakes\FakeChannel;
use PDO;

/** WhatsApp W1 (design §18): routing, the SMS fallback and the Meta webhook. Rolled back after each test. */
final class WhatsAppDatabaseTest extends DatabaseTestCase
{
    use SharedServices;

    private const APP_URL = 'https://kodihub.test';
    private const SECRET = 'app-secret-for-tests';
    private const PHONE_ID = '1234567890';

    private PDO $pdo;
    private FrozenClock $clock;
    private NotificationRepository $repo;
    private TemplateRepository $templates;
    private WhatsAppPreferences $prefs;
    private WhatsAppFallback $fallback;
    private Phone $phone;
    private int $userId;

    protected function setUp(): void
    {
        $this->pdo = $this->db();
        $this->pdo->beginTransaction();
        $this->clock = new FrozenClock('2026-12-06 07:00:00'); // 10:00 Nairobi
        $this->repo = new NotificationRepository($this->pdo, $this->lookups($this->pdo));
        /** @var array<string, string> $messages */
        $messages = require dirname(__DIR__, 2) . '/config/messages.php';
        $this->templates = new TemplateRepository($this->pdo, $messages);
        $this->prefs = new WhatsAppPreferences($this->pdo, $this->lookups($this->pdo));
        $this->fallback = new WhatsAppFallback($this->repo, $this->policy(), $this->prefs, new QuietHours(21, 7), $this->queue($this->pdo, $this->clock), $this->clock);

        $this->phone = Phone::parse(self::freshPhone());
        $this->pdo->prepare(
            "INSERT INTO users (public_id, first_name, last_name, phone_e164, created_at) VALUES (?, 'Amina', 'Otieno', ?, NOW())"
        )->execute([substr(bin2hex(random_bytes(8)), 0, 12), $this->phone->e164()]);
        $this->userId = (int) $this->pdo->lastInsertId();

        $this->prefs->optIn($this->userId, $this->clock->now());
        $this->approve('renewal_check', 'kodihub_renewal_check');
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    private function approve(string $code, string $name, string $status = 'approved'): void
    {
        $this->templates->syncWhatsApp($code, 'en', $name, 'en', $status, 'KodiHub: is the {{1}} still vacant?', $this->clock->now());
    }

    private function service(int $cap = 5): NotificationService
    {
        return new NotificationService(
            $this->repo,
            new TemplateRenderer($this->templates, ['app.name' => 'KodiHub']),
            $this->policy(),
            new QuietHours(21, 7),
            $this->queue($this->pdo, $this->clock),
            $this->box(),
            $this->clock,
            $cap,
            3,
            null,
            new WhatsAppRouting(
                $this->policy(), $this->templates, $this->prefs, $this->repo, new ButtonPayload('test-key'), self::APP_URL,
                ['en' => 'en', 'sw' => 'sw'], [self::APP_URL],
            ),
        );
    }

    /** @param array<string, string|int> $params */
    private function renewal(?Recipient $to = null, array $params = []): int
    {
        return $this->service()->send(
            $to ?? Recipient::user($this->userId, $this->phone),
            'renewal_check',
            $params + ['unit' => '1BR, Ruaka', 'link' => self::APP_URL . '/r/tok_ABC-123', 'ref' => 42],
        )->notificationId;
    }

    private function job(FakeChannel $whatsapp, FakeChannel $sms, int $maxAttempts = 5): SendNotificationJob
    {
        return new SendNotificationJob(
            $this->repo, $this->policy(), ['sms' => $sms, 'whatsapp' => $whatsapp], $this->box(), $this->clock, $maxAttempts, $this->fallback, 900,
        );
    }

    /** @return array<string, mixed> */
    private function row(int $id): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT n.*, s.code AS status, c.code AS channel FROM notifications n
             JOIN notification_statuses s ON s.id = n.status_id JOIN notification_channels c ON c.id = n.channel_id WHERE n.id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);

        return $row;
    }

    private function channelOf(int $id): string
    {
        return (string) $this->row($id)['channel'];
    }

    private function fallbackOf(int $id): ?int
    {
        $sms = self::scalar($this->pdo, 'SELECT id FROM notifications WHERE fallback_of_id = ?', [$id]);

        return $sms === false ? null : (int) $sms;
    }

    /** Sends the newest job through WhatsApp; returns the provider ref. */
    private function sendByWhatsApp(): string
    {
        $ref = 'wamid.' . bin2hex(random_bytes(8));
        $this->job(new FakeChannel(SendResult::sent($ref)), new FakeChannel(SendResult::sent('x')))->handle($this->lastJob($this->pdo));

        return $ref;
    }

    public function testOptedInCaretakerGetsTheRenewalCheckOnWhatsAppWithASealedSmsCopy(): void
    {
        $id = $this->renewal();

        $row = $this->row($id);
        self::assertSame(['whatsapp', 'queued'], [$row['channel'], $row['status']]);
        self::assertNotNull($row['fallback_body']);
        self::assertStringNotContainsString('1BR', (string) $row['fallback_body'], 'the SMS copy is sealed');
        self::assertStringContainsString('Reply 1 = Yes', $this->box()->open((string) $row['fallback_body']));

        $job = $this->lastJob($this->pdo);
        $whatsapp = new FakeChannel(SendResult::sent('wamid.' . bin2hex(random_bytes(8))));
        $this->job($whatsapp, new FakeChannel(SendResult::sent('x')))->handle($job);

        self::assertCount(1, $whatsapp->sent);
        $template = $whatsapp->sent[0]->whatsapp;
        self::assertInstanceOf(WhatsAppTemplateMessage::class, $template);
        self::assertSame(['kodihub_renewal_check', 'en', ['1BR, Ruaka']], [$template->name, $template->language, $template->params]);
        self::assertSame(['payload', 'payload', 'url'], array_column($template->buttons, 'type'));
        self::assertSame('tok_ABC-123', $template->buttons[2]['value']);
        $payloads = new ButtonPayload('test-key');
        self::assertSame(['kind' => 'r', 'id' => 42, 'answer' => 'v'], $payloads->verify($template->buttons[0]['value'], $this->phone->e164()));
        self::assertSame(['kind' => 'r', 'id' => 42, 'answer' => 't'], $payloads->verify($template->buttons[1]['value'], $this->phone->e164()));
        self::assertNull($payloads->verify($template->buttons[0]['value'], '+254799999999'), 'bound to the phone it was sent to');
        $sent = $this->row($id);
        self::assertSame('sent', $sent['status']);
        self::assertSame('2026-12-06 07:15:00', $sent['fallback_due_at']);
    }

    public function testEverythingElseStaysOnSms(): void
    {
        // A login code is critical: never WhatsApp, even for someone who opted in.
        self::assertSame('sms', $this->channelOf($this->service()->send(Recipient::user($this->userId, $this->phone), 'login_code', ['code' => '1'])->notificationId));
        // A bare phone (no account) has no preference.
        self::assertSame('sms', $this->channelOf($this->renewal(Recipient::phone($this->phone))));
        // A link that is not ours cannot become the button.
        self::assertSame('sms', $this->channelOf($this->renewal(null, ['link' => 'https://evil.example/r/tok'])));

        $this->approve('renewal_check', 'kodihub_renewal_check', 'paused');
        self::assertSame('sms', $this->channelOf($this->renewal()), 'not approved');
        $this->approve('renewal_check', 'some_other_template');
        self::assertSame('sms', $this->channelOf($this->renewal()), 'approved name does not match the config');
        $this->approve('renewal_check', 'kodihub_renewal_check');
        self::assertSame('whatsapp', $this->channelOf($this->renewal()));

        $this->repo->suppress('whatsapp', $this->phone->e164(), 'stop', $this->clock->now());
        self::assertSame('sms', $this->channelOf($this->renewal()), 'opted out of WhatsApp');
    }

    public function testNotOptedInAndUnreachableStayOnSms(): void
    {
        $this->prefs->optOut($this->userId, $this->clock->now());
        self::assertSame('sms', $this->channelOf($this->renewal()));

        $this->prefs->optIn($this->userId, $this->clock->now());
        foreach (range(1, 3) as $_) {
            $this->prefs->recordFailure($this->userId, $this->clock->now());
        }
        self::assertSame('sms', $this->channelOf($this->renewal()), 'three failures in a row: SMS for 30 days');

        $this->clock->advance('+31 days');
        self::assertSame('whatsapp', $this->channelOf($this->renewal()), 'tried again after 30 days');
    }

    public function testPermanentFailureFallsBackToSmsOnceWithTheSameCopy(): void
    {
        $id = $this->renewal();
        $this->job(new FakeChannel(SendResult::failed('WhatsApp 131026: not on WhatsApp')), new FakeChannel(SendResult::sent('x')))
            ->handle($this->lastJob($this->pdo));

        $row = $this->row($id);
        self::assertSame('fell_back', $row['status']);
        self::assertSame('WhatsApp 131026: not on WhatsApp', $row['provider_error']);
        self::assertNull($row['fallback_body']);
        $smsId = $this->fallbackOf($id);
        self::assertNotNull($smsId);
        self::assertSame(['sms', 'queued'], [$this->channelOf($smsId), $this->row($smsId)['status']]);

        $job = $this->lastJob($this->pdo);
        self::assertSame($smsId, $job->int('id'));
        $sms = new FakeChannel(SendResult::sent('ATXid_' . bin2hex(random_bytes(6))));
        $this->job(new FakeChannel(SendResult::sent('x')), $sms)->handle($job);
        self::assertStringContainsString('Is the 1BR, Ruaka still vacant?', $sms->sent[0]->body);

        self::assertNull($this->fallback->fallBack($id, 'again'), 'never twice');
        self::assertNull($this->fallback->fallBack($smsId, 'sms'), 'an SMS never falls back');
    }

    public function testRetryableFailureFallsBackOnlyAfterTheLastAttempt(): void
    {
        $id = $this->renewal();
        $job = $this->lastJob($this->pdo, 2);
        try {
            $this->job(new FakeChannel(SendResult::retryLater('throttled')), new FakeChannel(SendResult::sent('x')), 3)->handle($job);
            self::fail('should retry');
        } catch (\RuntimeException) {
            self::assertSame('queued', $this->row($id)['status']);
        }
        $this->job(new FakeChannel(SendResult::retryLater('throttled')), new FakeChannel(SendResult::sent('x')), 3)->handle($this->lastJob($this->pdo, 3));
        self::assertSame('fell_back', $this->row($id)['status']);
    }

    public function testSweepSendsUndeliveredMessagesBySmsAfterTheirDueTime(): void
    {
        $late = $this->renewal();
        $this->sendByWhatsApp();
        $delivered = $this->renewal();
        $ref = $this->sendByWhatsApp();
        self::assertTrue($this->repo->recordWhatsAppSeen($ref, false, $this->clock->now()));

        $this->clock->advance('+10 minutes');
        self::assertSame(0, $this->fallback->sweep(), 'not due yet');

        $this->clock->advance('+6 minutes');
        self::assertSame(1, $this->fallback->sweep());
        self::assertSame('fell_back', $this->row($late)['status']);
        self::assertNotNull($this->fallbackOf($late));
        self::assertSame('delivered', $this->row($delivered)['status']);
        self::assertNull($this->fallbackOf($delivered));
        self::assertSame(0, $this->fallback->sweep(), 'a second run finds nothing');
    }

    public function testFallbackCountsOnceAgainstTheDailyCap(): void
    {
        $id = $this->renewal();
        $this->job(new FakeChannel(SendResult::failed('WhatsApp 131026: x')), new FakeChannel(SendResult::sent('x')))->handle($this->lastJob($this->pdo));
        self::assertNotNull($this->fallbackOf($id));

        $service = $this->service(cap: 2);
        $to = Recipient::user($this->userId, $this->phone);
        self::assertTrue($service->send($to, 'test')->queued(), 'the WhatsApp row and its SMS count as one');
        self::assertSame('daily_cap', $service->send($to, 'test')->reason);
    }

    private function controller(): WhatsAppWebhookController
    {
        $inbound = new InboundWhatsAppService(
            $this->repo, $this->service(), $this->prefs, new SmsKeywords(), $this->queue($this->pdo, $this->clock), $this->audit($this->pdo, $this->clock), $this->clock,
        );

        return new WhatsAppWebhookController($this->repo, $this->fallback, $this->prefs, $inbound, $this->clock, self::SECRET, str_repeat('v', 32), self::PHONE_ID);
    }

    private static function event(string $ref, string $status, string $phoneId = self::PHONE_ID): string
    {
        $item = ['id' => $ref, 'status' => $status, 'timestamp' => '1765000000', 'recipient_id' => '254700000000'];
        if ($status === 'failed') {
            $item['errors'] = [['code' => 131026, 'title' => "Message undeliverable\n"]];
        }

        return json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => 'waba', 'changes' => [[
            'field' => 'messages',
            'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => $phoneId], 'statuses' => [$item]],
        ]]]]], JSON_THROW_ON_ERROR);
    }

    private static function signed(string $body, ?string $signature = null): Request
    {
        $signature ??= 'sha256=' . hash_hmac('sha256', $body, self::SECRET);

        return new Request('POST', '/hooks/whatsapp', [], [], ['X-Hub-Signature-256' => $signature], [], [], null, [], $body);
    }

    public function testWebhookRecordsDeliveryAndReadAndClearsTheFallback(): void
    {
        $id = $this->renewal();
        $ref = $this->sendByWhatsApp();
        $this->prefs->recordFailure($this->userId, $this->clock->now());

        self::assertSame('{"status":"ok","recorded":1}', $this->controller()->receive(self::signed(self::event($ref, 'delivered')), [])->body());
        $row = $this->row($id);
        self::assertSame('delivered', $row['status']);
        self::assertNull($row['fallback_due_at']);
        self::assertSame(0, (int) self::scalar($this->pdo, 'SELECT whatsapp_failures FROM contact_preferences WHERE user_id = ?', [$this->userId]));

        $this->controller()->receive(self::signed(self::event($ref, 'read')), []);
        self::assertSame('read', $this->row($id)['status']);
        self::assertSame('{"status":"ok","recorded":0}', $this->controller()->receive(self::signed(self::event($ref, 'delivered')), [])->body(), 'never backwards');

        $this->clock->advance('+1 hour');
        self::assertSame(0, $this->fallback->sweep());
    }

    public function testWebhookFailedStatusFallsBackAndOtherNumbersAreIgnored(): void
    {
        $id = $this->renewal();
        $ref = $this->sendByWhatsApp();

        self::assertSame('{"status":"ok","recorded":0}', $this->controller()->receive(self::signed(self::event($ref, 'failed', '999')), [])->body());
        self::assertSame('sent', $this->row($id)['status']);

        $this->controller()->receive(self::signed(self::event($ref, 'failed')), []);
        $row = $this->row($id);
        self::assertSame(['fell_back', 'WhatsApp 131026: Message undeliverable'], [$row['status'], $row['provider_error']]);
        self::assertNotNull($this->fallbackOf($id));
    }

    public function testWebhookRejectsUnsignedOrAlteredBodies(): void
    {
        $body = self::event('wamid.x', 'delivered');
        foreach ([
            [self::signed($body, ''), 403],
            [self::signed($body, 'sha256=' . str_repeat('0', 64)), 403],
            [self::signed($body, 'sha1=' . hash_hmac('sha1', $body, self::SECRET)), 403],
            [new Request('POST', '/hooks/whatsapp', [], [], ['X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', $body, self::SECRET)], [], [], null, [], str_replace('delivered', 'read', $body)), 403],
            [self::signed(''), 400],
            [self::signed('{"object":"page"}'), 400],
        ] as $i => [$request, $status]) {
            try {
                $this->controller()->receive($request, []);
                self::fail("accepted bad webhook #{$i}");
            } catch (HttpException $e) {
                self::assertSame($status, $e->status(), "case #{$i}");
            }
        }
    }

    public function testWebhookVerifyEchoesTheChallengeOnlyForOurToken(): void
    {
        $verify = fn (array $query) => $this->controller()->verify(new Request('GET', '/hooks/whatsapp', $query), []);
        $good = ['hub_mode' => 'subscribe', 'hub_verify_token' => str_repeat('v', 32), 'hub_challenge' => '1158201444'];

        self::assertSame('1158201444', $verify($good)->body());
        foreach ([
            [['hub_verify_token' => 'wrong'] + $good, 403],
            [['hub_mode' => 'unsubscribe'] + $good, 403],
            [['hub_challenge' => '<script>'] + $good, 400],
        ] as [$query, $status]) {
            try {
                $verify($query);
                self::fail('accepted a bad verify request');
            } catch (HttpException $e) {
                self::assertSame($status, $e->status());
            }
        }
    }

    // ---- W2: messages people send us ------------------------------------------------------

    /** @param array<string, mixed> $message */
    private function incoming(array $message): string
    {
        $message += ['from' => ltrim($this->phone->e164(), '+'), 'id' => 'wamid.in-' . bin2hex(random_bytes(6)), 'timestamp' => (string) $this->clock->now()->getTimestamp()];

        return json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => 'waba', 'changes' => [[
            'field' => 'messages',
            'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => self::PHONE_ID], 'messages' => [$message]],
        ]]]]], JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed>|null The newest stored WhatsApp message from $phone. */
    private function lastInbound(?string $phone = null): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT m.id, m.body, m.payload, c.code AS channel FROM inbound_messages m JOIN notification_channels c ON c.id = m.channel_id
             WHERE m.sender = ? ORDER BY m.id DESC LIMIT 1"
        );
        $stmt->execute([$phone ?? $this->phone->e164()]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    private function jobCount(string $name): int
    {
        return (int) self::scalar($this->pdo, 'SELECT COUNT(*) FROM jobs WHERE payload LIKE ?', ['%"' . $name . '"%']);
    }

    public function testWebhookStoresTextTapsAndMediaOnceAndQueuesThem(): void
    {
        $before = $this->jobCount('notification.inbound');
        $text = $this->incoming(['type' => 'text', 'text' => ['body' => "1\u{0007} still here"], 'id' => 'wamid.text-1']);
        self::assertStringContainsString('"recorded":1', $this->controller()->receive(self::signed($text), [])->body());
        self::assertStringContainsString('"recorded":0', $this->controller()->receive(self::signed($text), [])->body(), 'a retry is stored once');
        self::assertSame(['body' => '1  still here', 'payload' => null, 'channel' => 'whatsapp'], array_diff_key((array) $this->lastInbound(), ['id' => 0]));

        $this->controller()->receive(self::signed($this->incoming(['type' => 'button', 'button' => ['text' => 'Still vacant', 'payload' => 'v1.r.9.v.0123456789abcdef']])), []);
        self::assertSame('v1.r.9.v.0123456789abcdef', $this->lastInbound()['payload'] ?? null);

        $this->controller()->receive(self::signed($this->incoming(['type' => 'image', 'image' => ['id' => 'media-1', 'caption' => 'the gate']])), []);
        self::assertSame(['body' => 'the gate', 'payload' => 'media:image'], array_intersect_key((array) $this->lastInbound(), ['body' => 0, 'payload' => 0]));
        self::assertSame($before + 3, $this->jobCount('notification.inbound'));

        // A foreign number is kept for the record and never answered.
        $this->controller()->receive(self::signed($this->incoming(['type' => 'text', 'text' => ['body' => 'hi'], 'from' => '447700900123'])), []);
        self::assertNotNull($this->lastInbound('+447700900123'));
        self::assertSame($before + 3, $this->jobCount('notification.inbound'));
    }

    public function testStopOnWhatsAppStopsWhatsAppOnlyAndAnswersBySms(): void
    {
        $this->pdo->prepare(
            "INSERT INTO consents (user_id, purpose, channel_id, given_at) VALUES (?, 'listing', (SELECT id FROM notification_channels WHERE code = 'whatsapp'), NOW())"
        )->execute([$this->userId]);

        $this->controller()->receive(self::signed($this->incoming(['type' => 'text', 'text' => ['body' => 'Acha']])), []);

        self::assertTrue($this->repo->isSuppressed('whatsapp', $this->phone->e164()));
        self::assertFalse($this->repo->isSuppressed('sms', $this->phone->e164()), 'SMS still works');
        self::assertFalse($this->prefs->wantsWhatsApp($this->userId, $this->clock->now()));
        self::assertSame(0, (int) self::scalar($this->pdo, 'SELECT COUNT(*) FROM consents WHERE user_id = ? AND withdrawn_at IS NULL', [$this->userId]));
        $reply = self::scalar($this->pdo, "SELECT c.code FROM notifications n JOIN notification_channels c ON c.id = n.channel_id WHERE n.template_code = 'whatsapp_stopped' ORDER BY n.id DESC LIMIT 1");
        self::assertSame('sms', $reply);
        $audit = (string) self::scalar($this->pdo, "SELECT changes FROM audit_logs WHERE action = 'notification.whatsapp_opted_out' ORDER BY id DESC LIMIT 1");
        self::assertStringContainsString($this->phone->masked(), $audit);
        self::assertStringNotContainsString($this->phone->e164(), $audit, 'the audit log never holds the full number');

        // A renewal check now goes by SMS; START lifts the block but is not an opt-in.
        self::assertSame('sms', $this->channelOf($this->renewal()));
        $this->controller()->receive(self::signed($this->incoming(['type' => 'text', 'text' => ['body' => 'START']])), []);
        self::assertFalse($this->repo->isSuppressed('whatsapp', $this->phone->e164()));
        self::assertFalse($this->prefs->wantsWhatsApp($this->userId, $this->clock->now()));
    }

    public function testRepliesGoBackOnWhatsAppAsTextWhileTheChatIsOpen(): void
    {
        $stranger = Phone::parse(self::freshPhone());
        self::assertSame('sms', $this->channelOf($this->service()->send(Recipient::phone($stranger), 'help')->notificationId));

        $this->repo->insertInbound('whatsapp', $stranger->e164(), 'hello', 'wamid.' . bin2hex(random_bytes(6)), $this->clock->now(), $this->clock->now());
        $this->clock->advance('+2 hours');
        $id = $this->service()->send(Recipient::phone($stranger), 'help')->notificationId;
        self::assertSame('whatsapp', $this->channelOf($id));
        self::assertNotNull($this->row($id)['fallback_body'], 'the SMS copy waits in case it is not delivered');

        $whatsapp = new FakeChannel(SendResult::sent('wamid.' . bin2hex(random_bytes(6))));
        $this->job($whatsapp, new FakeChannel(SendResult::sent('x')))->handle($this->lastJob($this->pdo));
        self::assertNull($whatsapp->sent[0]->whatsapp, 'plain text, no template');
        self::assertStringContainsString('reply 1 = still vacant', $whatsapp->sent[0]->body);

        // Critical messages never use the chat; after 23 hours it is SMS again.
        self::assertSame('sms', $this->channelOf($this->service()->send(Recipient::phone($stranger), 'login_code', ['code' => '123456'])->notificationId));
        $this->clock->advance('+22 hours');
        self::assertSame('sms', $this->channelOf($this->service()->send(Recipient::phone($stranger), 'help')->notificationId));
    }

    public function testButtonPayloadsAreSignedPerPhoneAndKind(): void
    {
        $payloads = new ButtonPayload('test-key');
        $p = $payloads->make(ButtonPayload::CONSENT, 77, 'y', '+254712345678');
        self::assertMatchesRegularExpression('/^v1\.c\.77\.y\.[0-9a-f]{16}$/', $p);
        self::assertSame(['kind' => 'c', 'id' => 77, 'answer' => 'y'], $payloads->verify($p, '+254712345678'));
        self::assertNull($payloads->verify($p, '+254712345679'), 'copied to another phone');
        self::assertNull($payloads->verify(str_replace('.77.', '.78.', $p), '+254712345678'), 'another target');
        self::assertNull($payloads->verify(str_replace('.y.', '.n.', $p), '+254712345678'), 'another answer');
        self::assertNull((new ButtonPayload('other-key'))->verify($p, '+254712345678'), 'another APP_KEY');
        self::assertNull($payloads->verify('v1.z.1.y.0123456789abcdef', '+254712345678'));
        self::assertNull($payloads->verify(str_repeat('x', 300), '+254712345678'));
    }

    private function routeJob(): \App\Shared\Notifications\Jobs\RouteInboundJob
    {
        $inbound = new InboundWhatsAppService(
            $this->repo, $this->service(), $this->prefs, new SmsKeywords(), $this->queue($this->pdo, $this->clock), $this->audit($this->pdo, $this->clock), $this->clock,
        );

        return new \App\Shared\Notifications\Jobs\RouteInboundJob(
            $this->repo, $this->service(), new SmsKeywords(), [], [new \App\Shared\Notifications\WelcomePayloadRouter($inbound)], new ButtonPayload('test-key'),
        );
    }

    private function lastTemplateTo(Phone $phone): string
    {
        return (string) self::scalar($this->pdo, 'SELECT template_code FROM notifications WHERE phone_e164 = ? ORDER BY id DESC LIMIT 1', [$phone->e164()]);
    }

    public function testTapsAreVerifiedBeforeAnyRouterSeesThem(): void
    {
        $job = $this->routeJob();
        $route = function (string $body, ?string $payload) use ($job): void {
            $id = $this->repo->insertInbound('whatsapp', $this->phone->e164(), $body, 'wamid.' . bin2hex(random_bytes(6)), $this->clock->now(), $this->clock->now(), $payload);
            $job->handle(new \App\Shared\Queue\Job(1, 'high', 'notification.inbound', ['id' => (int) $id], 1, $this->clock->now()));
        };

        $route('', 'media:audio');
        self::assertSame('whatsapp_media', $this->lastTemplateTo($this->phone));

        // A payload signed for another phone is not a tap: just the help text.
        $route('Stop WhatsApp', (new ButtonPayload('test-key'))->make(ButtonPayload::WELCOME, $this->userId, 's', '+254700000001'));
        self::assertSame('help', $this->lastTemplateTo($this->phone));
        self::assertFalse($this->repo->isSuppressed('whatsapp', $this->phone->e164()));

        $route('Stop WhatsApp', (new ButtonPayload('test-key'))->make(ButtonPayload::WELCOME, $this->userId, 's', $this->phone->e164()));
        self::assertSame('whatsapp_stopped', $this->lastTemplateTo($this->phone));
        self::assertTrue($this->repo->isSuppressed('whatsapp', $this->phone->e164()));
    }

    public function testChoosingWhatsAppInTheAccountNeedsAnApprovedWelcome(): void
    {
        $this->prefs->optOut($this->userId, $this->clock->now());
        $settings = new \App\Shared\Notifications\ReminderSettings(
            $this->prefs, $this->repo, $this->service(), $this->templates, $this->audit($this->pdo, $this->clock), $this->clock, true,
        );
        $actor = \App\Shared\Audit\AuditActor::system('test');

        self::assertSame('whatsapp-unavailable', $settings->choose($this->userId, 'PUBLICID', $this->phone, 'whatsapp', $actor));
        self::assertSame('sms', $settings->status($this->userId)['channel']);

        $this->approve('whatsapp_welcome', 'kodihub_welcome');
        $this->repo->suppress('whatsapp', $this->phone->e164(), 'stop', $this->clock->now()); // an old STOP
        self::assertSame('whatsapp-on', $settings->choose($this->userId, 'PUBLICID', $this->phone, 'whatsapp', $actor));
        self::assertSame(['channel' => 'whatsapp', 'unreachable' => false], $settings->status($this->userId));
        self::assertFalse($this->repo->isSuppressed('whatsapp', $this->phone->e164()), 'choosing again outranks the old STOP');
        $welcome = self::scalar($this->pdo, "SELECT c.code FROM notifications n JOIN notification_channels c ON c.id = n.channel_id WHERE n.template_code = 'whatsapp_welcome' ORDER BY n.id DESC LIMIT 1");
        self::assertSame('whatsapp', $welcome);

        self::assertSame('sms-on', $settings->choose($this->userId, 'PUBLICID', $this->phone, 'sms', $actor));
        self::assertSame('sms', $settings->status($this->userId)['channel']);
        self::assertSame('whatsapp-unavailable', (new \App\Shared\Notifications\ReminderSettings(
            $this->prefs, $this->repo, $this->service(), $this->templates, $this->audit($this->pdo, $this->clock), $this->clock, false,
        ))->choose($this->userId, 'PUBLICID', $this->phone, 'whatsapp', $actor), 'WhatsApp off');
    }
}
