<?php

declare(strict_types=1);

namespace App\Shared\Lookups;

use JsonException;
use Redis;

/** Redis cache shared by every app server: one flush reaches them all. The production driver. */
final class RedisLookupCache implements LookupCache
{
    public const KEY = 'lookups:v1';

    public function __construct(private readonly Redis $redis)
    {
    }

    public function get(): ?array
    {
        $raw = $this->redis->get(self::KEY);
        if (!is_string($raw) || $raw === '') {
            return null;
        }

        try {
            $tables = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        /** @var array<string, list<array<string, mixed>>>|null $tables */
        return is_array($tables) ? $tables : null;
    }

    public function put(array $tables, int $ttlSeconds): void
    {
        $this->redis->setEx(self::KEY, max(1, $ttlSeconds), json_encode($tables, JSON_THROW_ON_ERROR));
    }

    public function forget(): void
    {
        $this->redis->del(self::KEY);
    }
}
