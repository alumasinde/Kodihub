<?php

declare(strict_types=1);

namespace App\Core\Http;

final class Pipeline
{
    /** @param list<Middleware> $middleware In order: first entry sees the request first. */
    public function __construct(private readonly array $middleware)
    {
    }

    /** @param callable(Request): Response $destination */
    public function handle(Request $request, callable $destination): Response
    {
        $next = $destination;

        for ($i = count($this->middleware) - 1; $i >= 0; $i--) {
            $middleware = $this->middleware[$i];
            $next = static fn (Request $request): Response => $middleware->handle($request, $next);
        }

        return $next($request);
    }
}
