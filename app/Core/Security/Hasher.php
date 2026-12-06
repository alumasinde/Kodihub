<?php

declare(strict_types=1);

namespace App\Core\Security;

use RuntimeException;

/** Keyed hashing for stored secrets and identifiers: login codes, ip_hash, visitor hashes. */
final class Hasher
{
    public function __construct(private readonly string $appKey)
    {
    }

    public function keyed(string $value): string
    {
        if ($this->appKey === '') {
            throw new RuntimeException('APP_KEY is empty. Run `php bin/console key:generate`.');
        }

        return hash_hmac('sha256', $value, $this->appKey);
    }

    public function verify(string $value, string $hash): bool
    {
        return hash_equals($this->keyed($value), $hash);
    }

    /** Rotates daily: same visitor, same day, same hash (privacy rule, design section 7). */
    public function visitor(string $ip, string $userAgent): string
    {
        return $this->keyed('visitor|' . $ip . '|' . $userAgent . '|' . gmdate('Y-m-d'));
    }
}
