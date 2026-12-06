<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Queue\Job;
use App\Shared\Queue\JobHandler;
use App\Shared\Queue\JobRegistry;
use App\Shared\Queue\JobRepository;
use App\Shared\Queue\Worker;
use App\Shared\Queue\WorkerOptions;
use App\Shared\Support\FrozenClock;
use ArrayObject;
use DateTimeImmutable;

/** Each test uses its own queue name and removes its rows afterwards. */
final class JobRepositoryTest extends DatabaseTestCase
{
    private string $queue;
    private JobRepository $repo;
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        // Sorts before every real queue name. A live worker's claim scan locks the index
        // record just past its queue's range (InnoDB does this even in READ COMMITTED), which
        // would make these tests skip their own job; nothing scans past into '0…'.
        $this->queue = '0_test_' . bin2hex(random_bytes(5));
        $this->repo = new JobRepository($this->db());
        $this->now = new DateTimeImmutable('2026-12-06 09:00:00');
    }

    protected function tearDown(): void
    {
        if (isset($this->repo)) {
            $this->db()->prepare('DELETE FROM jobs WHERE queue = ?')->execute([$this->queue]);
            $this->db()->prepare('DELETE FROM failed_jobs WHERE queue = ?')->execute([$this->queue]);
        }
    }

    private function push(string $job = 'test.job', ?DateTimeImmutable $at = null): int
    {
        return $this->repo->push($this->queue, Job::encodePayload($job, ['n' => 1]), $at ?? $this->now, $this->now);
    }

    private function stale(): DateTimeImmutable
    {
        return $this->now->modify('-300 seconds');
    }

    public function testReserveClaimsOldestDueJobAndCountsTheAttempt(): void
    {
        $first = $this->push();
        $this->push();

        $job = $this->repo->reserve([$this->queue], $this->now, $this->stale());

        self::assertNotNull($job);
        self::assertSame($first, $job->id);
        self::assertSame(1, $job->attempts);
        self::assertSame(['job' => 'test.job', 'data' => ['n' => 1]], Job::decodePayload($job->payload));
    }

    public function testFutureJobsWait(): void
    {
        $this->push('test.job', $this->now->modify('+1 minute'));

        self::assertNull($this->repo->reserve([$this->queue], $this->now, $this->stale()));
        self::assertNotNull($this->repo->reserve([$this->queue], $this->now->modify('+1 minute'), $this->stale()));
    }

    public function testTwoWorkersNeverGetTheSameJob(): void
    {
        $a = $this->push();
        $b = $this->push();
        $other = new JobRepository($this->connect());

        $one = $this->repo->reserve([$this->queue], $this->now, $this->stale());
        $two = $other->reserve([$this->queue], $this->now, $this->stale());

        self::assertSame([$a, $b], [$one?->id, $two?->id]);
        self::assertNull($other->reserve([$this->queue], $this->now, $this->stale()));
    }

    public function testLockedRowIsSkippedNotWaitedFor(): void
    {
        $locked = $this->push();
        $free = $this->push();

        // Connection A holds a row lock on the first job, as a worker mid-claim would.
        $a = $this->connect();
        $a->beginTransaction();
        $a->prepare('SELECT id FROM jobs WHERE id = ? FOR UPDATE')->execute([$locked]);

        $b = $this->connect();
        $b->exec('SET SESSION innodb_lock_wait_timeout = 3');
        $started = microtime(true);
        $job = (new JobRepository($b))->reserve([$this->queue], $this->now, $this->stale());
        $elapsed = microtime(true) - $started;
        $a->rollBack();

        self::assertSame($free, $job?->id);
        self::assertLessThan(1.0, $elapsed, 'reserve waited on a lock instead of skipping it');
    }

    public function testStaleReservationIsReclaimed(): void
    {
        $id = $this->push();
        $this->repo->reserve([$this->queue], $this->now, $this->stale());

        $later = $this->now->modify('+299 seconds');
        self::assertNull($this->repo->reserve([$this->queue], $later, $later->modify('-300 seconds')));

        $later = $this->now->modify('+300 seconds');
        $again = $this->repo->reserve([$this->queue], $later, $later->modify('-300 seconds'));
        self::assertSame($id, $again?->id);
        self::assertSame(2, $again->attempts);
    }

    public function testReleaseFailAndRetry(): void
    {
        $id = $this->push();
        $job = $this->repo->reserve([$this->queue], $this->now, $this->stale());
        self::assertNotNull($job);

        $this->repo->release($id, $this->now->modify('+10 seconds'));
        self::assertNull($this->repo->reserve([$this->queue], $this->now, $this->stale()));
        $job = $this->repo->reserve([$this->queue], $this->now->modify('+10 seconds'), $this->stale());
        self::assertNotNull($job);

        $this->repo->fail($job, 'RuntimeException: boom', $this->now);
        $stmt = $this->db()->prepare('SELECT COUNT(*) FROM jobs WHERE queue = ?');
        $stmt->execute([$this->queue]);
        self::assertSame(0, (int) $stmt->fetchColumn());

        $failed = array_values(array_filter($this->repo->failed(), fn (array $f): bool => $f['queue'] === $this->queue));
        self::assertCount(1, $failed);
        self::assertSame('test.job', $failed[0]['job']);
        self::assertSame(2, $failed[0]['attempts']);
        self::assertSame('RuntimeException: boom', $failed[0]['error']);

        self::assertTrue($this->repo->retry($failed[0]['id'], $this->now));
        self::assertFalse($this->repo->retry($failed[0]['id'], $this->now));
        $back = $this->repo->reserve([$this->queue], $this->now, $this->stale());
        self::assertSame(1, $back?->attempts, 'a retried job starts counting again');
    }

    public function testStatsCountsReadyDelayedAndReserved(): void
    {
        $this->push();
        $this->push();
        $this->push('test.job', $this->now->modify('+1 hour'));
        $this->repo->reserve([$this->queue], $this->now, $this->stale());

        self::assertSame(['ready' => 1, 'delayed' => 1, 'reserved' => 1], $this->repo->stats($this->now)[$this->queue] ?? null);
    }

    public function testPushJoinsTheCallersTransaction(): void
    {
        $this->db()->beginTransaction();
        $this->push();
        $this->db()->rollBack();

        self::assertNull($this->repo->reserve([$this->queue], $this->now, $this->stale()));
    }

    public function testWorkerRunsAQueuedJobEndToEnd(): void
    {
        /** @var ArrayObject<int, int> $seen */
        $seen = new ArrayObject();
        $id = $this->push('test.job');
        $registry = new JobRegistry(['test.job' => ['handler' => 'h']], static fn (): JobHandler => new class ($seen) implements JobHandler {
            /** @param ArrayObject<int, int> $seen */
            public function __construct(private readonly ArrayObject $seen)
            {
            }

            public function handle(Job $job): void
            {
                $this->seen[] = $job->int('n');
            }
        });

        $worker = new Worker($this->repo, $registry, new FrozenClock($this->now), new WorkerOptions(queues: [$this->queue], stopWhenEmpty: true));

        self::assertSame(0, $worker->run());
        self::assertSame([1], $seen->getArrayCopy());
        self::assertNull($this->repo->reserve([$this->queue], $this->now, $this->stale()), "job #{$id} should be gone");
    }
}
