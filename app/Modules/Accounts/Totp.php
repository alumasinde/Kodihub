<?php

declare(strict_types=1);

namespace App\Modules\Accounts;

use InvalidArgumentException;

/**
 * RFC 6238 TOTP: 6 digits, 30-second step, HMAC-SHA1. Secrets are held as base32
 * (what authenticator apps show) and stored in the DB sealed with SecretBox.
 */
final class Totp
{
    private const STEP = 30;
    private const DIGITS = 6;
    private const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** New 160-bit secret in base32 — pasteable into authenticator apps. */
    public static function generateSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    /** otpauth:// URI for QR codes / manual entry in authenticator apps. */
    public static function provisioningUri(string $secret, string $account, string $issuer): string
    {
        return 'otpauth://totp/' . rawurlencode($issuer . ':' . $account)
            . '?secret=' . $secret
            . '&issuer=' . rawurlencode($issuer)
            . '&digits=' . self::DIGITS . '&period=' . self::STEP;
    }

    public static function code(string $base32Secret, int $timestamp): string
    {
        $secret = self::base32Decode($base32Secret);
        $counter = intdiv($timestamp, self::STEP);
        $bin = pack('J', $counter); // 64-bit big-endian
        $hash = hash_hmac('sha1', $bin, $secret, true);
        $offset = ord($hash[19]) & 0x0F;
        $unpacked = unpack('N', substr($hash, $offset, 4));
        $value = ($unpacked === false ? 0 : $unpacked[1]) & 0x7FFFFFFF;

        return str_pad((string) ($value % 10 ** self::DIGITS), self::DIGITS, '0', STR_PAD_LEFT);
    }

    /** Accepts the current step and one step either side (phone clocks drift). */
    public static function verify(string $base32Secret, string $code, int $timestamp): bool
    {
        return self::matchStep($base32Secret, $code, $timestamp) !== null;
    }

    /**
     * The time step (counter) the code belongs to, or null. Callers store the
     * step they accepted so the same code cannot be used twice (RFC 6238 §5.2).
     */
    public static function matchStep(string $base32Secret, string $code, int $timestamp): ?int
    {
        if (preg_match('/^\d{6}$/', $code) !== 1) {
            return null;
        }
        $now = intdiv($timestamp, self::STEP);
        foreach ([0, -1, 1] as $drift) {
            if (hash_equals(self::code($base32Secret, ($now + $drift) * self::STEP), $code)) {
                return $now + $drift;
            }
        }

        return null;
    }

    private static function base32Encode(string $raw): string
    {
        $out = '';
        $buffer = 0;
        $bits = 0;
        foreach (str_split($raw) as $byte) {
            $buffer = ($buffer << 8) | ord($byte);
            $bits += 8;
            while ($bits >= 5) {
                $out .= self::BASE32[($buffer >> ($bits - 5)) & 0x1F];
                $bits -= 5;
            }
        }
        if ($bits > 0) {
            $out .= self::BASE32[($buffer << (5 - $bits)) & 0x1F];
        }

        return $out;
    }

    private static function base32Decode(string $encoded): string
    {
        $encoded = strtoupper((string) preg_replace('/[^A-Za-z2-7]/', '', $encoded));
        $buffer = 0;
        $bits = 0;
        $out = '';
        foreach (str_split($encoded) as $char) {
            $pos = strpos(self::BASE32, $char);
            if ($pos === false) {
                throw new InvalidArgumentException('Bad base32 secret.');
            }
            $buffer = ($buffer << 5) | $pos;
            $bits += 5;
            if ($bits >= 8) {
                $out .= chr(($buffer >> ($bits - 8)) & 0xFF);
                $bits -= 8;
            }
        }

        return $out;
    }
}
