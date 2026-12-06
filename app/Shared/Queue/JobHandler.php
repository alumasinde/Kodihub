<?php

declare(strict_types=1);

namespace App\Shared\Queue;

/**
 * Runs one kind of job. Handlers must be idempotent: a job can run more than once
 * (retry after an error, or a worker that died after finishing but before deleting it).
 * Throw PermanentFailure for problems a retry cannot fix; anything else is retried.
 */
interface JobHandler
{
    public function handle(Job $job): void;
}
