<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Core\Router;
use FastRoute\Dispatcher;
use FastRoute\RouteCollector;
use PHPUnit\Framework\TestCase;

use function FastRoute\simpleDispatcher;

final class RouterTest extends TestCase
{
    public function testRoutesDispatchWithHandlerAndMiddleware(): void
    {
        $router = new Router();
        $router->get('/l/{id}', 'controller.listings@show', ['session', 'csrf']);
        $router->post('/l/{id}/report', 'controller.reports@create');

        $dispatcher = simpleDispatcher(
            static fn (RouteCollector $r) => $router->registerInto($r),
        );

        [$status, $info, $vars] = $dispatcher->dispatch('GET', '/l/abc123');

        self::assertSame(Dispatcher::FOUND, $status);
        self::assertSame('controller.listings@show', $info['handler']);
        self::assertSame(['session', 'csrf'], $info['middleware']);
        self::assertSame(['id' => 'abc123'], $vars);
    }

    public function testMissingRouteAndWrongMethod(): void
    {
        $router = new Router();
        $router->get('/only-get', 'controller.x@y');

        $dispatcher = simpleDispatcher(
            static fn (RouteCollector $r) => $router->registerInto($r),
        );

        self::assertSame(Dispatcher::NOT_FOUND, $dispatcher->dispatch('GET', '/none')[0]);

        $missed = $dispatcher->dispatch('POST', '/only-get');
        self::assertSame(Dispatcher::METHOD_NOT_ALLOWED, $missed[0]);
        self::assertSame(['GET'], $missed[1]);
    }
}
