<?php

declare(strict_types=1);

namespace App\Core\Security;

final class Ip
{
    public static function inCidr(string $ip, string $cidr): bool
    {
        if (!str_contains($cidr, '/')) {
            return $ip === $cidr;
        }

        [$range, $bits] = explode('/', $cidr, 2);
        $ipBin = @inet_pton($ip);
        $rangeBin = @inet_pton($range);

        if ($ipBin === false || $rangeBin === false || strlen($ipBin) !== strlen($rangeBin)) {
            return false;
        }

        $bits = (int) $bits;
        $maxBits = strlen($ipBin) * 8;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }

        $whole = intdiv($bits, 8);
        if ($whole > 0 && substr($ipBin, 0, $whole) !== substr($rangeBin, 0, $whole)) {
            return false;
        }

        $rem = $bits % 8;
        if ($rem === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $rem)) & 0xFF;

        return (ord($ipBin[$whole]) & $mask) === (ord($rangeBin[$whole]) & $mask);
    }

    /** @param list<string> $cidrs */
    public static function inAnyCidr(string $ip, array $cidrs): bool
    {
        foreach ($cidrs as $cidr) {
            if (self::inCidr($ip, $cidr)) {
                return true;
            }
        }

        return false;
    }

    /** IPv4 stays whole; IPv6 collapses to its /64 block (design: rate-limit per /64). */
    public static function rateLimitKey(string $ip): string
    {
        $bin = @inet_pton($ip);

        if ($bin === false || strlen($bin) === 4) {
            return $ip;
        }

        $net = substr($bin, 0, 8) . str_repeat("\0", 8);
        $packed = inet_ntop($net);

        return ($packed !== false ? $packed : $ip) . '/64';
    }
}
