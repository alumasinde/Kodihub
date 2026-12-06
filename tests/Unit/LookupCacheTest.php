<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Shared\Lookups\FileLookupCache;
use App\Shared\Lookups\RedisLookupCache;
use PHPUnit\Framework\TestCase;
use Redis;
use Throwable;

final class LookupCacheTest extends TestCase
{
    private const TABLES = [
        'listing_statuses' => [
            ['id' => 3, 'code' => 'active', 'label' => 'Active', 'sort_order' => 30, 'is_active' => true, 'extra' => []],
        ],
    ];

    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/kh-lookups-' . bin2hex(random_bytes(6)) . '/lookups.json';
    }

    protected function tearDown(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }
        if (is_dir(dirname($this->file))) {
            rmdir(dirname($this->file));
        }
    }

    public function testFileRoundTrip(): void
    {
        $cache = new FileLookupCache($this->file);

        self::assertNull($cache->get());
        $cache->put(self::TABLES, 60);
        self::assertSame(self::TABLES, $cache->get());

        $cache->forget();
        self::assertNull($cache->get());
    }

    public function testFileExpires(): void
    {
        $cache = new FileLookupCache($this->file);
        $cache->put(self::TABLES, -1);

        self::assertNull($cache->get());
    }

    public function testFileIgnoresCorruptContent(): void
    {
        $cache = new FileLookupCache($this->file);
        $cache->put(self::TABLES, 60);

        file_put_contents($this->file, '{"expires_at": 9999999999, "tables": ');
        self::assertNull($cache->get());

        file_put_contents($this->file, 'O:8:"stdClass":0:{}');
        self::assertNull($cache->get());
    }

    public function testFileLeavesNoTempFilesBehind(): void
    {
        $cache = new FileLookupCache($this->file);
        $cache->put(self::TABLES, 60);
        $cache->put(self::TABLES, 60);

        self::assertSame(['lookups.json'], array_values(array_diff(scandir(dirname($this->file)) ?: [], ['.', '..'])));
    }

    public function testRedisRoundTrip(): void
    {
        $redis = $this->redisOrSkip();
        $cache = new RedisLookupCache($redis);

        $cache->put(self::TABLES, 60);
        self::assertSame(self::TABLES, $cache->get());
        self::assertGreaterThan(0, $redis->ttl(RedisLookupCache::KEY));

        $cache->forget();
        self::assertNull($cache->get());
    }

    private function redisOrSkip(): Redis
    {
        if (!extension_loaded('redis')) {
            self::markTestSkipped('redis extension not loaded');
        }

        $redis = new Redis();
        try {
            $ok = @$redis->connect(getenv('REDIS_HOST') ?: '127.0.0.1', 6379, 1);
        } catch (Throwable) {
            $ok = false;
        }
        if (!$ok) {
            self::markTestSkipped('no Redis server');
        }

        return $redis;
    }
}
