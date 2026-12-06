<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Security\SecurityHeaders;
use PHPUnit\Framework\TestCase;

final class SecurityHeadersTest extends TestCase
{
    private function apply(SecurityHeaders $mw, Request $request): Response
    {
        return $mw->handle($request, static fn (Request $r): Response => Response::text('ok'));
    }

    public function testHeadersAndCspNonce(): void
    {
        $request = new Request('GET', '/');
        $response = $this->apply(new SecurityHeaders(false, 'tile.openstreetmap.org'), $request);

        $csp = $response->headers()['Content-Security-Policy'] ?? '';

        self::assertStringContainsString("default-src 'self'", $csp);
        self::assertStringContainsString("frame-ancestors 'none'", $csp);
        self::assertStringContainsString('tile.openstreetmap.org', $csp);
        self::assertMatchesRegularExpression('/script-src \'self\' \'nonce-[A-Za-z0-9+\/=]{24}\'/', $csp);

        $nonce = $request->attribute('csp_nonce');
        self::assertIsString($nonce);
        self::assertStringContainsString($nonce, $csp);

        self::assertSame('nosniff', $response->headers()['X-Content-Type-Options']);
        self::assertSame('strict-origin-when-cross-origin', $response->headers()['Referrer-Policy']);
        self::assertSame('geolocation=(self), camera=(self)', $response->headers()['Permissions-Policy']);
        self::assertArrayNotHasKey('Strict-Transport-Security', $response->headers());
    }

    public function testHstsOnlyWhenHttps(): void
    {
        $response = $this->apply(new SecurityHeaders(true, ''), new Request('GET', '/'));

        self::assertSame(
            'max-age=31536000; includeSubDomains',
            $response->headers()['Strict-Transport-Security'],
        );
    }
}
