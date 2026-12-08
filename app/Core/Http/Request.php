<?php

declare(strict_types=1);

namespace App\Core\Http;

use ArrayObject;

final class Request
{
    /** @var ArrayObject<string, mixed> Middleware-written request state (session, client_ip, csp_nonce). */
    public readonly ArrayObject $attributes;

    /** @var array<string, string> Header names are stored lowercase; header() matches case-insensitively. */
    public readonly array $headers;

    /**
     * @param array<string, string> $query
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @param array<string, string> $cookies
     * @param array<string, string> $server
     * @param ArrayObject<string, mixed>|null $attributes
     * @param array<string, UploadedFile> $files
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        public readonly array $body = [],
        array $headers = [],
        public readonly array $cookies = [],
        public readonly array $server = [],
        ?ArrayObject $attributes = null,
        public readonly array $files = [],
        /** The unparsed body, read only for JSON requests (signed webhooks); '' otherwise. */
        public readonly string $rawBody = '',
    ) {
        $normalized = [];
        foreach ($headers as $name => $value) {
            $normalized[strtolower($name)] = $value;
        }
        $this->headers = $normalized;
        $this->attributes = $attributes ?? new ArrayObject();
    }

    public static function fromGlobals(): self
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] = (string) $value;
            }
        }
        foreach (['CONTENT_TYPE' => 'content-type', 'CONTENT_LENGTH' => 'content-length'] as $key => $name) {
            if (isset($_SERVER[$key])) {
                $headers[$name] = (string) $_SERVER[$key];
            }
        }

        $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);

        return new self(
            method: strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            path: is_string($path) && $path !== '' ? $path : '/',
            query: $_GET,
            body: $_POST,
            headers: $headers,
            cookies: $_COOKIE,
            server: $_SERVER,
            files: UploadedFile::fromGlobals($_FILES),
            rawBody: self::jsonBody($headers),
        );
    }

    /** Bodies larger than this are not read (webhook payloads are a few KB). */
    public const RAW_BODY_MAX = 262144;

    /** @param array<string, string> $headers */
    private static function jsonBody(array $headers): string
    {
        if (!str_starts_with(strtolower($headers['content-type'] ?? ''), 'application/json')) {
            return '';
        }
        $stream = fopen('php://input', 'rb');
        if ($stream === false) {
            return '';
        }
        // One byte over the cap tells an oversized body apart from one exactly at it.
        $body = stream_get_contents($stream, self::RAW_BODY_MAX + 1);
        fclose($stream);

        return is_string($body) ? $body : '';
    }

    public function file(string $field): ?UploadedFile
    {
        return $this->files[$field] ?? null;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function ip(): string
    {
        return $this->server['REMOTE_ADDR'] ?? '0.0.0.0';
    }

    /** Client IP after TrustedProxy resolution; falls back to the peer address. */
    public function clientIp(): string
    {
        $ip = $this->attribute('client_ip');

        return is_string($ip) && $ip !== '' ? $ip : $this->ip();
    }

    public function withAttribute(string $key, mixed $value): self
    {
        $this->attributes[$key] = $value;

        return $this;
    }

    public function attribute(string $key, mixed $default = null): mixed
    {
        return $this->attributes[$key] ?? $default;
    }

    public function isHtmx(): bool
    {
        return $this->header('HX-Request') === 'true';
    }

    /** Single scalar field: body first, then query. */
    public function input(string $key, ?string $default = null): ?string
    {
        $value = $this->body[$key] ?? $this->query[$key] ?? null;

        return is_scalar($value) ? (string) $value : $default;
    }
}
