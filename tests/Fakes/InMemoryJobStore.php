<?php

declare(strict_types=1);

namespace App\Tests\Fakes;

use App\Shared\Queue\JobStore;
use App\Shared\Queue\ReservedJob;
use DateTimeImmutable;

/** Same rules as JobRepository, in memory. */
final class InMemoryJobStore implements JobStore
{
    /** @var array<int, array{queue: string, payload: string, attempts: int, available_at: DateTimeImmutable, reserved_at: ?DateTimeImmutable, created_at: DateTimeImmutable}> */
    public array $jobs = [];

    /** @var list<array{job: ReservedJob, error: string}> */
    public array $failed = [];

    public int $rollbacks = 0;
    private int $nextId = 1;

    public function push(string $queue, string $payload, DateTimeImmutable $availableAt, DateTimeImmutable $now): int
    {
        $id = $this->nextId++;
        $this->jobs[$id] = [
            'queue' => $queue,
            'payload' => $payload,
            'attempts' => 0,
            'available_at' => $availableAt,
            'reserved_at' => null,
            'created_at' => $now,
        ];

        return $id;
    }

    public function reserve(array $queues, DateTimeImmutable $now, DateTimeImmutable $staleBefore): ?ReservedJob
    {
        ksort($this->jobs);
        foreach ($queues as $queue) {
            foreach ($this->jobs as $id => $job) {
                $free = $job['reserved_at'] === null || $job['reserved_at'] <= $staleBefore;
                if ($job['queue'] === $queue && $job['available_at'] <= $now && $free) {
                    $this->jobs[$id]['reserved_at'] = $now;
                    $this->jobs[$id]['attempts']++;

                    return new ReservedJob($id, $queue, $job['payload'], $this->jobs[$id]['attempts'], $job['created_at']);
                }
            }
        }

        return null;
    }

    public function delete(int $id): void
    {
        unset($this->jobs[$id]);
    }

    public function release(int $id, DateTimeImmutable $availableAt): void
    {
        if (isset($this->jobs[$id])) {
            $this->jobs[$id] = ['reserved_at' => null, 'available_at' => $availableAt] + $this->jobs[$id];
        }
    }

    /** Simulates a worker that reserved the job and then died. */
    public function markReserved(int $id, DateTimeImmutable $at, int $attempts): void
    {
        if (isset($this->jobs[$id])) {
            $this->jobs[$id] = ['reserved_at' => $at, 'attempts' => $attempts] + $this->jobs[$id];
        }
    }

    public function fail(ReservedJob $job, string $error, DateTimeImmutable $now): void
    {
        unset($this->jobs[$job->id]);
        $this->failed[] = ['job' => $job, 'error' => $error];
    }

    public function rollBackOpenTransaction(): void
    {
        $this->rollbacks++;
    }
}
