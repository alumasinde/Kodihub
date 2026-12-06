<?php

declare(strict_types=1);

namespace App\Shared\Support;

use InvalidArgumentException;

/** The input is not a Kenyan mobile number. The message is safe to show to users. */
final class InvalidPhone extends InvalidArgumentException
{
    public static function make(): self
    {
        return new self('Enter a Kenyan mobile number, e.g. 0712 345 678.');
    }
}
