<?php

declare(strict_types=1);

namespace App\Tests\Fakes;

use App\Shared\Lookups\LookupCache;
use RuntimeException;

/** Round-trips through JSON like the real drivers, and can be told to fail. */
final class InMemoryLookupCache implements LookupCache
{
    public ?string $stored = null;
    public int $puts = 0;
    public bool $broken = false;

    public function get(): ?array
    {
        if ($this->broken) {
            throw new RuntimeException('cache down');
        }
        if ($this->stored === null) {
            return null;
        }

        /** @var array<string, list<array<string, mixed>>> $tables */
        $tables = json_decode($this->stored, true, 8, JSON_THROW_ON_ERROR);

        return $tables;
    }

    public function put(array $tables, int $ttlSeconds): void
    {
        if ($this->broken) {
            throw new RuntimeException('cache down');
        }
        $this->puts++;
        $this->stored = json_encode($tables, JSON_THROW_ON_ERROR);
    }

    public function forget(): void
    {
        $this->stored = null;
    }
}
