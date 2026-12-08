<?php

declare(strict_types=1);

namespace App\Shared\Storage\R2;

use App\Shared\Http\HttpClient;
use App\Shared\Http\HttpClientError;
use App\Shared\Http\HttpResponse;
use App\Shared\Storage\DirectUploads;
use App\Shared\Storage\FileNotFound;
use App\Shared\Storage\Storage;
use App\Shared\Storage\StorageKey;
use App\Shared\Support\Clock;
use InvalidArgumentException;
use RuntimeException;

/**
 * Cloudflare R2 over its S3 API (design §7), signed with SigV4, no SDK.
 *
 * Two buckets: `incoming/…` keys (unchecked user bytes) go to the private incoming bucket;
 * everything else (re-encoded `photos/…`) goes to the public bucket, served from R2_PUBLIC_URL.
 * A public custom domain exposes a whole bucket, so the two must never be the same.
 *
 * Network and 5xx errors throw RuntimeException: the queue worker retries them.
 */
final class R2Storage implements Storage, DirectUploads
{
    /** Largest object read back (an incoming photo is at most 8 MB). */
    private const MAX_READ = 16 * 1024 * 1024;
    private const INCOMING = 'incoming/';

    public function __construct(
        private readonly HttpClient $http,
        private readonly SigV4 $signer,
        private readonly Clock $clock,
        private readonly string $accountId,
        private readonly string $bucket,
        private readonly string $incomingBucket,
        private readonly string $publicUrl,
    ) {
    }

    public function driver(): string
    {
        return 'r2';
    }

    public function put(string $key, string $contents, string $mime): void
    {
        $headers = ['content-type' => $mime];
        if (!$this->isIncoming($key)) {
            $headers['cache-control'] = 'public, max-age=31536000, immutable';
        }
        $response = $this->send('PUT', $key, $headers, $contents);
        if ($response->status !== 200) {
            throw $this->error('store', $key, $response);
        }
    }

    public function get(string $key): string
    {
        $response = $this->send('GET', $key, maxBytes: self::MAX_READ);
        if ($response->status === 404) {
            throw FileNotFound::key($key);
        }
        if ($response->status !== 200) {
            throw $this->error('read', $key, $response);
        }

        return $response->body;
    }

    public function has(string $key): bool
    {
        return $this->head($key) !== null;
    }

    public function head(string $key): ?array
    {
        $response = $this->send('HEAD', $key);
        if ($response->status === 404) {
            return null;
        }
        if ($response->status !== 200) {
            throw $this->error('check', $key, $response);
        }

        return [
            'bytes' => (int) ($response->header('content-length') ?? -1),
            'mime' => strtolower(trim(explode(';', (string) $response->header('content-type'))[0])),
        ];
    }

    /** Only processed photos have a public URL; incoming files never do. */
    public function url(string $key): string
    {
        StorageKey::assertValid($key);
        if ($this->isIncoming($key)) {
            throw new InvalidArgumentException('Incoming files are never public.');
        }

        return rtrim($this->publicUrl, '/') . '/' . SigV4::encodePath($key);
    }

    public function delete(string $key): void
    {
        $response = $this->send('DELETE', $key);
        if (!in_array($response->status, [200, 204, 404], true)) {
            throw $this->error('delete', $key, $response);
        }
    }

    /**
     * Content-Type and Content-Length are signed, so R2 refuses a different type or size.
     * Browsers set Content-Length themselves, from the file.
     */
    public function presignPut(string $key, string $mime, int $bytes, int $ttlSeconds): array
    {
        if (!$this->isIncoming($key)) {
            throw new InvalidArgumentException('Browsers may only upload to incoming/ keys.');
        }
        if ($bytes < 1) {
            throw new InvalidArgumentException('An upload needs a size.');
        }

        return [
            'method' => 'PUT',
            'url' => $this->signer->presign('PUT', $this->objectUrl($key), [
                'content-type' => $mime,
                'content-length' => (string) $bytes,
            ], $ttlSeconds, $this->clock->now()),
            'headers' => ['Content-Type' => $mime],
        ];
    }

    /** @param array<string, string> $headers */
    private function send(string $method, string $key, array $headers = [], string $body = '', int $maxBytes = 1048576): HttpResponse
    {
        $url = $this->objectUrl($key);
        $signed = $this->signer->sign($method, $url, $headers, $body === '' ? SigV4::EMPTY_HASH : hash('sha256', $body), $this->clock->now());
        try {
            return $this->http->request($method, $url, $signed, $body, $maxBytes);
        } catch (HttpClientError $e) {
            throw new RuntimeException("R2 {$method} failed: " . $e->getMessage(), 0, $e);
        }
    }

    private function objectUrl(string $key): string
    {
        StorageKey::assertValid($key);
        $bucket = $this->isIncoming($key) ? $this->incomingBucket : $this->bucket;

        return "https://{$this->accountId}.r2.cloudflarestorage.com/{$bucket}/" . SigV4::encodePath($key);
    }

    private function isIncoming(string $key): bool
    {
        return str_starts_with($key, self::INCOMING);
    }

    /** R2's XML error code only (never the signed request or headers). */
    private function error(string $action, string $key, HttpResponse $response): RuntimeException
    {
        $code = preg_match('#<Code>([A-Za-z]{1,64})</Code>#', $response->body, $m) === 1 ? " {$m[1]}" : '';

        return new RuntimeException("R2 could not {$action} '{$key}': HTTP {$response->status}{$code}.");
    }
}
