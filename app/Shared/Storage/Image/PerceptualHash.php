<?php

declare(strict_types=1);

namespace App\Shared\Storage\Image;

use GdImage;
use InvalidArgumentException;

/**
 * 64-bit difference hash (dHash): shrink to 9×8 grey, compare each pixel with its right
 * neighbour. Re-encodes, resizes and small edits change few bits, so a Hamming distance
 * of about 10 or less means "same photo" (Moderation, M16).
 */
final class PerceptualHash
{
    /** @return string 16 hex characters */
    public static function dHash(GdImage $image): string
    {
        $small = imagecreatetruecolor(9, 8);
        imagecopyresampled($small, $image, 0, 0, 0, 0, 9, 8, imagesx($image), imagesy($image));

        $bits = '';
        for ($y = 0; $y < 8; $y++) {
            $previous = self::luma($small, 0, $y);
            for ($x = 1; $x < 9; $x++) {
                $current = self::luma($small, $x, $y);
                $bits .= $previous > $current ? '1' : '0';
                $previous = $current;
            }
        }
        imagedestroy($small);

        $hex = '';
        foreach (str_split($bits, 4) as $nibble) {
            $hex .= dechex((int) bindec($nibble));
        }

        return $hex;
    }

    public static function distance(string $a, string $b): int
    {
        if (strlen($a) !== 16 || strlen($b) !== 16 || !ctype_xdigit($a . $b)) {
            throw new InvalidArgumentException('Hashes must be 16 hex characters.');
        }

        $distance = 0;
        foreach (str_split((string) hex2bin($a) ^ (string) hex2bin($b)) as $byte) {
            $distance += substr_count(decbin(ord($byte)), '1');
        }

        return $distance;
    }

    private static function luma(GdImage $image, int $x, int $y): float
    {
        $rgb = imagecolorat($image, $x, $y);

        return 0.299 * (($rgb >> 16) & 0xFF) + 0.587 * (($rgb >> 8) & 0xFF) + 0.114 * ($rgb & 0xFF);
    }
}
