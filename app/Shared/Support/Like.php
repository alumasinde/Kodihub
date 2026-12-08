<?php

declare(strict_types=1);

namespace App\Shared\Support;

/**
 * Builds LIKE patterns from user input. The value is already a bound
 * parameter (no SQL injection), but '%' and '_' inside it are still LIKE
 * wildcards: "%" alone would match every row and "_" any character. Escaping
 * them makes a search mean exactly what was typed. MySQL and MariaDB use '\'
 * as the LIKE escape by default.
 */
final class Like
{
    /** Caps how much of the input reaches the database. */
    private const MAX_LENGTH = 100;

    public static function contains(string $value): string
    {
        return '%' . self::escape($value) . '%';
    }

    public static function escape(string $value): string
    {
        return addcslashes(mb_substr($value, 0, self::MAX_LENGTH), '\\%_');
    }
}
