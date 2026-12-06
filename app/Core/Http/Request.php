<?php

declare(strict_types=1);

namespace App\Core\Http;

use ArrayObject;

final class Request
{
    /** @var ArrayObject<string, mixed> Middleware-written request state (session, client_ip, csp_nonce). */
    public readonly ArrayObject $attributes;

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
        public readonly array $headers = [],
        public readonly array $cookies = [],
        public readonly array $server = [],
        ?ArrayObject $attributes = null,
        public readonly array $files = [],
    ) {
        $this->attributes = $attributes ?? new ArrayObject();
    }

    public static function fromGlobals(): self
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $name = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($key, 5)))));
                $headers[$name] = (string) $value;
            }
        }
        foreach (['CONTENT_TYPE' => 'Content-Type', 'CONTENT_LENGTH' => 'Content-Length'] as $key => $name) {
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
        );
    }

    public function file(string $field): ?UploadedFile
    {
        return $this->files[$field] ?? null;
    }

    public function header(string $name): ?string
    {
        return $this->headers[$name] ?? null;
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
