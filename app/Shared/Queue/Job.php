<?php

declare(strict_types=1);

namespace App\Shared\Queue;

use DateTimeImmutable;

/** A reserved job, as a handler sees it. */
final class Job
{
    /** @param array<string, mixed> $data */
    public function __construct(
        public readonly int $id,
        public readonly string $queue,
        public readonly string $name,
        public readonly array $data,
        public readonly int $attempts,
        public readonly DateTimeImmutable $createdAt,
    ) {
    }

    /**
     * Builds the stored payload. Only the job name and plain data: never a class name.
     *
     * @param array<string, mixed> $data
     */
    public static function encodePayload(string $name, array $data): string
    {
        return json_encode(['job' => $name, 'data' => $data], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @return array{job: string, data: array<string, mixed>}
     *
     * @throws PermanentFailure on a payload that cannot be read
     */
    public static function decodePayload(string $payload): array
    {
        try {
            $decoded = json_decode($payload, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new PermanentFailure('Payload is not valid JSON.');
        }

        if (!is_array($decoded) || !is_string($decoded['job'] ?? null) || !is_array($decoded['data'] ?? null)) {
            throw new PermanentFailure('Payload has no job name or data.');
        }

        /** @var array<string, mixed> $data */
        $data = $decoded['data'];

        return ['job' => $decoded['job'], 'data' => $data];
    }

    /** Reads a string field from the data, or fails the job for good (bad data never fixes itself). */
    public function string(string $key): string
    {
        $value = $this->data[$key] ?? null;
        if (!is_string($value)) {
            throw new PermanentFailure("Job {$this->name} is missing '{$key}'.");
        }

        return $value;
    }

    public function int(string $key): int
    {
        $value = $this->data[$key] ?? null;
        if (!is_int($value)) {
            throw new PermanentFailure("Job {$this->name} is missing '{$key}'.");
        }

        return $value;
    }
}
