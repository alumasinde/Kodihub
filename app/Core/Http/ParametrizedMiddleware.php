<?php

declare(strict_types=1);

namespace App\Core\Http;

/** Middleware that takes a per-route parameter: 'rate:map.api' in routes.php. */
interface ParametrizedMiddleware extends Middleware
{
    public function with(string $param): Middleware;
}
