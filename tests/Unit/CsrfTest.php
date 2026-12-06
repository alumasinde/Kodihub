<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Core\Http\FileSessionStore;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Http\Session;
use App\Core\Security\Csrf;
use PHPUnit\Framework\TestCase;

final class CsrfTest extends TestCase
{
    private Csrf $csrf;
    private Session $session;

    protected function setUp(): void
    {
        $this->csrf = new Csrf('_token', ['/hooks/']);
        $store = new FileSessionStore(sys_get_temp_dir() . '/kh-test-sessions');
        $this->session = new Session($store, 'a' . str_repeat('0', 31), [], 3600, false);
        $this->session->csrfToken(); // materializes _csrf
    }

    private function passThrough(): callable
    {
        return static fn (Request $r): Response => Response::text('ok');
    }

    public function testGetPassesWithoutToken(): void
    {
        $response = $this->csrf->handle(new Request('GET', '/'), $this->passThrough());

        self::assertSame('ok', $response->body());
    }

    public function testPostWithoutSessionOrTokenFails(): void
    {
        $response = null;
        try {
            $this->csrf->handle(new Request('POST', '/'), $this->passThrough());
        } catch (\App\Core\Http\HttpException $e) {
            $response = $e;
        }

        self::assertNotNull($response);
        self::assertSame(403, $response->status());
    }

    public function testPostWithMatchingTokenPasses(): void
    {
        $request = (new Request('POST', '/my/listings', [], ['_token' => $this->session->csrfToken()]))
            ->withAttribute('session', $this->session);

        $response = $this->csrf->handle($request, $this->passThrough());

        self::assertSame('ok', $response->body());
    }

    public function testPostWithWrongTokenFails(): void
    {
        $request = (new Request('POST', '/my/listings', [], ['_token' => 'wrong']))
            ->withAttribute('session', $this->session);

        try {
            $this->csrf->handle($request, $this->passThrough());
            self::fail('Expected HttpException');
        } catch (\App\Core\Http\HttpException $e) {
            self::assertSame(403, $e->status());
        }
    }

    public function testWebhookPrefixIsSkipped(): void
    {
        $response = $this->csrf->handle(new Request('POST', '/hooks/sms/inbound'), $this->passThrough());

        self::assertSame('ok', $response->body());
    }
}
