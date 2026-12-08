<?php

declare(strict_types=1);

namespace App\Shared\Storage\R2;

use RuntimeException;

/**
 * The 'storage.r2' settings (design §7), checked before R2 is used, so a half-configured
 * setup fails at once instead of losing uploads.
 */
final class R2Config
{
    /** @param array<string, mixed> $settings */
    public function __construct(private readonly array $settings, private readonly string $env)
    {
    }

    public function string(string $key): string
    {
        $value = $this->settings[$key] ?? '';

        return is_string($value) ? trim($value) : '';
    }

    /** Set up at all (some value given): R2 files may exist even when another driver is the default. */
    public function configured(): bool
    {
        return $this->string('account_id') !== '';
    }

    /** The host the browser PUTs to (for the CSP connect-src). */
    public function apiHost(): string
    {
        return $this->string('account_id') . '.r2.cloudflarestorage.com';
    }

    /** scheme://host of R2_PUBLIC_URL (for the CSP img-src). */
    public function publicOrigin(): string
    {
        $parts = parse_url($this->string('public_url'));

        return is_array($parts) && isset($parts['scheme'], $parts['host'])
            ? $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '')
            : '';
    }

    /** @throws RuntimeException on anything that would make R2 unsafe or silently broken. */
    public function validate(): void
    {
        if (preg_match('/^[0-9a-f]{32}$/', $this->string('account_id')) !== 1) {
            throw new RuntimeException('R2_ACCOUNT_ID must be the 32-character account id from the Cloudflare dashboard.');
        }
        foreach (['access_key_id' => 'R2_ACCESS_KEY_ID', 'secret_access_key' => 'R2_SECRET_ACCESS_KEY'] as $key => $env) {
            if (strlen($this->string($key)) < 16) {
                throw new RuntimeException("{$env} is required for R2.");
            }
        }
        foreach (['bucket' => 'R2_BUCKET', 'incoming_bucket' => 'R2_INCOMING_BUCKET'] as $key => $env) {
            if (preg_match('/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/', $this->string($key)) !== 1) {
                throw new RuntimeException("{$env} must be a valid bucket name (3-63 lower-case letters, digits, -).");
            }
        }
        if ($this->string('bucket') === $this->string('incoming_bucket')) {
            throw new RuntimeException('R2_INCOMING_BUCKET must differ from R2_BUCKET: unchecked uploads are never public.');
        }
        $url = $this->string('public_url');
        $https = str_starts_with($url, 'https://');
        if ($this->publicOrigin() === '' || (!$https && $this->env === 'production') || str_contains($url, '?') || str_contains($url, '#')) {
            throw new RuntimeException('R2_PUBLIC_URL must be the photos domain, https in production (e.g. https://files.example.com).');
        }
        if (str_contains($url, '.r2.dev') && $this->env === 'production') {
            throw new RuntimeException('R2_PUBLIC_URL must be a custom domain in production, not r2.dev (rate-limited, no cache).');
        }
    }
}
