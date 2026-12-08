<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Http\HttpException;
use App\Core\Http\Middleware;
use App\Core\Http\ParametrizedMiddleware;
use App\Core\Http\Pipeline;
use App\Core\Http\Request;
use App\Core\Http\Response;
use RuntimeException;
use Dotenv\Dotenv;
use FastRoute\Dispatcher;
use FastRoute\RouteCollector;
use Throwable;
use Twig\Environment;

use function FastRoute\cachedDispatcher;
use function FastRoute\simpleDispatcher;

final class Kernel
{
    private Config $config;
    private Container $container;
    private Dispatcher $dispatcher;

    public function __construct(private readonly string $basePath)
    {
    }

    public function basePath(): string
    {
        return $this->basePath;
    }

    public function config(): Config
    {
        return $this->config;
    }

    public function container(): Container
    {
        return $this->container;
    }

    public function boot(): void
    {
        date_default_timezone_set('UTC');

        Dotenv::createImmutable($this->basePath)->safeLoad();

        $this->config = Config::load($this->basePath . '/config');

        if ($this->config->bool('app.debug')) {
            error_reporting(E_ALL);
            ini_set('display_errors', '1');
        } else {
            // Never trust the server's php.ini: no traces, paths or SQL in a response.
            ini_set('display_errors', '0');
            ini_set('display_startup_errors', '0');
            ini_set('log_errors', '1');
        }

        $this->container = new Container();
        $this->container->instance(self::class, $this);
        $this->container->instance('kernel', $this);
        $this->container->instance('config', $this->config);

        foreach ($this->config->section('services') as $id => $factory) {
            if (is_callable($factory)) {
                $this->container->set((string) $id, $factory);
            }
        }

        $this->dispatcher = $this->buildDispatcher();
    }

    public function handle(Request $request): Response
    {
        // Twig helpers (csrf_token, csp_nonce) read state off this instance.
        $this->container->instance('request', $request);

        try {
            return (new Pipeline($this->middleware()))
                ->handle($request, fn (Request $r): Response => $this->dispatch($r));
        } catch (HttpException $e) {
            return $this->httpException($e);
        } catch (Throwable $e) {
            if ($this->config->bool('app.debug')) {
                throw $e;
            }
            error_log((string) $e);

            return $this->renderError(500);
        }
    }

    private function httpException(HttpException $e): Response
    {
        $response = $this->renderError($e->status());

        foreach ($e->headers() as $name => $value) {
            $response->withHeader($name, $value);
        }

        return $response;
    }

    /** @return list<Middleware> */
    private function middleware(): array
    {
        $global = $this->container->get('middleware.global');
        if (!is_array($global)) {
            return [];
        }

        return array_values(array_filter(
            $global,
            static fn (mixed $m): bool => $m instanceof Middleware,
        ));
    }

    private function dispatch(Request $request): Response
    {
        $route = $this->dispatcher->dispatch($request->method, $request->path);

        if ($route[0] === Dispatcher::FOUND) {
            /** @var array{handler: string, middleware: list<string>} $info */
            $info = $route[1];
            /** @var array<string, string> $vars */
            $vars = $route[2];

            $middleware = [];
            foreach ($info['middleware'] as $id) {
                // 'name' or 'name:param' (parametrized middleware, e.g. 'rate:map.api')
                [$name, $param] = array_pad(explode(':', (string) $id, 2), 2, null);

                $resolved = $this->container->get('middleware.' . $name);
                if (!$resolved instanceof Middleware) {
                    throw new RuntimeException("Middleware '{$name}' is not registered.");
                }
                if ($param !== null) {
                    if (!$resolved instanceof ParametrizedMiddleware) {
                        throw new RuntimeException("Middleware '{$name}' takes no parameter.");
                    }
                    $resolved = $resolved->with($param);
                }
                $middleware[] = $resolved;
            }

            return (new Pipeline($middleware))->handle(
                $request,
                fn (Request $r): Response => $this->call($info['handler'], $r, $vars),
            );
        }

        if ($route[0] === Dispatcher::METHOD_NOT_ALLOWED) {
            return $this->renderError(405)
                ->withHeader('Allow', implode(', ', array_unique((array) $route[1])));
        }

        return $this->renderError(404);
    }

    /** @param array<string, string> $vars */
    private function call(string $handler, Request $request, array $vars): Response
    {
        $parts = explode('@', $handler, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw new RuntimeException("Bad route handler '{$handler}'.");
        }
        [$service, $method] = $parts;

        $target = $this->container->get($service);
        if (!is_object($target) || !method_exists($target, $method)) {
            throw new RuntimeException("Route handler '{$handler}' does not resolve.");
        }

        $response = $target->{$method}($request, $vars);
        if (!$response instanceof Response) {
            throw new RuntimeException("Route handler '{$handler}' did not return a Response.");
        }

        return $response;
    }

    private function renderError(int $status): Response
    {
        $messages = [
            400 => 'Bad request.',
            401 => 'Sign in first.',
            403 => 'Not allowed.',
            404 => 'That page is not here.',
            405 => 'Method not allowed.',
            429 => 'Too many requests. Wait a moment and try again.',
            500 => 'Something went wrong.',
        ];
        $message = $messages[$status] ?? 'Error.';

        try {
            $view = $this->container->get('view');
            assert($view instanceof Environment);

            return Response::html(
                $view->render('errors/error.twig', ['status' => $status, 'message' => $message]),
                $status,
            );
        } catch (Throwable) {
            return Response::text($message, $status);
        }
    }

    private function buildDispatcher(): Dispatcher
    {
        $collect = function (RouteCollector $r): void {
            $router = new Router();

            $load = require $this->basePath . '/app/Core/routes.php';
            $load($router, $this->container);

            foreach ($this->config->section('modules') as $module => $enabled) {
                $file = $this->basePath . '/app/Modules/' . $module . '/routes.php';
                if ($enabled === true && is_file($file)) {
                    $load = require $file;
                    $load($router, $this->container);
                }
            }

            $router->registerInto($r);
        };

        if ($this->config->string('app.env') !== 'production') {
            return simpleDispatcher($collect);
        }

        $cacheDir = $this->basePath . '/var/cache';
        if (!is_dir($cacheDir)) {
            mkdir($cacheDir, 0755, true);
        }

        return cachedDispatcher($collect, ['cacheFile' => $cacheDir . '/routes.php']);
    }
}
