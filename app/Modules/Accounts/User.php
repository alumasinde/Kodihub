<?php

declare(strict_types=1);

namespace App\Modules\Accounts;

use App\Shared\Support\Phone;

final class User
{
    /** Staff roles require a TOTP second factor and get the short idle timeout. */
    private const STAFF_ROLES = ['admin', 'moderator', 'field_agent', 'editor'];

    /**
     * Office roles sign in with email + password only, and are granted only on the
     * server (`staff:create`, `staff:roles`), never through a web page.
     */
    public const OFFICE_ROLES = ['admin', 'moderator', 'editor'];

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

    /** Office staff (review, content, back office) work from the staff workspace. */
    public function isOfficeStaff(): bool
    {
        return $this->hasPermission('admin.access') || $this->hasPermission('listing.moderate') || $this->hasPermission('content.manage');
    }

    /**
     * Where this account lands after sign-in (when no page asked for it) and where
     * "Dashboard" points: the staff workspace, the field queue, or the caretaker home.
     */
    public function homePath(): string
    {
        if ($this->isOfficeStaff()) {
            return '/admin';
        }
        if ($this->hasPermission('building.manage') && $this->isStaff()) {
            return '/field';
        }

        return '/my';
    }
}
