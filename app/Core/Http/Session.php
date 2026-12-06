<?php

declare(strict_types=1);

namespace App\Core\Http;

/**
 * Server-side session state behind an unguessable cookie id.
 * Writes only happen when data changes, so anonymous map traffic
 * gets no cookie.
 */
final class Session
{
    private bool $dirty = false;
    private bool $destroyed = false;

    /** @param array<string, mixed> $data */
    public function __construct(
        private readonly SessionStore $store,
        private string $id,
        private array $data,
        private readonly int $ttl,
        private readonly bool $exists,
    ) {
    }

    public function id(): string
    {
        return $this->id;
    }

    /** Server-side record already existed (cookie refresh needed for sliding expiry). */
    public function existed(): bool
    {
        return $this->exists;
    }

    public function isDirty(): bool
    {
        return $this->dirty;
    }

    public function isDestroyed(): bool
    {
        return $this->destroyed;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->data);
    }

    public function set(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
        $this->dirty = true;
    }

    public function remove(string $key): void
    {
        unset($this->data[$key]);
        $this->dirty = true;
    }

    public function csrfToken(): string
    {
        $token = $this->data['_csrf'] ?? null;

        if (!is_string($token) || $token === '') {
            $token = bin2hex(random_bytes(16));
            $this->data['_csrf'] = $token;
            $this->dirty = true;
        }

        return $token;
    }

    /** New session id on privilege change (login, logout). Data is kept. */
    public function regenerate(): void
    {
        $this->store->delete($this->id);
        $this->id = $this->store->newId();
        $this->dirty = true;
    }

    public function invalidate(): void
    {
        $this->data = [];
        $this->destroyed = true;
        $this->dirty = true;
    }

    public function save(): void
    {
        if ($this->destroyed) {
            $this->store->delete($this->id);

            return;
        }

        $this->store->write($this->id, $this->data, $this->ttl);
        $this->dirty = false;
    }
}
