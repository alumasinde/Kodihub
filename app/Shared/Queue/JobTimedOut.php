<?php

declare(strict_types=1);

namespace App\Shared\Queue;

use RuntimeException;

/** Thrown inside a handler when it runs past the time limit. The worker then exits for a clean restart. */
final class JobTimedOut extends RuntimeException
{
}
