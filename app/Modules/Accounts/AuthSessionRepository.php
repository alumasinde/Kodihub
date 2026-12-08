<?php

declare(strict_types=1);

namespace App\Modules\Accounts;

use App\Shared\Support\Time;
use Closure;
use DateTimeImmutable;
use PDO;

/**
 * The `sessions` table is the registry of signed-in devices — one row per session id.
 * It enables "sign out other devices" and enforces idle timeouts. The session *data*
 * itself still lives in the SessionStore (file now, Redis later); this table is the
 * authority on which session ids belong to a user and may stay signed in.
 */
final class AuthSessionRepository
{
    /** @param PDO|Closure(): PDO $db */
    public function __construct(
        private PDO|Closure $db,
    ) {
    }

    public function create(string $sessionId, int $userId, string $ipHash, string $uaHash, DateTimeImmutable $expiresAt, DateTimeImmutable $now): void
    {
        $this->db()->prepare(
            'INSERT INTO sessions (id, user_id, ip_hash, user_agent_hash, last_seen_at, expires_at, created_at)
             VALUES (:id, :user, :ip, :ua, :now, :expires, :now2)'
        )->execute([
            'id' => $sessionId,
            'user' => $userId,
            'ip' => $ipHash,
            'ua' => $uaHash,
            'now' => Time::toDb($now),
            'expires' => Time::toDb($expiresAt),
            'now2' => Time::toDb($now),
        ]);
    }

    /** @return array{id: string, user_id: int, last_seen_at: string, expires_at: string, created_at: string, user_agent_hash: string}|null */
    public function find(string $sessionId): ?array
    {
        $stmt = $this->db()->prepare(
            'SELECT id, user_id, last_seen_at, expires_at, created_at, user_agent_hash FROM sessions WHERE id = :id'
        );
        $stmt->execute(['id' => $sessionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            return null;
        }

        return [
            'id' => (string) $row['id'],
            'user_id' => (int) $row['user_id'],
            'last_seen_at' => (string) $row['last_seen_at'],
            'expires_at' => (string) $row['expires_at'],
            'created_at' => (string) $row['created_at'],
            'user_agent_hash' => (string) $row['user_agent_hash'],
        ];
    }

    public function touch(string $sessionId, DateTimeImmutable $now, DateTimeImmutable $expiresAt): void
    {
        $this->db()->prepare('UPDATE sessions SET last_seen_at = :now, expires_at = :expires WHERE id = :id')
            ->execute(['now' => Time::toDb($now), 'expires' => Time::toDb($expiresAt), 'id' => $sessionId]);
    }

    public function delete(string $sessionId): void
    {
        $this->db()->prepare('DELETE FROM sessions WHERE id = :id')->execute(['id' => $sessionId]);
    }

    /** Suspending signs the user out everywhere at once. */
    public function deleteForUser(int $userId): int
    {
        $stmt = $this->db()->prepare('DELETE FROM sessions WHERE user_id = :user');
        $stmt->execute(['user' => $userId]);

        return $stmt->rowCount();
    }

    /** "Sign out other devices": drop every session for the user except this one. */
    public function deleteAllExcept(int $userId, string $keepSessionId): int
    {
        $stmt = $this->db()->prepare('DELETE FROM sessions WHERE user_id = :user AND id <> :keep');
        $stmt->execute(['user' => $userId, 'keep' => $keepSessionId]);

        return $stmt->rowCount();
    }

    /** @return list<array{id: string, last_seen_at: string, created_at: string}> */
    public function forUser(int $userId): array
    {
        $stmt = $this->db()->prepare(
            'SELECT id, last_seen_at, created_at FROM sessions WHERE user_id = :user ORDER BY last_seen_at DESC'
        );
        $stmt->execute(['user' => $userId]);

        /** @var list<array{id: string, last_seen_at: string, created_at: string}> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function prune(DateTimeImmutable $now): int
    {
        $stmt = $this->db()->prepare('DELETE FROM sessions WHERE expires_at < :now');
        $stmt->execute(['now' => Time::toDb($now)]);

        return $stmt->rowCount();
    }

    private function db(): PDO
    {
        if ($this->db instanceof Closure) {
            $this->db = ($this->db)();
        }

        return $this->db;
    }
}
