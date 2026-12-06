<?php

declare(strict_types=1);

use App\Core\Env;

return [
    // Workers take jobs from these queues in this order (first = highest priority).
    'queues' => ['high', 'default', 'low'],
    'default_queue' => 'default',

    'max_attempts' => 3,
    // Seconds to wait before retry 1, 2, 3, ...; the last value repeats.
    'backoff' => [10, 60, 300],
    // Per-job time limit (enforced where pcntl exists, i.e. Linux production).
    'timeout' => Env::int('QUEUE_TIMEOUT', 120),
    // A reservation older than this means the worker died; the job is picked up again.
    // Must be longer than 'timeout'.
    'retry_after' => Env::int('QUEUE_RETRY_AFTER', 300),
    'max_payload_bytes' => 65536,

    // Job name => handler service id (config/services.php) and optional overrides.
    // Only names listed here can be queued or run: payloads never name a PHP class.
    'jobs' => [
        'system.heartbeat' => ['handler' => 'job.system.heartbeat', 'max_attempts' => 1],
        'notification.send' => ['handler' => 'job.notification.send', 'max_attempts' => 5],
        'notification.inbound' => ['handler' => 'job.notification.inbound'],
        'photo.process' => ['handler' => 'job.photo.process'],
        'buildings.place_distances' => ['handler' => 'job.buildings.place_distances', 'max_attempts' => 3],
    ],
];
