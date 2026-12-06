<?php

declare(strict_types=1);

namespace App\Shared\Storage;

use RuntimeException;

/**
 * Files on this server's disk under var/storage (outside the web root; served by
 * FileController). For development and single-server setups.
 */
final class LocalStorage implements Storage
{
    public function __construct(
        private readonly string $root,
        private readonly string $urlPrefix = '/files/',
    ) {
    }

    public function driver(): string
    {
        return 'local';
    }

    public function put(string $key, string $contents, string $mime): void
    {
        $path = $this->path($key);
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("Cannot create {$dir}.");
        }

        // Write then rename: readers never see a half-written file.
        $tmp = $dir . '/.' . bin2hex(random_bytes(8)) . '.tmp';
        if (file_put_contents($tmp, $contents, LOCK_EX) !== strlen($contents) || !rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException("Cannot write '{$key}'.");
        }
    }

    public function get(string $key): string
    {
        $path = $this->path($key);
        $data = is_file($path) ? file_get_contents($path) : false;
        if ($data === false) {
            throw FileNotFound::key($key);
        }

        return $data;
    }

    public function has(string $key): bool
    {
        return is_file($this->path($key));
    }

    public function url(string $key): string
    {
        StorageKey::assertValid($key);

        return $this->urlPrefix . $key;
    }

    public function delete(string $key): void
    {
        $path = $this->path($key);
        if (is_file($path) && !unlink($path)) {
            throw new RuntimeException("Cannot delete '{$key}'.");
        }
    }

    private function path(string $key): string
    {
        StorageKey::assertValid($key);

        return rtrim($this->root, '/\\') . '/' . $key;
    }
}
