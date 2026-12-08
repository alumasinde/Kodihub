<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

use App\Shared\Support\Phone;

/**
 * Who gets a message; userId links the row to the users table when known.
 * $whatsapp: for people without an account (alert sign-ups), whether they chose WhatsApp;
 * account holders' choice is read from contact_preferences instead.
 */
final class Recipient
{
    public function __construct(
        public readonly Phone $phone,
        public readonly ?int $userId = null,
        public readonly bool $whatsapp = false,
    ) {
    }

    /** A renter without an account who chose how to be reached (alerts, design §16). */
    public static function subscriber(Phone $phone, bool $whatsapp): self
    {
        return new self($phone, null, $whatsapp);
    }

    public static function phone(Phone $phone, ?int $userId = null): self
    {
        return new self($phone, $userId);
    }

    /** For a signed-in account: same as ::phone() but names the link explicitly. */
    public static function user(int $userId, Phone $phone): self
    {
        return new self($phone, $userId);
    }
}
