<?php

declare(strict_types=1);

namespace App\Tests\Smoke;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Kernel;
use PHPUnit\Framework\TestCase;

final class BootTest extends TestCase
{
    private Kernel $kernel;

    protected function setUp(): void
    {
        $_ENV['APP_URL'] = 'http://kodihub.co.ke';
        putenv('APP_URL=http://kodihub.co.ke');

        $this->kernel = new Kernel(dirname(__DIR__, 2));
        $this->kernel->boot();
    }

    private function get(string $path, string $method = 'GET'): Response
    {
        return $this->kernel->handle(new Request($method, $path));
    }

    public function testWhatsAppWebhookIsNotFoundWhileTheChannelIsOff(): void
    {
        // WHATSAPP_GATEWAY defaults to off: the hook must not exist, and a POST is not a CSRF error.
        self::assertSame(404, $this->get('/hooks/whatsapp?hub_mode=subscribe')->status());
        self::assertSame(404, $this->get('/hooks/whatsapp', 'POST')->status());
    }

    public function testHealthEndpoint(): void
    {
        $response = $this->get('/health');

        self::assertSame(200, $response->status());
        self::assertStringContainsString('"status":"ok"', $response->body());
    }

    public function testHomeRendersTwigWithAppGlobal(): void
    {
        $response = $this->get('/');

        self::assertSame(200, $response->status());
        self::assertStringContainsString('KodiHub', $response->body());
    }

    /** htmx strips <script> from boosted swaps, so pins must ride in an attribute. */
    public function testMapPagesCarryPinsInADataAttribute(): void
    {
        foreach (['/', '/map'] as $path) {
            $body = $this->get($path)->body();

            self::assertMatchesRegularExpression('#<div id="pins-data" hidden data-pins="\[[^"]*\]"></div>#', $body, $path);
            self::assertStringNotContainsString('<script type="application/json"', $body, $path);
        }
    }

    public function testUnknownPathIs404(): void
    {
        self::assertSame(404, $this->get('/no-such-page')->status());
    }

    public function testWrongMethodIs405WithAllow(): void
    {
        $response = $this->get('/health', 'OPTIONS');

        self::assertSame(405, $response->status());
        self::assertSame('GET', $response->headers()['Allow'] ?? '');
    }

    public function testPostWithoutCsrfTokenIs403(): void
    {
        self::assertSame(403, $this->get('/', 'POST')->status());
    }

    public function testSecurityHeadersArePresent(): void
    {
        $headers = $this->get('/')->headers();

        self::assertArrayHasKey('Content-Security-Policy', $headers);
        self::assertStringContainsString("script-src 'self' 'nonce-", $headers['Content-Security-Policy']);
        self::assertSame('nosniff', $headers['X-Content-Type-Options']);
        self::assertSame('DENY', $headers['X-Frame-Options']);
        self::assertArrayNotHasKey('Strict-Transport-Security', $headers); // local is plain http
    }
}
