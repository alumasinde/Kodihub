<?php

declare(strict_types=1);

namespace App\Modules\Accounts;

use RuntimeException;

/** User-facing auth failure — the login forms re-render with the message. */
final class AuthError extends RuntimeException
{
    public static function locked(): self
    {
        return new self('Too many wrong codes. This number is locked for 30 minutes.');
    }

    public static function badCode(): self
    {
        return new self('That code is not right. Check the SMS and try again.');
    }

    public static function expired(): self
    {
        return new self('That code has expired. Request a new one.');
    }

    public static function badTotp(): self
    {
        return new self('That authenticator code is not right. Try again.');
    }

    /** One message for unknown email, wrong password, locked, suspended or non-staff: nothing leaks. */
    public static function badPassword(): self
    {
        return new self('Email or password is not right. After 5 wrong tries, sign-in locks for 30 minutes. Locked out? Ask an admin for a new setup link.');
    }

    public static function suspended(): self
    {
        return new self('This account is suspended. Contact KodiHub support.');
    }

    public static function tooManySends(): self
    {
        return new self('Too many codes for this number. Wait a few minutes, then try again.');
    }

    /** Setup link unknown, used or expired: one message, nothing about which. */
    public static function badSetupLink(): self
    {
        return new self('This setup link has expired or was already used. Ask an admin for a new one.');
    }

    public static function invalid(string $message): self
    {
        return new self($message);
    }

    public static function namesRequired(): self
    {
        return new self('This number is new here, enter your first and last name to create the account.');
    }
}
