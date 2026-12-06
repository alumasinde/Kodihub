<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Shared\Http\HttpClientError;
use App\Shared\Http\HttpResponse;
use App\Shared\Notifications\Channels\SmsChannel;
use App\Shared\Notifications\Gateways\AfricasTalkingGateway;
use App\Shared\Notifications\Gateways\LogGateway;
use App\Shared\Notifications\Message;
use App\Shared\Support\FrozenClock;
use App\Tests\Fakes\FakeHttpClient;
use PHPUnit\Framework\TestCase;

final class SmsGatewaysTest extends TestCase
{
    private static function at(int $status, string $body): FakeHttpClient
    {
        return new FakeHttpClient(new HttpResponse($status, $body));
    }

    private static function recipient(int $code, string $status, string $id = 'ATXid_1', string $cost = 'KES 0.8000'): string
    {
        return json_encode(['SMSMessageData' => [
            'Message' => 'Sent to 1/1',
            'Recipients' => [['statusCode' => $code, 'number' => '+254712345678', 'status' => $status, 'cost' => $cost, 'messageId' => $id]],
        ]], JSON_THROW_ON_ERROR);
    }

    public function testAcceptedMessageKeepsIdAndCost(): void
    {
        $http = self::at(201, self::recipient(101, 'Success'));
        $result = (new AfricasTalkingGateway($http, 'kodihub', 'key-123', 'KODIHUB'))->send('+254712345678', 'Hi');

        self::assertTrue($result->accepted);
        self::assertSame('ATXid_1', $result->providerRef);
        self::assertSame('0.8000', $result->cost);

        $sent = $http->sent[0];
        self::assertSame('https://api.africastalking.com/version1/messaging', $sent['url']);
        self::assertSame(['username' => 'kodihub', 'to' => '+254712345678', 'message' => 'Hi', 'from' => 'KODIHUB'], $sent['form']);
        self::assertSame('key-123', $sent['headers']['apiKey']);
    }

    public function testSandboxUsernameUsesSandboxHost(): void
    {
        $http = self::at(201, self::recipient(100, 'Processed'));
        (new AfricasTalkingGateway($http, 'sandbox', 'k'))->send('+254712345678', 'Hi');

        self::assertSame('https://api.sandbox.africastalking.com/version1/messaging', $http->sent[0]['url']);
        self::assertArrayNotHasKey('from', $http->sent[0]['form']);
    }

    public function testPermanentAndRetryableFailures(): void
    {
        $permanent = (new AfricasTalkingGateway(self::at(201, self::recipient(403, 'InvalidPhoneNumber')), 'u', 'k'))->send('+254712345678', 'x');
        self::assertFalse($permanent->accepted);
        self::assertFalse($permanent->retryable);

        $balance = (new AfricasTalkingGateway(self::at(201, self::recipient(405, 'InsufficientBalance')), 'u', 'k'))->send('+254712345678', 'x');
        self::assertTrue($balance->retryable);

        $server = (new AfricasTalkingGateway(self::at(503, 'down'), 'u', 'k'))->send('+254712345678', 'x');
        self::assertTrue($server->retryable);

        $network = (new AfricasTalkingGateway(new FakeHttpClient(new HttpClientError('timeout')), 'u', 'k'))->send('+254712345678', 'x');
        self::assertTrue($network->retryable);

        $refused = (new AfricasTalkingGateway(self::at(400, '{"SMSMessageData":{"Message":"InvalidSenderId","Recipients":[]}}'), 'u', 'k'))->send('+254712345678', 'x');
        self::assertFalse($refused->retryable);
        self::assertStringContainsString('InvalidSenderId', (string) $refused->error);
    }

    public function testUnconfiguredGatewayNeverCalls(): void
    {
        $http = self::at(201, '');
        $result = (new AfricasTalkingGateway($http, '', ''))->send('+254712345678', 'x');

        self::assertTrue($result->retryable);
        self::assertSame([], $http->sent);
    }

    public function testOddCostIsNotStored(): void
    {
        $result = (new AfricasTalkingGateway(self::at(201, self::recipient(101, 'Success', 'id', 'USD 0.01')), 'u', 'k'))->send('+254712345678', 'x');

        self::assertNull($result->cost);
    }

    public function testLogGatewayAppendsOneLinePerMessage(): void
    {
        $file = sys_get_temp_dir() . '/kh-notify-' . bin2hex(random_bytes(4)) . '/notifications.log';
        $gateway = new LogGateway($file, new FrozenClock('2026-12-06 09:00:00'));

        $result = $gateway->send('+254712345678', "Line one\nline two");
        $gateway->send('+254700000001', 'Second');

        $lines = file($file, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines);
        self::assertCount(2, $lines);
        self::assertStringStartsWith('2026-12-06T09:00:00Z sms +254712345678 ' . $result->providerRef . ' | Line one ⏎ line two', $lines[0]);

        unlink($file);
        rmdir(dirname($file));
    }

    public function testSmsChannelRefusesNonKenyanNumbers(): void
    {
        $http = self::at(201, self::recipient(101, 'Success'));
        $channel = new SmsChannel(new AfricasTalkingGateway($http, 'u', 'k'));

        self::assertFalse($channel->send(new Message(1, 'sms', '+447700900123', 'x'))->accepted);
        self::assertSame([], $http->sent);
        self::assertTrue($channel->send(new Message(2, 'sms', '0712345678', 'x'))->accepted);
        self::assertSame('+254712345678', $http->lastForm()['to'] ?? null);
    }
}
