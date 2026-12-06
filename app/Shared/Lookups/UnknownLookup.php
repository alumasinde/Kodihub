<?php

declare(strict_types=1);

namespace App\Shared\Lookups;

use RuntimeException;

/** A code or id that is not in its lookup table: usually a missing seed or a typo in a constant. */
final class UnknownLookup extends RuntimeException
{
    public static function code(string $table, string $code): self
    {
        return new self("No '{$code}' in {$table}. Seed it or fix the code.");
    }

    public static function id(string $table, int $id): self
    {
        return new self("No id {$id} in {$table}.");
    }
}
