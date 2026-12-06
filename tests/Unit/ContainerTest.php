<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Core\Container;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class ContainerTest extends TestCase
{
    public function testFactoryIsBuiltOnceAndMemoized(): void
    {
        $container = new Container();
        $built = 0;
        $container->set('thing', function () use (&$built): stdClass {
            $built++;

            return new stdClass();
        });

        $a = $container->get('thing');
        $b = $container->get('thing');

        self::assertSame($a, $b);
        self::assertSame(1, $built);
    }

    public function testMissingServiceThrows(): void
    {
        $this->expectException(RuntimeException::class);
        (new Container())->get('nope');
    }

    public function testInstancesAreReturnedDirectly(): void
    {
        $container = new Container();
        $service = new stdClass();
        $container->instance('ready', $service);

        self::assertSame($service, $container->get('ready'));
        self::assertTrue($container->has('ready'));
        self::assertFalse($container->has('missing'));
    }
}
