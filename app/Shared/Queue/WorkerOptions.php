<?php

declare(strict_types=1);

namespace App\Shared\Queue;

use InvalidArgumentException;

/** How long and how hard one worker process runs. A supervisor restarts it when it stops. */
final class WorkerOptions
{
    /**
     * @param list<string> $queues Priority order.
     * @param list<int> $backoff Seconds before retry 1, 2, 3, ...; the last value repeats.
     */
    public function __construct(
        public readonly array $queues,
        public readonly int $maxAttempts = 3,
        public readonly array $backoff = [10, 60, 300],
        public readonly int $timeout = 120,
        public readonly int $retryAfter = 300,
        public readonly int $sleepSeconds = 3,
        public readonly int $maxJobs = 0,
        public readonly int $maxSeconds = 3600,
        public readonly int $memoryMb = 128,
        public readonly bool $stopWhenEmpty = false,
    ) {
        if ($queues === []) {
            throw new InvalidArgumentException('A worker needs at least one queue.');
        }
        if ($retryAfter <= $timeout) {
            // Otherwise a slow but healthy job would be picked up by a second worker.
            throw new InvalidArgumentException('retry_after must be longer than timeout.');
        }
    }

    /** Delay before the next try, after $attempts tries so far. */
    public function backoffFor(int $attempts): int
    {
        if ($this->backoff === []) {
            return 0;
        }

        return $this->backoff[min(max($attempts, 1), count($this->backoff)) - 1];
    }
}
