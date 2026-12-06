<?php

declare(strict_types=1);

namespace App\Core;

use FastRoute\RouteCollector;

/**
 * Collects route definitions, then feeds them to FastRoute.
 * Handlers are 'service.id@method' strings so the cached dispatcher
 * can serialize them (closures would break route caching).
 */
final class Router
{
    /** @var list<array{method: string, path: string, handler: string, middleware: list<string>}> */
    private array $routes = [];

    /** @param list<string> $middleware Middleware ids; resolved as 'middleware.{id}'. */
    public function get(string $path, string $handler, array $middleware = []): void
    {
        $this->add('GET', $path, $handler, $middleware);
    }

    /** @param list<string> $middleware */
    public function post(string $path, string $handler, array $middleware = []): void
    {
        $this->add('POST', $path, $handler, $middleware);
    }

    /** @param list<string> $middleware */
    public function add(string $method, string $path, string $handler, array $middleware = []): void
    {
        $this->routes[] = [
            'method' => strtoupper($method),
            'path' => $path,
            'handler' => $handler,
            'middleware' => $middleware,
        ];
    }

    public function registerInto(RouteCollector $collector): void
    {
        foreach ($this->routes as $route) {
            $collector->addRoute($route['method'], $route['path'], [
                'handler' => $route['handler'],
                'middleware' => $route['middleware'],
            ]);
        }
    }
}
