<?php

declare(strict_types=1);

namespace App\Core\Http;

/** File-backed sessions for local dev. M9 adds the DB store for production. */
final class FileSessionStore implements SessionStore
{
    public function __construct(private readonly string $dir)
    {
    }

    public function newId(): string
    {
        return bin2hex(random_bytes(16));
    }

    public function read(string $id): ?array
    {
        $file = $this->path($id);
        if (!is_file($file)) {
            return null;
        }

        $raw = file_get_contents($file);
        $record = $raw === false ? null : json_decode($raw, true);

        if (!is_array($record) || !isset($record['expires'], $record['data']) || !is_array($record['data'])) {
            return null;
        }

        if ((int) $record['expires'] < time()) {
            @unlink($file);

            return null;
        }

        return ['id' => $id, 'data' => $record['data']];
    }

    public function write(string $id, array $data, int $ttl): void
    {
        if (!is_dir($this->dir)) {
            mkdir($this->dir, 0755, true);
        }

        file_put_contents(
            $this->path($id),
            json_encode(['expires' => time() + $ttl, 'data' => $data]),
            LOCK_EX,
        );
    }

    public function delete(string $id): void
    {
        @unlink($this->path($id));
    }

    private function path(string $id): string
    {
        return $this->dir . '/' . $id . '.json';
    }
}
