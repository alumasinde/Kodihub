<?php

declare(strict_types=1);

namespace App\Shared\Storage;

use App\Shared\Support\Clock;
use App\Shared\Support\Time;
use Closure;
use PDO;

/**
 * Files as LONGBLOBs in the `files` table. Simple to run (one backup holds everything);
 * fine for the launch area. Needs max_allowed_packet above the largest file (8 MB uploads).
 */
final class MysqlStorage implements Storage
{
    /** @param PDO|Closure(): PDO $db */
    public function __construct(
        private PDO|Closure $db,
        private readonly Clock $clock,
        private readonly string $urlPrefix = '/files/',
    ) {
    }

    public function driver(): string
    {
        return 'mysql';
    }

    public function put(string $key, string $contents, string $mime): void
    {
        StorageKey::assertValid($key);

        $stmt = $this->db()->prepare(
            'INSERT INTO files (storage_key, mime, bytes, data, created_at)
             VALUES (:key, :mime, :bytes, :data, :created_at)
             ON DUPLICATE KEY UPDATE mime = VALUES(mime), bytes = VALUES(bytes), data = VALUES(data)'
        );
        $stmt->bindValue('key', $key);
        $stmt->bindValue('mime', $mime);
        $stmt->bindValue('bytes', strlen($contents), PDO::PARAM_INT);
        $stmt->bindValue('data', $contents, PDO::PARAM_LOB);
        $stmt->bindValue('created_at', Time::toDb($this->clock->now()));
        $stmt->execute();
    }

    public function get(string $key): string
    {
        StorageKey::assertValid($key);

        $stmt = $this->db()->prepare('SELECT data FROM files WHERE storage_key = :key');
        $stmt->execute(['key' => $key]);
        $data = $stmt->fetchColumn();
        if ($data === false || $data === null) {
            throw FileNotFound::key($key);
        }

        return (string) $data; // pdo_mysql returns LONGBLOBs as strings
    }

    public function has(string $key): bool
    {
        StorageKey::assertValid($key);

        $stmt = $this->db()->prepare('SELECT 1 FROM files WHERE storage_key = :key');
        $stmt->execute(['key' => $key]);

        return $stmt->fetchColumn() !== false;
    }

    public function url(string $key): string
    {
        StorageKey::assertValid($key);

        return $this->urlPrefix . $key;
    }

    public function delete(string $key): void
    {
        StorageKey::assertValid($key);

        $this->db()->prepare('DELETE FROM files WHERE storage_key = :key')->execute(['key' => $key]);
    }

    private function db(): PDO
    {
        if ($this->db instanceof Closure) {
            $this->db = ($this->db)();
        }

        return $this->db;
    }
}
