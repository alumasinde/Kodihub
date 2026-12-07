<?php

declare(strict_types=1);

namespace App\Modules\Accounts;

use App\Shared\Support\Phone;

final class User
{
    /** Staff roles require a TOTP second factor and get the short idle timeout. */
    private const STAFF_ROLES = ['admin', 'moderator', 'field_agent', 'editor'];

    /**
     * @param list<string> $roles
     * @param list<string> $permissions
     */
    public function __construct(
        public readonly int $id,
        public readonly string $publicId,
        public readonly string $firstName,
        public readonly string $lastName,
        public readonly Phone $phone,
        public readonly ?string $email,
        public readonly ?string $phoneVerifiedAt,
        public readonly bool $totpEnrolled,
        public readonly int $trustScore,
        public readonly ?string $suspendedAt,
        public readonly array $roles,
        public readonly array $permissions,
        public readonly bool $hasPassword = false,
    ) {
    }

    public function fullName(): string
    {
        return $this->firstName . ' ' . $this->lastName;
    }

    public function isStaff(): bool
    {
        return array_intersect($this->roles, self::STAFF_ROLES) !== [];
    }

    public function isSuspended(): bool
    {
        return $this->suspendedAt !== null;
    }

    public function hasPermission(string $code): bool
    {
        return in_array($code, $this->permissions, true);
    }

    public function hasRole(string $code): bool
    {
        return in_array($code, $this->roles, true);
    }
}
