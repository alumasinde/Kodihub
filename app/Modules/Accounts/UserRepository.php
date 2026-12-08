<?php

declare(strict_types=1);

namespace App\Modules\Accounts;

use App\Shared\Lookups\LookupService;
use App\Shared\Lookups\LookupTable;
use App\Shared\Support\Phone;
use App\Shared\Support\Time;
use App\Shared\Support\Transactional;
use Closure;
use DateTimeImmutable;
use PDO;

final class UserRepository
{
    use Transactional;

    private const COLUMNS = 'u.id, u.public_id, u.first_name, u.last_name, u.phone_e164, u.email,
        u.phone_verified_at, u.totp_secret_enc IS NOT NULL AS totp_enrolled, u.trust_score, u.suspended_at,
        u.password_hash IS NOT NULL AS has_password';

    /** @param PDO|Closure(): PDO $db */
    public function __construct(
        private PDO|Closure $db,
        private readonly LookupService $lookups,
    ) {
    }

    public function find(int $id): ?User
    {
        $stmt = $this->db()->prepare('SELECT ' . self::COLUMNS . ' FROM users u WHERE u.id = :id AND u.deleted_at IS NULL');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    public function findByPhone(Phone $phone): ?User
    {
        $stmt = $this->db()->prepare('SELECT ' . self::COLUMNS . ' FROM users u WHERE u.phone_e164 = :phone AND u.deleted_at IS NULL');
        $stmt->execute(['phone' => $phone->e164()]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    public function findByPublicId(string $publicId): ?User
    {
        $stmt = $this->db()->prepare('SELECT ' . self::COLUMNS . ' FROM users u WHERE u.public_id = :id AND u.deleted_at IS NULL');
        $stmt->execute(['id' => $publicId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    public function create(string $publicId, string $firstName, string $lastName, Phone $phone, ?string $email, DateTimeImmutable $now): User
    {
        $this->db()->prepare(
            'INSERT INTO users (public_id, first_name, last_name, phone_e164, email, created_at)
             VALUES (:public_id, :first, :last, :phone, :email, :now)'
        )->execute([
            'public_id' => $publicId,
            'first' => $firstName,
            'last' => $lastName,
            'phone' => $phone->e164(),
            'email' => $email,
            'now' => Time::toDb($now),
        ]);

        $user = $this->find((int) $this->db()->lastInsertId());
        assert($user !== null);

        return $user;
    }

    public function addRole(int $userId, string $role): void
    {
        $this->db()->prepare('INSERT IGNORE INTO user_roles (user_id, role_id) VALUES (:user, :role)')
            ->execute(['user' => $userId, 'role' => $this->lookups->id(LookupTable::ROLES, $role)]);
    }

    public function setRoles(int $userId, string $role): void
    {
        $this->syncRoles($userId, [$role]);
    }

    /** Replace the user's roles with exactly this set. Admin role edits go through the service. */
    /** @param list<string> $roles */
    public function syncRoles(int $userId, array $roles): void
    {
        $this->transaction(function () use ($userId, $roles): void {
            $this->db()->prepare('DELETE FROM user_roles WHERE user_id = :user')->execute(['user' => $userId]);
            foreach ($roles as $role) {
                $this->addRole($userId, (string) $role);
            }
        });
    }

    /** Live accounts carrying the admin role — the last-admin guard counts these. */
    public function adminCount(): int
    {
        $stmt = $this->db()->prepare(
            'SELECT COUNT(DISTINCT u.id) FROM users u
             JOIN user_roles ur ON ur.user_id = u.id
             JOIN roles r ON r.id = ur.role_id
             WHERE r.code = \'admin\' AND u.deleted_at IS NULL'
        );
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    public function markPhoneVerified(int $userId, DateTimeImmutable $at): void
    {
        $this->db()->prepare('UPDATE users SET phone_verified_at = :at WHERE id = :id AND phone_verified_at IS NULL')
            ->execute(['at' => Time::toDb($at), 'id' => $userId]);
    }

    /** Sealed TOTP secret (SecretBox base64). */
    public function setTotpSecret(int $userId, string $sealedSecret, DateTimeImmutable $now): void
    {
        $this->db()->prepare('UPDATE users SET totp_secret_enc = :secret, updated_at = :now WHERE id = :id')
            ->execute(['secret' => $sealedSecret, 'now' => Time::toDb($now), 'id' => $userId]);
    }

    /** Emails are stored lower-cased (Password::normalizeEmail), so this is an exact match on the unique key. */
    public function findByEmail(string $email): ?User
    {
        $stmt = $this->db()->prepare('SELECT ' . self::COLUMNS . ' FROM users u WHERE u.email = :email AND u.deleted_at IS NULL');
        $stmt->execute(['email' => $email]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    /** True when another live or deleted account already holds the address (the column is UNIQUE). */
    public function emailTaken(string $email, int $exceptUserId): bool
    {
        $stmt = $this->db()->prepare('SELECT 1 FROM users WHERE email = :email AND id <> :id');
        $stmt->execute(['email' => $email, 'id' => $exceptUserId]);

        return $stmt->fetchColumn() !== false;
    }

    public function setEmail(int $userId, ?string $email, ?int $byUserId, DateTimeImmutable $now): void
    {
        $this->db()->prepare('UPDATE users SET email = :email, updated_at = :now, updated_by = :by WHERE id = :id')
            ->execute(['email' => $email, 'now' => Time::toDb($now), 'by' => $byUserId, 'id' => $userId]);
    }

    /**
     * Password row for a sign-in check, read with FOR UPDATE inside the caller's
     * transaction so parallel guesses count one by one.
     *
     * @return array{hash: ?string, failed: int, locked_until: ?string}
     */
    public function passwordState(int $userId, bool $lock = false): array
    {
        $stmt = $this->db()->prepare('SELECT password_hash, password_failed_count, password_locked_until FROM users WHERE id = :id' . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute(['id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return ['hash' => null, 'failed' => 0, 'locked_until' => null];
        }

        return [
            'hash' => is_string($row['password_hash']) && $row['password_hash'] !== '' ? $row['password_hash'] : null,
            'failed' => (int) $row['password_failed_count'],
            'locked_until' => $row['password_locked_until'] === null ? null : (string) $row['password_locked_until'],
        ];
    }

    /**
     * Counts a wrong password. The max-th failure in a row locks the account until
     * $lockUntil and restarts the count.
     */
    public function recordPasswordFailure(int $userId, int $max, DateTimeImmutable $lockUntil): void
    {
        // locked_until is assigned first and both read the old count, so MariaDB and MySQL agree.
        $this->db()->prepare(
            'UPDATE users SET
                password_locked_until = CASE WHEN password_failed_count + 1 >= :max THEN :until ELSE password_locked_until END,
                password_failed_count = CASE WHEN password_failed_count + 1 >= :max2 THEN 0 ELSE password_failed_count + 1 END
             WHERE id = :id'
        )->execute(['max' => $max, 'max2' => $max, 'until' => Time::toDb($lockUntil), 'id' => $userId]);
    }

    public function clearPasswordFailures(int $userId): void
    {
        $this->db()->prepare('UPDATE users SET password_failed_count = 0, password_locked_until = NULL WHERE id = :id AND (password_failed_count > 0 OR password_locked_until IS NOT NULL)')
            ->execute(['id' => $userId]);
    }

    /** Stores a new hash (or null to remove password sign-in) and clears any lockout. */
    public function setPasswordHash(int $userId, ?string $hash, ?int $byUserId, DateTimeImmutable $now): void
    {
        $this->db()->prepare(
            'UPDATE users SET password_hash = :hash, password_changed_at = :changed, password_failed_count = 0,
                password_locked_until = NULL, updated_at = :now, updated_by = :by WHERE id = :id'
        )->execute([
            'hash' => $hash,
            'changed' => $hash === null ? null : Time::toDb($now),
            'now' => Time::toDb($now),
            'by' => $byUserId,
            'id' => $userId,
        ]);
    }

    /** Removes the authenticator: the next password sign-in enrolls a new one. */
    public function clearTotpSecret(int $userId, DateTimeImmutable $now): void
    {
        $this->db()->prepare('UPDATE users SET totp_secret_enc = NULL, totp_last_step = NULL, updated_at = :now WHERE id = :id')
            ->execute(['now' => Time::toDb($now), 'id' => $userId]);
    }

    /**
     * Records an accepted authenticator step, only if it is newer than the last
     * one. One atomic UPDATE, so two requests racing with the same code cannot both win.
     */
    public function claimTotpStep(int $userId, int $step): bool
    {
        $stmt = $this->db()->prepare(
            'UPDATE users SET totp_last_step = :step WHERE id = :id AND (totp_last_step IS NULL OR totp_last_step < :step2)'
        );
        $stmt->execute(['step' => $step, 'step2' => $step, 'id' => $userId]);

        return $stmt->rowCount() === 1;
    }

    /** Stores the keyed hash of a one-time password setup link (replacing any older link). */
    public function setPasswordSetup(int $userId, string $tokenHash, DateTimeImmutable $expiresAt): void
    {
        $this->db()->prepare('UPDATE users SET password_setup_hash = :hash, password_setup_expires_at = :expires WHERE id = :id')
            ->execute(['hash' => $tokenHash, 'expires' => Time::toDb($expiresAt), 'id' => $userId]);
    }

    /**
     * The account a setup link belongs to, locked FOR UPDATE inside the caller's
     * transaction so a link is used once even when two tabs submit together.
     *
     * @return array{user_id: int, expires_at: string}|null
     */
    public function passwordSetupFor(string $tokenHash, bool $lock = false): ?array
    {
        $stmt = $this->db()->prepare(
            'SELECT id, password_setup_expires_at FROM users
             WHERE password_setup_hash = :hash AND deleted_at IS NULL' . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute(['hash' => $tokenHash]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) && $row['password_setup_expires_at'] !== null
            ? ['user_id' => (int) $row['id'], 'expires_at' => (string) $row['password_setup_expires_at']]
            : null;
    }

    public function clearPasswordSetup(int $userId): void
    {
        $this->db()->prepare('UPDATE users SET password_setup_hash = NULL, password_setup_expires_at = NULL WHERE id = :id')
            ->execute(['id' => $userId]);
    }

    /** @return string|null The sealed TOTP secret, or null when not enrolled. */
    public function totpSecret(int $userId): ?string
    {
        $stmt = $this->db()->prepare('SELECT totp_secret_enc FROM users WHERE id = :id');
        $stmt->execute(['id' => $userId]);
        $value = $stmt->fetchColumn();

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function suspend(int $userId, ?int $byUserId, DateTimeImmutable $now): void
    {
        $this->db()->prepare('UPDATE users SET suspended_at = :now, updated_at = :now2, updated_by = :by WHERE id = :id')
            ->execute(['now' => Time::toDb($now), 'now2' => Time::toDb($now), 'by' => $byUserId, 'id' => $userId]);
    }

    /** An approved listing earns trust (design §8 probation), capped so trust stays a small buffer. */
    public function raiseTrust(int $userId, int $by, int $cap, DateTimeImmutable $now): void
    {
        $this->db()->prepare(
            'UPDATE users SET trust_score = LEAST(trust_score + :by, :cap), updated_at = :now WHERE id = :id'
        )->execute(['by' => $by, 'cap' => $cap, 'now' => Time::toDb($now), 'id' => $userId]);
    }

    /**
     * Reachable staff carrying a permission — e.g. everyone who may moderate, for
     * suspension alerts (design §8 #5).
     *
     * @return list<array{id: int, phone: string}>
     */
    public function staffWithPermission(string $permission): array
    {
        $stmt = $this->db()->prepare(
            'SELECT DISTINCT u.id, u.phone_e164 FROM users u
             JOIN user_roles ur ON ur.user_id = u.id
             JOIN role_permissions rp ON rp.role_id = ur.role_id
             JOIN permissions p ON p.id = rp.permission_id
             WHERE p.code = :perm
               AND u.suspended_at IS NULL AND u.deleted_at IS NULL AND u.phone_verified_at IS NOT NULL'
        );
        $stmt->execute(['perm' => $permission]);

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[] = ['id' => (int) $row['id'], 'phone' => (string) $row['phone_e164']];
        }

        return $out;
    }

    /** Disputes and viewing-fee reports cost trust (design §12.5). Floors at 0: the column is unsigned. */
    public function lowerTrust(int $userId, int $by, DateTimeImmutable $now): void
    {
        $this->db()->prepare(
            'UPDATE users SET trust_score = CASE WHEN trust_score >= :by THEN trust_score - :by2 ELSE 0 END, updated_at = :now
             WHERE id = :id'
        )->execute(['by' => $by, 'by2' => $by, 'now' => Time::toDb($now), 'id' => $userId]);
    }

    public function unsuspend(int $userId, ?int $byUserId, DateTimeImmutable $now): void
    {
        $this->db()->prepare('UPDATE users SET suspended_at = NULL, updated_at = :now, updated_by = :by WHERE id = :id')
            ->execute(['now' => Time::toDb($now), 'by' => $byUserId, 'id' => $userId]);
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): User
    {
        $id = (int) $row['id'];
        $phone = Phone::tryParse((string) $row['phone_e164']);
        assert($phone !== null);

        return new User(
            $id,
            (string) $row['public_id'],
            (string) $row['first_name'],
            (string) $row['last_name'],
            $phone,
            $row['email'] === null ? null : (string) $row['email'],
            $row['phone_verified_at'] === null ? null : (string) $row['phone_verified_at'],
            (bool) $row['totp_enrolled'],
            (int) $row['trust_score'],
            $row['suspended_at'] === null ? null : (string) $row['suspended_at'],
            $this->roles($id),
            $this->permissions($id),
            (bool) $row['has_password'],
        );
    }

    /** @return list<string> */
    private function roles(int $userId): array
    {
        $stmt = $this->db()->prepare(
            'SELECT r.code FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = :id ORDER BY r.sort_order'
        );
        $stmt->execute(['id' => $userId]);

        return array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** @return list<string> */
    private function permissions(int $userId): array
    {
        $stmt = $this->db()->prepare(
            'SELECT DISTINCT p.code FROM user_roles ur
             JOIN role_permissions rp ON rp.role_id = ur.role_id
             JOIN permissions p ON p.id = rp.permission_id
             WHERE ur.user_id = :id'
        );
        $stmt->execute(['id' => $userId]);

        return array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    private function db(): PDO
    {
        if ($this->db instanceof Closure) {
            $this->db = ($this->db)();
        }

        return $this->db;
    }
}
