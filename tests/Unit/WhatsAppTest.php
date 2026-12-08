<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Shared\Http\HttpClientError;
use App\Shared\Http\HttpResponse;
use App\Shared\Notifications\Gateways\MetaWhatsAppGateway;
use App\Shared\Notifications\WhatsAppConfig;
use App\Shared\Notifications\WhatsAppTemplateMessage;
use App\Tests\Fakes\FakeHttpClient;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class WhatsAppTest extends TestCase
{
    private static function gateway(FakeHttpClient $http): MetaWhatsAppGateway
    {
        return new MetaWhatsAppGateway($http, '1234567890', '9876543210', 'tok-secret', 'v23.0');
    }

    private static function message(): WhatsAppTemplateMessage
    {
        return new WhatsAppTemplateMessage('kodihub_renewal_check', 'en', ['1BR, Ruaka'], [['type' => 'url', 'value' => 'abc_DEF-123']]);
    }

    public function testSendBuildsATemplateMessageWithBodyParamsAndUrlButton(): void
    {
        $http = new FakeHttpClient(new HttpResponse(200, '{"messages":[{"id":"wamid.ABC"}]}'));
        $result = self::gateway($http)->send('+254712345678', self::message());

        self::assertTrue($result->accepted);
        self::assertSame('wamid.ABC', $result->providerRef);
        self::assertSame('https://graph.facebook.com/v23.0/1234567890/messages', $http->sent[0]['url']);
        self::assertSame('Bearer tok-secret', $http->sent[0]['headers']['Authorization']);
        self::assertSame([
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => '254712345678',
            'type' => 'template',
            'template' => [
                'name' => 'kodihub_renewal_check',
                'language' => ['code' => 'en'],
                'components' => [
                    ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => '1BR, Ruaka']]],
                    ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => 'abc_DEF-123']]],
                ],
            ],
        ], $http->json[0]);
        self::assertStringNotContainsString('tok-secret', (string) json_encode($http->json[0]), 'the token is only in the header');
    }

    public function testPermanentErrorsFailAndOthersRetry(): void
    {
        $error = static fn (int $code): FakeHttpClient => new FakeHttpClient(new HttpResponse(400, json_encode(['error' => ['code' => $code, 'message' => 'm']], JSON_THROW_ON_ERROR)));

        $notOnWhatsApp = self::gateway($error(131026))->send('+254712345678', self::message());
        self::assertFalse($notOnWhatsApp->accepted);
        self::assertFalse($notOnWhatsApp->retryable);
        self::assertStringContainsString('131026', (string) $notOnWhatsApp->error);

        self::assertFalse(self::gateway($error(132015))->send('+254712345678', self::message())->retryable, 'paused template');
        self::assertTrue(self::gateway($error(130429))->send('+254712345678', self::message())->retryable, 'throttled');
        self::assertTrue(self::gateway(new FakeHttpClient(new HttpResponse(503, 'down')))->send('+254712345678', self::message())->retryable);
        self::assertTrue(self::gateway(new FakeHttpClient(new HttpClientError('timeout')))->send('+254712345678', self::message())->retryable);
        self::assertTrue(self::gateway(new FakeHttpClient(new HttpResponse(200, '{}')))->send('+254712345678', self::message())->retryable, 'no message id');
    }

    public function testTemplatesFollowMetaPagingOnly(): void
    {
        $pages = [
            json_encode(['data' => [
                ['name' => 'kodihub_renewal_check', 'language' => 'en', 'status' => 'APPROVED', 'components' => [['type' => 'BODY', 'text' => 'Is the {{1}} still vacant?']]],
                ['bad' => 'row'],
            ], 'paging' => ['next' => 'https://graph.facebook.com/v23.0/9876543210/message_templates?after=x']], JSON_THROW_ON_ERROR),
            json_encode(['data' => [['name' => 'kodihub_dispute_check', 'language' => 'sw', 'status' => 'PAUSED']],
                'paging' => ['next' => 'https://evil.example/steal']], JSON_THROW_ON_ERROR),
        ];
        $http = new FakeHttpClient(static function () use (&$pages): HttpResponse {
            return new HttpResponse(200, (string) array_shift($pages));
        });

        $templates = self::gateway($http)->templates();

        self::assertSame([
            ['name' => 'kodihub_renewal_check', 'language' => 'en', 'status' => 'approved', 'body' => 'Is the {{1}} still vacant?'],
            ['name' => 'kodihub_dispute_check', 'language' => 'sw', 'status' => 'paused', 'body' => ''],
        ], $templates);
        self::assertCount(2, $http->sent, 'a next link to another host is not followed');
    }

    public function testTemplateMessageRefusesUnsafeValues(): void
    {
        self::assertSame('1BR Ruaka line', WhatsAppTemplateMessage::cleanParam("1BR\nRuaka\t  line\x07"));
        self::assertSame(60, mb_strlen(WhatsAppTemplateMessage::cleanParam(str_repeat('a', 200))));

        $round = WhatsAppTemplateMessage::fromArray(self::message()->toArray());
        self::assertSame(self::message()->toArray(), $round->toArray());

        foreach ([
            ['Bad Name', 'en', [], []],
            ['ok', 'english', [], []],
            ['ok', 'en', [], [['type' => 'url', 'value' => '../../evil']]],
            ['ok', 'en', [], [['type' => 'url', 'value' => 'a b']]],
            ['ok', 'en', [], [['type' => 'payload', 'value' => 'v1.r.1.v.<script>']]],
            ['ok', 'en', [], [['type' => 'call', 'value' => '0712345678']]],
        ] as [$name, $language, $params, $buttons]) {
            try {
                new WhatsAppTemplateMessage($name, $language, $params, $buttons);
                self::fail("accepted {$name}/{$language}/" . json_encode($buttons));
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testConfigValidation(): void
    {
        $meta = [
            'gateway' => 'meta', 'phone_number_id' => '1234567890', 'waba_id' => '9876543210', 'token' => 't',
            'app_secret' => 's', 'verify_token' => str_repeat('v', 32), 'graph_version' => 'v23.0',
        ];
        (new WhatsAppConfig($meta, 'production'))->validate();
        (new WhatsAppConfig(['gateway' => 'off'], 'production'))->validate();
        (new WhatsAppConfig(['gateway' => 'log'], 'local'))->validate();
        self::assertFalse((new WhatsAppConfig([], 'production'))->enabled());

        foreach ([
            [['gateway' => 'twilio'], 'local'],
            [['gateway' => 'log'], 'production'],
            [['token' => ''] + $meta, 'production'],
            [['verify_token' => 'short'] + $meta, 'production'],
            [['phone_number_id' => '123/../me'] + $meta, 'production'],
            [['graph_version' => 'latest'] + $meta, 'production'],
        ] as [$settings, $env]) {
            try {
                (new WhatsAppConfig($settings, $env))->validate();
                self::fail('accepted ' . json_encode($settings));
            } catch (RuntimeException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
