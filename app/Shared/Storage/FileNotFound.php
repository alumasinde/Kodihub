<?php

declare(strict_types=1);

namespace App\Shared\Storage;

use RuntimeException;

final class FileNotFound extends RuntimeException
{
    public static function key(string $key): self
    {
        return new self("No stored file '{$key}'.");
    }
}
