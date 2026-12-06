<?php

declare(strict_types=1);

namespace App\Core\Http;

final class Response
{
    /** @var list<string> Raw Set-Cookie header values. */
    private array $cookies = [];

    /** @param array<string, string> $headers */
    public function __construct(
        private string $body = '',
        private int $status = 200,
        private array $headers = [],
    ) {
    }

    public static function html(string $body, int $status = 200): self
    {
        return new self($body, $status, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    public static function text(string $body, int $status = 200): self
    {
        return new self($body, $status, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    public static function json(mixed $data, int $status = 200): self
    {
        return new self(
            json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            $status,
            ['Content-Type' => 'application/json'],
        );
    }

    public static function redirect(string $url, int $status = 303): self
    {
        return new self('', $status, ['Location' => $url]);
    }

    public static function noContent(): self
    {
        return new self('', 204);
    }

    public function withHeader(string $name, string $value): self
    {
        $this->headers[$name] = $value;

        return $this;
    }

    /** @param array{path?: string, maxAge?: int, expires?: int, secure?: bool, httpOnly?: bool, sameSite?: string} $options */
    public function withCookie(string $name, string $value, array $options = []): self
    {
        $cookie = rawurlencode($name) . '=' . rawurlencode($value)
            . '; Path=' . ($options['path'] ?? '/');

        if (!empty($options['maxAge'])) {
            $cookie .= '; Max-Age=' . (int) $options['maxAge'];
        }
        if (!empty($options['expires'])) {
            $cookie .= '; Expires=' . gmdate('D, d M Y H:i:s T', (int) $options['expires']);
        }
        if ($options['secure'] ?? false) {
            $cookie .= '; Secure';
        }
        if ($options['httpOnly'] ?? true) {
            $cookie .= '; HttpOnly';
        }
        $cookie .= '; SameSite=' . ($options['sameSite'] ?? 'Lax');

        $this->cookies[] = $cookie;

        return $this;
    }

    /** @return list<string> */
    public function cookies(): array
    {
        return $this->cookies;
    }

    public function status(): int
    {
        return $this->status;
    }

    public function body(): string
    {
        return $this->body;
    }

    /** @return array<string, string> */
    public function headers(): array
    {
        return $this->headers;
    }

    public function send(): void
    {
        http_response_code($this->status);

        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }

        foreach ($this->cookies as $cookie) {
            header('Set-Cookie: ' . $cookie, false);
        }

        echo $this->body;
    }
}
