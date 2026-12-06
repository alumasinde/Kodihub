<?php

declare(strict_types=1);

namespace App\Shared\Queue;

use RuntimeException;

/** Fails the job at once, with no retries: bad data, unknown job, missing record. */
class PermanentFailure extends RuntimeException
{
}
