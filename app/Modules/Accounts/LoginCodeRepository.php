<?php

declare(strict_types=1);

namespace App\Modules\Accounts;

use App\Shared\Support\Time;
use App\Shared\Support\Transactional;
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
    use Transactional;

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

    /**
     * Whether the phone is locked: $maxAttempts wrong tries across ALL codes sent
     * to it in the last $lockoutSeconds. Counting per phone, not per code, means
     * asking for a fresh code does not hand out fresh guesses. The lock lifts
     * $lockoutSeconds after the newest code that took a wrong try.
     */
    public function lockedUntil(string $phoneE164, int $maxAttempts, int $lockoutSeconds, DateTimeImmutable $now): ?DateTimeImmutable
    {
        $stmt = $this->db()->prepare(
            'SELECT COALESCE(SUM(attempts), 0), MAX(CASE WHEN attempts > 0 THEN created_at END) FROM login_codes
             WHERE phone_e164 = :phone AND created_at > :since'
        );
        $stmt->execute(['phone' => $phoneE164, 'since' => Time::toDb($now->modify("-{$lockoutSeconds} seconds"))]);
        [$attempts, $lastFailed] = $stmt->fetch(PDO::FETCH_NUM) ?: [0, null];
        if ((int) $attempts < $maxAttempts || $lastFailed === null) {
            return null;
        }

        $until = Time::fromDb((string) $lastFailed)->getTimestamp() + $lockoutSeconds;

        return $until > $now->getTimestamp() ? (new DateTimeImmutable())->setTimestamp($until) : null;
    }

    /**
     * The live code, locked FOR UPDATE inside the caller's transaction: parallel
     * guesses for one phone queue up, so each counts and a code is used once.
     *
     * @return array{id: int, code_hash: string, expires_at: string, attempts: int, created_at: string}|null
     */
    public function latestForUpdate(string $phoneE164): ?array
    {
        $stmt = $this->db()->prepare(
            'SELECT id, code_hash, expires_at, attempts, created_at FROM login_codes
             WHERE phone_e164 = :phone ORDER BY id DESC LIMIT 1 FOR UPDATE'
        );
        $stmt->execute(['phone' => $phoneE164]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? [
            'id' => (int) $row['id'],
            'code_hash' => (string) $row['code_hash'],
            'expires_at' => (string) $row['expires_at'],
            'attempts' => (int) $row['attempts'],
            'created_at' => (string) $row['created_at'],
        ] : null;
    }

    /** Codes sent to the phone since $since (a second, database-side cap on SMS sends). */
    public function sentSince(string $phoneE164, DateTimeImmutable $since): int
    {
        $stmt = $this->db()->prepare('SELECT COUNT(*) FROM login_codes WHERE phone_e164 = :phone AND created_at > :since');
        $stmt->execute(['phone' => $phoneE164, 'since' => Time::toDb($since)]);

        return (int) $stmt->fetchColumn();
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
