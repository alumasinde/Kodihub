<?php

declare(strict_types=1);

namespace App\Core\Security;

use Redis;

/** Sliding-window store on a Redis sorted set: the production driver. */
final class RedisRateStore implements RateStore
{
    public function __construct(private readonly Redis $redis)
    {
    }

    public function hit(string $key, int $windowSeconds): int
    {
        $now = microtime(true);
        $edge = $now - $windowSeconds;
        // The member gets a random suffix so hits inside one microsecond still count.
        $member = $now . ':' . bin2hex(random_bytes(4));

        $this->redis->zRemRangeByScore($key, '0', (string) $edge);
        $this->redis->zAdd($key, $now, $member);
        $count = $this->redis->zCard($key);
        $this->redis->expire($key, $windowSeconds + 60);

        return is_int($count) ? $count : 1;
    }
}
