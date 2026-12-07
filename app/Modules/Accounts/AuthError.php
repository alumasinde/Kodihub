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
        return new self('Email or password is not right. After 5 wrong tries, password sign-in locks for 30 minutes; you can still sign in with an SMS code.');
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
