<?php

declare(strict_types=1);

namespace App\Shared\Support;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

/**
 * Public IDs for URLs and the API: 26-character ULIDs (48-bit ms time + 80-bit randomness,
 * Crockford base32). Sortable by creation time and not guessable, so rows cannot be enumerated.
 * Internal BIGINT ids never leave the server.
 */
final class PublicId
{
    public const LENGTH = 26;

    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    private const PATTERN = '/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/';

    private int $lastMs = -1;
    private string $lastRandom = '';

    public function __construct(private readonly Clock $clock)
    {
    }

    /** IDs made in the same millisecond by this process still sort in creation order. */
    public function generate(): string
    {
        $ms = (int) $this->clock->now()->format('Uv');

        if ($ms === $this->lastMs) {
            $random = self::increment($this->lastRandom);
        } else {
            $random = random_bytes(10);
            $this->lastMs = $ms;
        }
        $this->lastRandom = $random;

        return self::encodeTime($ms) . self::encodeRandom($random);
    }

    public static function isValid(string $id): bool
    {
        return preg_match(self::PATTERN, $id) === 1;
    }

    /** For route parameters: upper-cases and validates, so bad IDs are refused before any query. */
    public static function normalize(string $id): ?string
    {
        if (strlen($id) !== self::LENGTH) {
            return null;
        }
        $id = strtoupper($id);

        return self::isValid($id) ? $id : null;
    }

    /** When the ID was generated (UTC, millisecond precision). */
    public static function timestamp(string $id): DateTimeImmutable
    {
        if (!self::isValid($id)) {
            throw new InvalidArgumentException('Not a public ID.');
        }

        $ms = 0;
        for ($i = 0; $i < 10; $i++) {
            $ms = ($ms << 5) | (int) strpos(self::ALPHABET, $id[$i]);
        }

        $at = DateTimeImmutable::createFromFormat('U.v', sprintf('%d.%03d', intdiv($ms, 1000), $ms % 1000));
        if ($at === false) {
            throw new InvalidArgumentException('Not a public ID.');
        }

        return $at->setTimezone(new DateTimeZone('UTC'));
    }

    private static function encodeTime(int $ms): string
    {
        $out = '';
        for ($i = 0; $i < 10; $i++) {
            $out = self::ALPHABET[$ms & 31] . $out;
            $ms >>= 5;
        }

        return $out;
    }

    /** 10 bytes = 80 bits = 16 characters of 5 bits. */
    private static function encodeRandom(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[(int) bindec($chunk)];
        }

        return $out;
    }

    /** Adds 1 to an 80-bit big-endian number. */
    private static function increment(string $bytes): string
    {
        for ($i = strlen($bytes) - 1; $i >= 0; $i--) {
            $value = ord($bytes[$i]) + 1;
            $bytes[$i] = chr($value & 0xFF);
            if ($value <= 0xFF) {
                return $bytes;
            }
        }

        throw new RuntimeException('Public ID randomness overflowed within one millisecond.');
    }
}
