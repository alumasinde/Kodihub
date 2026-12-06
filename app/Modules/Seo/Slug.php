<?php

declare(strict_types=1);

namespace App\Modules\Seo;

/** URL slugs: lowercase ASCII words joined by single hyphens. */
final class Slug
{
    private const PATTERN = '/^[a-z0-9]+(-[a-z0-9]+)*$/';
    private const MAX = 80;

    /** "Two Rivers" -> "two-rivers", "Kahawa Wendani" -> "kahawa-wendani". */
    public static function make(string $text): string
    {
        $ascii = strtr(mb_strtolower(trim($text)), [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ï' => 'i', 'ó' => 'o', 'ô' => 'o', 'ö' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
            '&' => ' and ', "'" => '', '’' => '',
        ]);
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', $ascii), '-');

        return rtrim(substr($slug, 0, self::MAX), '-');
    }

    public static function isValid(string $slug): bool
    {
        return strlen($slug) <= self::MAX && preg_match(self::PATTERN, $slug) === 1;
    }
}
