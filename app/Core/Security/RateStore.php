<?php

declare(strict_types=1);

namespace App\Core\Security;

interface RateStore
{
    /**
     * Registers one hit for $key inside a sliding window of $windowSeconds
     * and returns the hit count still inside the window.
     */
    public function hit(string $key, int $windowSeconds): int;
}
