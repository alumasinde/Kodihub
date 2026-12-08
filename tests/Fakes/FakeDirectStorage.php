<?php

declare(strict_types=1);

namespace App\Tests\Fakes;

use App\Shared\Storage\DirectUploads;
use App\Shared\Storage\FileNotFound;
use App\Shared\Storage\Storage;

/** An in-memory R2 stand-in: what a presigned PUT would have stored is put in with browserPut(). */
final class FakeDirectStorage implements Storage, DirectUploads
{
    /** @var array<string, array{bytes: string, mime: string}> */
    public array $objects = [];

    /** @var list<array{key: string, mime: string, bytes: int, ttl: int}> */
    public array $presigned = [];

    public function driver(): string
    {
        return 'r2';
    }

    /** What the browser's PUT would leave in the bucket (R2 would refuse a mismatch; this does not, on purpose). */
    public function browserPut(string $key, string $bytes, string $mime): void
    {
        $this->objects[$key] = ['bytes' => $bytes, 'mime' => $mime];
    }

    public function put(string $key, string $contents, string $mime): void
    {
        $this->objects[$key] = ['bytes' => $contents, 'mime' => $mime];
    }

    public function get(string $key): string
    {
        return $this->objects[$key]['bytes'] ?? throw FileNotFound::key($key);
    }

    public function has(string $key): bool
    {
        return isset($this->objects[$key]);
    }

    public function url(string $key): string
    {
        return 'https://files.test/' . $key;
    }

    public function delete(string $key): void
    {
        unset($this->objects[$key]);
    }

    public function presignPut(string $key, string $mime, int $bytes, int $ttlSeconds): array
    {
        $this->presigned[] = ['key' => $key, 'mime' => $mime, 'bytes' => $bytes, 'ttl' => $ttlSeconds];

        return ['method' => 'PUT', 'url' => 'https://r2.test/incoming-bucket/' . $key . '?X-Amz-Signature=x', 'headers' => ['Content-Type' => $mime]];
    }

    public function head(string $key): ?array
    {
        $object = $this->objects[$key] ?? null;

        return $object === null ? null : ['bytes' => strlen($object['bytes']), 'mime' => $object['mime']];
    }
}
