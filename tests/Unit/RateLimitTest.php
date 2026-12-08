<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Core\Http\FileSessionStore;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Http\Session;
use App\Core\Security\FileRateStore;
use App\Core\Security\Hasher;
use App\Core\Security\RateLimit;
use PHPUnit\Framework\TestCase;

final class RateLimitTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/kh-test-rl-' . bin2hex(random_bytes(4));
    }

    public function testBurstOverLimitThrows429(): void
    {
        $mw = new RateLimit(new FileRateStore($this->dir), new Hasher('k'), [
            'tiny' => [['limit' => 2, 'window' => 60, 'scope' => 'ip']],
        ]);

        $request = new Request('GET', '/', server: ['REMOTE_ADDR' => '10.1.2.3']);
        $calls = 0;
        $next = function () use (&$calls): Response {
            $calls++;

            return Response::text('ok');
        };

        $mw->with('tiny')->handle($request, $next);
        $mw->with('tiny')->handle($request, $next);
        self::assertSame(2, $calls);

        try {
            $mw->with('tiny')->handle($request, $next);
            self::fail('Expected HttpException');
        } catch (\App\Core\Http\HttpException $e) {
            self::assertSame(429, $e->status());
            self::assertSame('60', $e->headers()['Retry-After']);
        }
    }

    /** Regression: "0712…", "+254712…" and "0712 345 678" each had their own SMS budget. */
    public function testOneNumberIsOneBudgetHoweverItIsTyped(): void
    {
        $mw = (new RateLimit(new FileRateStore($this->dir), new Hasher('k'), [
            'sms' => [['limit' => 1, 'window' => 60, 'scope' => 'phone']],
        ]))->with('sms');
        $next = static fn (): Response => Response::text('ok');
        $send = static fn (string $phone): Response => $mw->handle(
            new Request('POST', '/login/code', [], ['phone' => $phone], [], [], ['REMOTE_ADDR' => '10.' . random_int(0, 255) . '.0.1']),
            $next,
        );

        $send('0712345678');
        foreach (['+254712345678', '0712 345 678', '254-712-345-678', ' 712345678'] as $same) {
            try {
                $send($same);
                self::fail("{$same} got its own budget");
            } catch (\App\Core\Http\HttpException $e) {
                self::assertSame(429, $e->status());
            }
        }
        self::assertSame('ok', $send('0722345678')->body(), 'another number is another budget');
    }

    /** Regression: two rules on one scope shared a counter, so each request counted twice. */
    public function testTwoWindowsOnOneScopeCountSeparately(): void
    {
        $mw = (new RateLimit(new FileRateStore($this->dir), new Hasher('k'), [
            'two' => [
                ['limit' => 3, 'window' => 60, 'scope' => 'ip'],
                ['limit' => 10, 'window' => 3600, 'scope' => 'ip'],
            ],
        ]))->with('two');

        $request = new Request('GET', '/', server: ['REMOTE_ADDR' => '10.4.5.6']);
        $calls = 0;
        $next = function () use (&$calls): Response {
            $calls++;

            return Response::text('ok');
        };

        for ($i = 0; $i < 3; $i++) {
            $mw->handle($request, $next);
        }
        self::assertSame(3, $calls, 'the per-minute rule allows exactly its limit');

        $this->expectException(\App\Core\Http\HttpException::class);
        $mw->handle($request, $next);
    }

    public function testPhoneScopeUsesSubmittedField(): void
    {
        $store = new FileRateStore($this->dir);
        $mw = (new RateLimit($store, new Hasher('k'), [
            'send' => [['limit' => 1, 'window' => 60, 'scope' => 'phone']],
        ]))->with('send');

        $calls = 0;
        $next = function () use (&$calls): Response {
            $calls++;

            return Response::text('ok');
        };

        $mw->handle(new Request('POST', '/', body: ['phone' => '+254711111111']), $next);
        // A different phone is a different bucket and still passes.
        $mw->handle(new Request('POST', '/', body: ['phone' => '+254722222222']), $next);
        self::assertSame(2, $calls);

        $this->expectException(\App\Core\Http\HttpException::class);
        $mw->handle(new Request('POST', '/', body: ['phone' => '+254711111111']), $next);
    }

    public function testUserScopeReadsSession(): void
    {
        $store = new FileSessionStore(sys_get_temp_dir() . '/kh-test-sessions');
        $session = new Session($store, 'b' . str_repeat('0', 31), ['user_id' => 42], 3600, true);

        $request = (new Request('GET', '/', server: ['REMOTE_ADDR' => '10.9.9.9']))
            ->withAttribute('session', $session);

        $mw = (new RateLimit(new FileRateStore($this->dir), new Hasher('k'), [
            'up' => [['limit' => 1, 'window' => 60, 'scope' => 'user']],
        ]))->with('up');

        $next = static fn (Request $r): Response => Response::text('ok');
        $mw->handle($request, $next);

        $this->expectException(\App\Core\Http\HttpException::class);
        $mw->handle($request, $next);
    }
}
