<?php

declare(strict_types=1);

namespace App\Shared\Queue\Jobs;

use App\Shared\Audit\AuditActor;
use App\Shared\Audit\AuditLogger;
use App\Shared\Queue\Job;
use App\Shared\Queue\JobHandler;
use App\Shared\Support\Clock;
use App\Shared\Support\Time;

/**
 * `php bin/console queue:heartbeat`: proves end to end that workers are running.
 * Writes an audit row with how long the job waited. Run by an operator, not on a schedule.
 */
final class HeartbeatJob implements JobHandler
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {
    }

    public function handle(Job $job): void
    {
        $queuedAt = Time::fromDb($job->string('queued_at'));
        $ranAt = $this->clock->now();

        $this->audit->record('system.heartbeat', 'queue', (string) $job->id, [
            'queue' => $job->queue,
            'queued_at' => Time::toDb($queuedAt),
            'ran_at' => Time::toDb($ranAt),
            'lag_seconds' => max(0, $ranAt->getTimestamp() - $queuedAt->getTimestamp()),
        ], AuditActor::system('worker'));
    }
}
