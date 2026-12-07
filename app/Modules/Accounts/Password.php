<?php

declare(strict_types=1);

namespace App\Modules\Accounts;

/**
 * Staff passwords: Argon2id hashing and the strength rules.
 *
 * Length is what matters (NIST 800-63B): 12–128 characters, no composition
 * rules, but common and account-derived passwords are refused.
 */
final class Password
{
    public const MIN = 12;
    public const MAX = 128;

    /** A real hash of a random string: checked when there is no account, so timing does not reveal accounts. */
    private static ?string $dummy = null;

    private const COMMON = [
        'password', 'password1', 'password12', 'password123', 'password1234', 'passw0rd', 'p@ssw0rd', 'p@ssword',
        'qwerty', 'qwertyuiop', 'qwerty123', 'asdfghjkl', '1q2w3e4r5t6y', 'iloveyou', 'letmein', 'welcome',
        'welcome123', 'admin', 'admin123', 'administrator', 'changeme', 'trustno1', 'football', 'monkey',
        'dragon', 'sunshine', 'princess', 'starwars', 'whatever', 'superman', 'kenya', 'nairobi', 'kodihub',
        'jesus', 'blessed', 'mpesa', 'safaricom', '123456789012', '1234567890', '0987654321', '111111111111',
        '000000000000', '123123123123', 'abcdefghijkl', 'abc123abc123',
    ];

    public static function hash(string $password): string
    {
        return password_hash($password, PASSWORD_ARGON2ID);
    }

    public static function verify(string $password, ?string $hash): bool
    {
        if ($hash === null || $hash === '') {
            self::$dummy ??= self::hash(bin2hex(random_bytes(16)));
            password_verify($password, self::$dummy);

            return false;
        }

        return password_verify($password, $hash);
    }

    public static function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, PASSWORD_ARGON2ID);
    }

    /** Null when acceptable; otherwise the message to show. */
    public static function problem(string $password, ?string $email, string $phoneE164, string $firstName, string $lastName): ?string
    {
        $length = mb_strlen($password);
        if ($length < self::MIN) {
            return 'Use at least ' . self::MIN . ' characters. A few unrelated words works well.';
        }
        if ($length > self::MAX || strlen($password) > 4 * self::MAX) {
            return 'Use at most ' . self::MAX . ' characters.';
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $password) === 1) {
            return 'The password contains characters that cannot be typed.';
        }

        $lower = mb_strtolower($password);
        $squashed = (string) preg_replace('/[^a-z0-9@]/', '', $lower);
        if (count(array_unique(mb_str_split($lower))) < 5) {
            return 'That password repeats too few characters. Choose something less predictable.';
        }
        foreach (self::COMMON as $common) {
            if ($lower === $common || $squashed === $common || preg_replace('/\d+$/', '', $squashed) === $common) {
                return 'That password is too common. Choose something less predictable.';
            }
        }

        $personal = array_filter([
            $email !== null ? mb_strtolower((string) strstr($email, '@', true)) : '',
            substr($phoneE164, -9),
            mb_strtolower($firstName) . mb_strtolower($lastName),
        ], static fn (string $part): bool => mb_strlen($part) >= 4);
        foreach ($personal as $part) {
            if (str_contains($squashed, $part)) {
                return 'Do not build the password from your name, email or phone number.';
            }
        }

        return null;
    }

    /** Lower-cased, trimmed; null when it is not a plausible address. */
    public static function normalizeEmail(mixed $email): ?string
    {
        if (!is_string($email)) {
            return null;
        }
        $email = mb_strtolower(trim($email));
        if ($email === '' || strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        return $email;
    }
}
