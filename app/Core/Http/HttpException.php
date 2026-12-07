<?php

declare(strict_types=1);

namespace App\Core\Http;

use RuntimeException;

/** Services and controllers throw these to abort with an HTTP status. */
final class HttpException extends RuntimeException
{
    /** @param array<string, string> $headers */
    public function __construct(
        private readonly int $status,
        string $message = '',
        private readonly array $headers = [],
    ) {
        parent::__construct($message !== '' ? $message : "HTTP {$status}");
    }

    public static function badRequest(string $message = ''): self
    {
        return new self(400, $message);
    }

    public static function unauthorized(string $message = ''): self
    {
        return new self(401, $message);
    }

    public static function forbidden(string $message = ''): self
    {
        return new self(403, $message);
    }

    public static function notFound(string $message = ''): self
    {
        return new self(404, $message);
    }

    public static function gone(string $message = ''): self
    {
        return new self(410, $message);
    }

    public static function tooMany(int $retryAfter = 60, string $message = 'Too many requests.'): self
    {
        return new self(429, $message, ['Retry-After' => (string) max(1, $retryAfter)]);
    }

    public function status(): int
    {
        return $this->status;
    }

    /** @return array<string, string> */
    public function headers(): array
    {
        return $this->headers;
    }
}
