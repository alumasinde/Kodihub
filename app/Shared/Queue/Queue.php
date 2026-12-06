<?php

declare(strict_types=1);

namespace App\Shared\Queue;

use App\Shared\Support\Clock;
use InvalidArgumentException;

/**
 * Puts work on the queue: $queue->push('photo.process', ['upload_id' => 'ABC…']).
 * Data must be plain JSON (scalars and arrays); store ids, not whole records,
 * and never secrets: payloads sit in the database until the job runs.
 */
final class Queue
{
    private const MAX_DELAY_SECONDS = 30 * 86400;

    /** @param list<string> $queues */
    public function __construct(
        private readonly JobStore $store,
        private readonly JobRegistry $registry,
        private readonly Clock $clock,
        private readonly array $queues,
        private readonly string $defaultQueue,
        private readonly int $maxPayloadBytes = 65536,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     * @return int The job id.
     */
    public function push(string $job, array $data = [], ?string $queue = null, int $delaySeconds = 0): int
    {
        $queue ??= $this->defaultQueue;

        if (!$this->registry->has($job)) {
            throw new InvalidArgumentException("Job '{$job}' is not registered in config/queue.php.");
        }
        if (!in_array($queue, $this->queues, true)) {
            throw new InvalidArgumentException("Queue '{$queue}' is not in config/queue.php.");
        }
        if ($delaySeconds < 0 || $delaySeconds > self::MAX_DELAY_SECONDS) {
            throw new InvalidArgumentException('Delay must be between 0 and 30 days.');
        }
        self::assertPlainData($data);

        $payload = Job::encodePayload($job, $data);
        if (strlen($payload) > $this->maxPayloadBytes) {
            throw new InvalidArgumentException("Job '{$job}' payload is too large; pass ids, not records.");
        }

        $now = $this->clock->now();

        return $this->store->push($queue, $payload, $now->modify("+{$delaySeconds} seconds"), $now);
    }

    /**
     * Objects would serialize their public properties silently; refuse them.
     *
     * @param array<string, mixed> $data
     */
    private static function assertPlainData(array $data): void
    {
        array_walk_recursive($data, static function (mixed $value): void {
            if (is_object($value) || is_resource($value)) {
                throw new InvalidArgumentException('Job data must be scalars and arrays only.');
            }
        });
    }
}
