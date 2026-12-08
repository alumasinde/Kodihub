<?php

declare(strict_types=1);

namespace App\Shared\Storage;

/**
 * A driver the browser can upload to directly (R2), so photos never pass through PHP (design §7).
 * The server still decides the key, the type and the exact size, and checks the result.
 */
interface DirectUploads
{
    /**
     * A short-lived URL for one PUT of exactly $bytes bytes of type $mime to $key.
     *
     * @return array{method: string, url: string, headers: array<string, string>}
     */
    public function presignPut(string $key, string $mime, int $bytes, int $ttlSeconds): array;

    /**
     * What is stored at $key, or null when nothing is.
     *
     * @return array{bytes: int, mime: string}|null
     */
    public function head(string $key): ?array;
}
