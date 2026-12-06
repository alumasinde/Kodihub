<?php

declare(strict_types=1);

namespace App\Shared\Support;

/**
 * A Kenyan mobile number in E.164 form (+2547XXXXXXXX or +2541XXXXXXXX).
 * Only +254 mobiles are accepted: this blocks SMS pumping to foreign and premium numbers.
 * There is no __toString on purpose: callers pick e164() for storage or masked() for logs.
 */
final class Phone
{
    private const MAX_INPUT = 32;

    private function __construct(private readonly string $e164)
    {
    }

    /** Accepts common ways people type numbers: 0712 345 678, 712345678, 254712345678, +254 712-345-678. */
    public static function parse(string $input): self
    {
        if (strlen($input) > self::MAX_INPUT) {
            throw InvalidPhone::make();
        }

        // Copy-paste often brings non-breaking spaces.
        $input = trim(str_replace("\u{00A0}", ' ', $input));

        // Digits and common separators only, with at most one leading +.
        if (preg_match('/^\+?[0-9 ().\-]+$/', $input) !== 1) {
            throw InvalidPhone::make();
        }

        $digits = (string) preg_replace('/\D/', '', $input);
        $national = self::nationalDigits($digits, str_starts_with($input, '+'));

        if ($national === null || preg_match('/^[17]\d{8}$/', $national) !== 1) {
            throw InvalidPhone::make();
        }

        return new self('+254' . $national);
    }

    public static function tryParse(?string $input): ?self
    {
        if ($input === null || $input === '') {
            return null;
        }

        try {
            return self::parse($input);
        } catch (InvalidPhone) {
            return null;
        }
    }

    /** For storage and provider APIs: +254712345678. */
    public function e164(): string
    {
        return $this->e164;
    }

    /** For display to the owner of the number: 0712 345 678. */
    public function national(): string
    {
        $n = '0' . substr($this->e164, 4);

        return substr($n, 0, 4) . ' ' . substr($n, 4, 3) . ' ' . substr($n, 7);
    }

    /** For logs and support screens: +2547*****678. */
    public function masked(): string
    {
        return substr($this->e164, 0, 5) . str_repeat('*', 5) . substr($this->e164, -3);
    }

    public function equals(self $other): bool
    {
        return $this->e164 === $other->e164;
    }

    /** Strips the country code or trunk 0 and returns the 9 national digits, or null. */
    private static function nationalDigits(string $digits, bool $hadPlus): ?string
    {
        if ($hadPlus) {
            if (!str_starts_with($digits, '254')) {
                return null; // foreign number
            }
            $digits = substr($digits, 3);
        } elseif (str_starts_with($digits, '00254')) {
            $digits = substr($digits, 5);
        } elseif (strlen($digits) === 12 && str_starts_with($digits, '254')) {
            $digits = substr($digits, 3);
        }

        // "+254 0712..." and "0712..." both carry the trunk 0.
        if (strlen($digits) === 10 && $digits[0] === '0') {
            $digits = substr($digits, 1);
        }

        return strlen($digits) === 9 ? $digits : null;
    }
}
