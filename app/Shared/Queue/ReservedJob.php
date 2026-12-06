<?php

declare(strict_types=1);

namespace App\Shared\Queue;

use DateTimeImmutable;

/** A claimed row, before its payload is trusted. The worker turns it into a Job. */
final class ReservedJob
{
    public function __construct(
        public readonly int $id,
        public readonly string $queue,
        public readonly string $payload,
        public readonly int $attempts,
        public readonly DateTimeImmutable $createdAt,
    ) {
    }
}
