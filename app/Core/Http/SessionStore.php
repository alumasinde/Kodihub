<?php

declare(strict_types=1);

namespace App\Core\Http;

interface SessionStore
{
    public function newId(): string;

    /** @return array{id: string, data: array<string, mixed>}|null */
    public function read(string $id): ?array;

    /** @param array<string, mixed> $data */
    public function write(string $id, array $data, int $ttl): void;

    public function delete(string $id): void;
}
