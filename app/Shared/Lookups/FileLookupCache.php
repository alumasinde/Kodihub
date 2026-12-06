<?php

declare(strict_types=1);

namespace App\Shared\Lookups;

use JsonException;

/**
 * JSON file cache for one server (local development, single-box setups).
 * JSON rather than a PHP file: nothing to execute, and no stale OPcache copy after a flush.
 */
final class FileLookupCache implements LookupCache
{
    public function __construct(private readonly string $file)
    {
    }

    public function get(): ?array
    {
        if (!is_file($this->file)) {
            return null;
        }

        $raw = @file_get_contents($this->file);
        if ($raw === false || $raw === '') {
            return null;
        }

        try {
            $data = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($data) || !is_int($data['expires_at'] ?? null) || $data['expires_at'] < time()) {
            return null;
        }

        /** @var array<string, list<array<string, mixed>>>|null $tables */
        $tables = is_array($data['tables'] ?? null) ? $data['tables'] : null;

        return $tables;
    }

    public function put(array $tables, int $ttlSeconds): void
    {
        $dir = dirname($this->file);
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }

        $json = json_encode(['expires_at' => time() + $ttlSeconds, 'tables' => $tables], JSON_THROW_ON_ERROR);

        // Write then rename, so readers never see a half-written file.
        $tmp = $this->file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($tmp, $json, LOCK_EX);
        if (!@rename($tmp, $this->file)) {
            @unlink($tmp);
        }
    }

    public function forget(): void
    {
        if (is_file($this->file)) {
            @unlink($this->file);
        }
    }
}
