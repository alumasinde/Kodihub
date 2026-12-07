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
        u.phone_verified_at, u.totp_secret_enc IS NOT NULL AS totp_enrolled, u.trust_score, u.suspended_at';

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
