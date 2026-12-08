<?php

declare(strict_types=1);

namespace App\Shared\Storage;

/**
 * Where files live (design §7). The database keeps only the key and the driver id,
 * never a URL, so drivers can be switched while files of both kinds exist.
 */
interface Storage
{
    /** Code in storage_drivers: local | mysql | r2. */
    public function driver(): string;

    public function put(string $key, string $contents, string $mime): void;

    /** @throws FileNotFound */
    public function get(string $key): string;

    public function has(string $key): bool;

    /** Public URL: /files/{key} for local and MySQL, R2_PUBLIC_URL for R2 (processed photos only). */
    public function url(string $key): string;

    /** Deleting a missing key is not an error. */
    public function delete(string $key): void;
}
