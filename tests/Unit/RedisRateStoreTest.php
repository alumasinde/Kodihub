<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Core\Security\RedisRateStore;
use PHPUnit\Framework\TestCase;
use Redis;
use Throwable;

/** Runs only when the redis extension and a live server are available (CI always, local if up). */
final class RedisRateStoreTest extends TestCase
{
    private Redis $redis;

    protected function setUp(): void
    {
        if (!extension_loaded('redis')) {
            $this->markTestSkipped('redis extension not loaded');
        }

        $redis = new Redis();
        try {
            $ok = @$redis->connect(getenv('REDIS_HOST') ?: '127.0.0.1', 6379, 1);
        } catch (Throwable) {
            $ok = false;
        }

        if (!$ok) {
            $this->markTestSkipped('no Redis server on ' . (getenv('REDIS_HOST') ?: '127.0.0.1'));
        }

        $this->redis = $redis;
    }

    public function testSlidingWindowCounts(): void
    {
        $store = new RedisRateStore($this->redis);
        $key = 'rl:test:' . bin2hex(random_bytes(6));

        self::assertSame(1, $store->hit($key, 60));
        self::assertSame(2, $store->hit($key, 60));
        self::assertSame(3, $store->hit($key, 60));
    }

    public function testOldHitsExpireFromWindow(): void
    {
        $store = new RedisRateStore($this->redis);
        $key = 'rl:test:' . bin2hex(random_bytes(6));

        // Seed two hits scored 5 seconds in the past, then one now.
        $old = (string) (microtime(true) - 5);
        $this->redis->zAdd($key, (float) $old, 'a');
        $this->redis->zAdd($key, (float) $old, 'b');

        // Window of 3s: the two old hits fall outside, only the new one counts.
        self::assertSame(1, $store->hit($key, 3));
    }
}
