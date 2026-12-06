<?php

declare(strict_types=1);

namespace App\Shared\Queue;

use DateTimeImmutable;

/** What the worker and dispatcher need from storage. JobRepository is the MySQL version. */
interface JobStore
{
    public function push(string $queue, string $payload, DateTimeImmutable $availableAt, DateTimeImmutable $now): int;

    /**
     * Claims the oldest due job, trying $queues in priority order. Stale reservations
     * (reserved before $staleBefore) count as free: their worker died.
     *
     * @param list<string> $queues
     */
    public function reserve(array $queues, DateTimeImmutable $now, DateTimeImmutable $staleBefore): ?ReservedJob;

    public function delete(int $id): void;

    /** Puts the job back for another attempt at $availableAt. */
    public function release(int $id, DateTimeImmutable $availableAt): void;

    /** Moves the job to failed_jobs. */
    public function fail(ReservedJob $job, string $error, DateTimeImmutable $now): void;

    /** Rolls back a transaction a handler left open, so the next job starts clean. */
    public function rollBackOpenTransaction(): void;
}
