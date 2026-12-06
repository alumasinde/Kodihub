<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

use App\Shared\Support\Phone;

/** Who gets a message; userId links the row to the users table when known. */
final class Recipient
{
    public function __construct(
        public readonly Phone $phone,
        public readonly ?int $userId = null,
    ) {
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
