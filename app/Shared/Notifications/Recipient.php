<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

use App\Shared\Support\Phone;

/** Who gets a message. Accounts (M9) add a constructor from a User. */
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
}
