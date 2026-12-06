<?php

declare(strict_types=1);

namespace App\Modules\Accounts;

use App\Shared\Support\Time;
use Closure;
use DateTimeImmutable;
use PDO;

/**
 * login_codes: the latest row per phone is the live code. Codes are stored only as
 * keyed hashes; the phone itself stays readable (it's how we look rows up).
 *
 * Lockout rule (design §7): after max_attempts wrong tries the phone is locked for
 * `lockout` seconds from when the code was issued — refusing both new sends and verifies.
 */
final class LoginCodeRepository
{
    /** @param PDO|Closure(): PDO $db */
    public function __construct(
        private PDO|Closure $db,
    ) {
    }

    public function create(string $phoneE164, string $codeHash, string $ipHash, DateTimeImmutable $expiresAt, DateTimeImmutable $now): void
    {
        $this->db()->prepare(
            'INSERT INTO login_codes (phone_e164, code_hash, expires_at, ip_hash, created_at)
             VALUES (:phone, :hash, :expires, :ip, :now)'
        )->execute([
            'phone' => $phoneE164,
            'hash' => $codeHash,
            'expires' => Time::toDb($expiresAt),
            'ip' => $ipHash,
            'now' => Time::toDb($now),
        ]);
    }

    /** @return array{id: int, code_hash: string, expires_at: string, attempts: int, created_at: string}|null */
    public function latestFor(string $phoneE164): ?array
    {
        $stmt = $this->db()->prepare(
            'SELECT id, code_hash, expires_at, attempts, created_at FROM login_codes
             WHERE phone_e164 = :phone ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute(['phone' => $phoneE164]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'code_hash' => (string) $row['code_hash'],
            'expires_at' => (string) $row['expires_at'],
            'attempts' => (int) $row['attempts'],
            'created_at' => (string) $row['created_at'],
        ];
    }

    /** Whether the phone is currently locked (too many wrong tries recently). */
    public function lockedUntil(string $phoneE164, int $maxAttempts, int $lockoutSeconds, DateTimeImmutable $now): ?DateTimeImmutable
    {
        $latest = $this->latestFor($phoneE164);
        if ($latest === null || (int) $latest['attempts'] < $maxAttempts) {
            return null;
        }

        $until = Time::fromDb((string) $latest['created_at'])->getTimestamp() + $lockoutSeconds;

        return $until > $now->getTimestamp() ? (new DateTimeImmutable())->setTimestamp($until) : null;
    }

    public function recordAttempt(int $id): void
    {
        $this->db()->prepare('UPDATE login_codes SET attempts = attempts + 1 WHERE id = :id')->execute(['id' => $id]);
    }

    public function deleteFor(string $phoneE164): void
    {
        $this->db()->prepare('DELETE FROM login_codes WHERE phone_e164 = :phone')->execute(['phone' => $phoneE164]);
    }

    /** Retention rule: login codes are deleted daily (design §7). */
    public function prune(DateTimeImmutable $before): int
    {
        $stmt = $this->db()->prepare('DELETE FROM login_codes WHERE created_at < :before');
        $stmt->execute(['before' => Time::toDb($before)]);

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
