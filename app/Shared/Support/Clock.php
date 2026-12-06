<?php

declare(strict_types=1);

namespace App\Shared\Support;

use DateTimeImmutable;

/** Source of "now". Inject it instead of calling time() so rules can be tested. Always UTC. */
interface Clock
{
    public function now(): DateTimeImmutable;
}
