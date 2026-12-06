<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Core\Http\Middleware;
use App\Core\Http\Pipeline;
use App\Core\Http\Request;
use App\Core\Http\Response;
use ArrayObject;
use PHPUnit\Framework\TestCase;

final class PipelineTest extends TestCase
{
    /** Runs middleware in declaration order, then the destination. */
    public function testOrderAndShortCircuit(): void
    {
        $log = new ArrayObject();

        $tag = static function (string $name) use ($log): Middleware {
            return new class ($name, $log) implements Middleware {
                /** @param ArrayObject<int, string> $log */
                public function __construct(private string $name, private ArrayObject $log)
                {
                }

                public function handle(Request $request, callable $next): Response
                {
                    $this->log->append('in:' . $this->name);
                    $response = $next($request);
                    $this->log->append('out:' . $this->name);

                    return $response;
                }
            };
        };

        $blocker = new class implements Middleware {
            public function handle(Request $request, callable $next): Response
            {
                return Response::text('blocked', 403);
            }
        };

        $pipeline = new Pipeline([$tag('a'), $blocker, $tag('c')]);
        $response = $pipeline->handle(
            new Request('GET', '/'),
            static function () use ($log): Response {
                $log->append('destination');

                return Response::text('ok');
            },
        );

        // 'c' and the destination never run: the blocker short-circuits.
        self::assertSame(['in:a', 'out:a'], $log->getArrayCopy());
        self::assertSame(403, $response->status());
    }

    public function testEmptyPipelineGoesStraightToDestination(): void
    {
        $response = (new Pipeline([]))->handle(
            new Request('GET', '/'),
            static fn (): Response => Response::text('ok'),
        );

        self::assertSame('ok', $response->body());
    }
}
