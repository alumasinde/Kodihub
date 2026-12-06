<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Shared\Queue\Job;
use App\Shared\Queue\JobHandler;
use App\Shared\Queue\JobRegistry;
use App\Shared\Queue\PermanentFailure;
use App\Shared\Queue\Worker;
use App\Shared\Queue\WorkerOptions;
use App\Shared\Support\FrozenClock;
use App\Shared\Support\Time;
use App\Tests\Fakes\InMemoryJobStore;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class WorkerTest extends TestCase
{
    private InMemoryJobStore $store;
    private FrozenClock $clock;

    /** @var list<string> */
    private array $ran = [];

    /** @var list<string> */
    private array $log = [];

    protected function setUp(): void
    {
        $this->store = new InMemoryJobStore();
        $this->clock = new FrozenClock('2026-12-06 09:00:00');
        $this->ran = [];
        $this->log = [];
    }

    /** @param array<string, mixed> $data */
    private function push(string $job, array $data = [], string $queue = 'default'): int
    {
        return $this->store->push($queue, Job::encodePayload($job, $data), $this->clock->now(), $this->clock->now());
    }

    private function worker(?WorkerOptions $options = null): Worker
    {
        $handlers = [
            'ok' => fn (Job $job) => $this->ran[] = "ok#{$job->id}@{$job->queue}",
            'flaky' => static fn () => throw new RuntimeException('network down'),
            'broken' => static fn () => throw new PermanentFailure('listing gone'),
            'reads' => fn (Job $job) => $this->ran[] = $job->string('upload_id'),
        ];
        $registry = new JobRegistry(
            [
                'ok' => ['handler' => 'ok'],
                'flaky' => ['handler' => 'flaky'],
                'broken' => ['handler' => 'broken'],
                'reads' => ['handler' => 'reads'],
                'once' => ['handler' => 'flaky', 'max_attempts' => 1],
            ],
            static fn (string $id): JobHandler => new class ($handlers[$id]) implements JobHandler {
                public function __construct(private readonly \Closure $run)
                {
                }

                public function handle(Job $job): void
                {
                    ($this->run)($job);
                }
            },
        );

        return new Worker(
            $this->store,
            $registry,
            $this->clock,
            $options ?? new WorkerOptions(queues: ['high', 'default'], backoff: [10, 60], stopWhenEmpty: true),
            function (string $line): void {
                $this->log[] = $line;
            },
        );
    }

    public function testSuccessfulJobIsDeleted(): void
    {
        $id = $this->push('ok');

        self::assertSame(0, $this->worker()->run());
        self::assertSame(["ok#{$id}@default"], $this->ran);
        self::assertSame([], $this->store->jobs);
        self::assertStringContainsString('done', $this->log[0]);
    }

    public function testHigherPriorityQueueGoesFirst(): void
    {
        $low = $this->push('ok');
        $high = $this->push('ok', [], 'high');

        $this->worker()->run();

        self::assertSame(["ok#{$high}@high", "ok#{$low}@default"], $this->ran);
    }

    public function testErrorsRetryWithBackoffThenFail(): void
    {
        $id = $this->push('flaky');
        $worker = $this->worker();

        // Attempt 1 fails: back in 10 s.
        self::assertTrue($worker->runNext());
        self::assertSame('2026-12-06 09:00:10', Time::toDb($this->store->jobs[$id]['available_at']));
        self::assertNull($this->store->jobs[$id]['reserved_at']);
        self::assertFalse($worker->runNext(), 'not due yet');

        // Attempt 2 fails: back in 60 s.
        $this->clock->advance('+10 seconds');
        self::assertTrue($worker->runNext());
        self::assertSame('2026-12-06 09:01:10', Time::toDb($this->store->jobs[$id]['available_at']));

        // Attempt 3 is the last: moved to failed.
        $this->clock->advance('+60 seconds');
        self::assertTrue($worker->runNext());
        self::assertSame([], $this->store->jobs);
        self::assertCount(1, $this->store->failed);
        self::assertSame(3, $this->store->failed[0]['job']->attempts);
        self::assertStringStartsWith('RuntimeException: network down at WorkerTest.php:', $this->store->failed[0]['error']);
    }

    public function testPermanentFailureSkipsRetries(): void
    {
        $this->push('broken');
        $this->worker()->run();

        self::assertCount(1, $this->store->failed);
        self::assertSame(1, $this->store->failed[0]['job']->attempts);
        self::assertStringContainsString('listing gone', $this->store->failed[0]['error']);
    }

    public function testPerJobMaxAttempts(): void
    {
        $this->push('once');
        $this->worker()->run();

        self::assertCount(1, $this->store->failed);
    }

    public function testMissingDataFailsPermanently(): void
    {
        $this->push('reads', ['wrong' => 'x']);
        $this->worker()->run();

        self::assertSame([], $this->ran);
        self::assertStringContainsString("missing 'upload_id'", $this->store->failed[0]['error']);
    }

    public function testUnknownJobFailsPermanently(): void
    {
        $this->push('nobody.handles.this');
        $this->worker()->run();

        self::assertStringContainsString("Unknown job 'nobody.handles.this'", $this->store->failed[0]['error']);
    }

    public function testCorruptPayloadFailsPermanently(): void
    {
        $this->store->push('default', '{"oops"', $this->clock->now(), $this->clock->now());
        $this->worker()->run();

        self::assertCount(1, $this->store->failed);
        self::assertStringContainsString('not valid JSON', $this->store->failed[0]['error']);
    }

    public function testCrashedWorkersJobIsPickedUpAfterRetryAfter(): void
    {
        $id = $this->push('ok');
        // A worker reserved it and died.
        $this->store->markReserved($id, $this->clock->now(), 1);
        $options = new WorkerOptions(queues: ['default'], timeout: 60, retryAfter: 300, stopWhenEmpty: true);

        $this->clock->advance('+299 seconds');
        self::assertFalse($this->worker($options)->runNext(), 'still within retry_after');

        $this->clock->advance('+1 second');
        self::assertTrue($this->worker($options)->runNext());
        self::assertSame(["ok#{$id}@default"], $this->ran);
    }

    public function testJobOutOfAttemptsAfterRepeatedCrashesFails(): void
    {
        $id = $this->push('ok');
        $this->store->markReserved($id, $this->clock->now(), 3); // crashed on every attempt
        $this->clock->advance('+1 hour');

        $this->worker()->run();

        self::assertSame([], $this->ran);
        self::assertStringContainsString('Out of attempts', $this->store->failed[0]['error']);
    }

    public function testOpenTransactionIsRolledBackAfterAFailure(): void
    {
        $this->push('broken');
        $this->worker()->run();

        self::assertSame(1, $this->store->rollbacks);
    }

    public function testMaxJobsStopsTheWorker(): void
    {
        $this->push('ok');
        $this->push('ok');
        $this->push('ok');

        $this->worker(new WorkerOptions(queues: ['default'], maxJobs: 2))->run();

        self::assertCount(2, $this->ran);
        self::assertCount(1, $this->store->jobs);
        self::assertStringContainsString('stopping: processed 2 jobs', (string) end($this->log));
    }

    public function testLogNeverContainsJobData(): void
    {
        $this->push('reads', ['upload_id' => '+254712345678']);
        $this->worker()->run();

        self::assertStringNotContainsString('+254712345678', implode("\n", $this->log));
    }

    public function testOptionsGuardAgainstDoubleRuns(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new WorkerOptions(queues: ['default'], timeout: 300, retryAfter: 300);
    }

    public function testBackoffSchedule(): void
    {
        $options = new WorkerOptions(queues: ['default'], backoff: [10, 60, 300]);

        self::assertSame([10, 60, 300, 300], [$options->backoffFor(1), $options->backoffFor(2), $options->backoffFor(3), $options->backoffFor(9)]);
    }
}
