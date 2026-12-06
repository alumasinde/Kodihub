<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Shared\Queue\Job;
use App\Shared\Queue\JobHandler;
use App\Shared\Queue\JobRegistry;
use App\Shared\Queue\PermanentFailure;
use App\Shared\Queue\Queue;
use App\Shared\Support\FrozenClock;
use App\Shared\Support\Time;
use App\Tests\Fakes\InMemoryJobStore;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use stdClass;

final class QueueTest extends TestCase
{
    private InMemoryJobStore $store;
    private FrozenClock $clock;
    private Queue $queue;

    protected function setUp(): void
    {
        $this->store = new InMemoryJobStore();
        $this->clock = new FrozenClock('2026-12-06 09:00:00');
        $registry = new JobRegistry(
            ['photo.process' => ['handler' => 'h']],
            static fn (): JobHandler => new class implements JobHandler {
                public function handle(Job $job): void
                {
                }
            },
        );
        $this->queue = new Queue($this->store, $registry, $this->clock, ['high', 'default'], 'default', 200);
    }

    public function testPushStoresNameAndDataOnly(): void
    {
        $id = $this->queue->push('photo.process', ['upload_id' => 'ABC', 'n' => 3]);

        $job = $this->store->jobs[$id];
        self::assertSame('default', $job['queue']);
        self::assertSame('{"job":"photo.process","data":{"upload_id":"ABC","n":3}}', $job['payload']);
        self::assertSame('2026-12-06 09:00:00', Time::toDb($job['available_at']));
    }

    public function testDelayAndQueue(): void
    {
        $id = $this->queue->push('photo.process', [], 'high', 90);

        self::assertSame('high', $this->store->jobs[$id]['queue']);
        self::assertSame('2026-12-06 09:01:30', Time::toDb($this->store->jobs[$id]['available_at']));
    }

    public function testUnknownJobIsRefusedAtDispatch(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->queue->push('photo.proces');
    }

    public function testUnknownQueueIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->queue->push('photo.process', [], 'urgent');
    }

    public function testDelayLimits(): void
    {
        foreach ([-1, 31 * 86400] as $delay) {
            try {
                $this->queue->push('photo.process', [], null, $delay);
                self::fail("Accepted delay {$delay}");
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testObjectsAreRefusedEvenWhenNested(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->queue->push('photo.process', ['meta' => ['listing' => new stdClass()]]);
    }

    public function testOversizedPayloadIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->queue->push('photo.process', ['blob' => str_repeat('x', 500)]);
    }

    public function testPayloadDecoding(): void
    {
        self::assertSame(['job' => 'a.b', 'data' => ['x' => 1]], Job::decodePayload('{"job":"a.b","data":{"x":1}}'));

        foreach (['not json', '{"data":{}}', '{"job":"a.b"}', '{"job":["x"],"data":{}}', '"str"'] as $bad) {
            try {
                Job::decodePayload($bad);
                self::fail("Accepted payload {$bad}");
            } catch (PermanentFailure) {
                self::addToAssertionCount(1);
            }
        }
    }
}
