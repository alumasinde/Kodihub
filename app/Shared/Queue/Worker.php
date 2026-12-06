<?php

declare(strict_types=1);

namespace App\Shared\Queue;

use App\Shared\Audit\AuditActor;
use App\Shared\Audit\AuditLogger;
use App\Shared\Support\Clock;
use Closure;
use Throwable;

/**
 * Takes jobs one at a time until a limit is reached, then exits so a supervisor
 * (systemd/supervisord) restarts it fresh: no memory creep, no stale connections.
 *
 * - Success: the job is deleted.
 * - Error: retried after a backoff until max attempts, then moved to failed_jobs.
 * - PermanentFailure: moved to failed_jobs at once.
 * - SIGTERM/SIGINT: the current job finishes, then the worker exits (safe deploys).
 * - Timeout (Linux): the job fails this attempt and the worker exits for a clean restart.
 */
final class Worker
{
    private bool $stopping = false;
    private int $exitCode = 0;

    /** @param (Closure(string): void)|null $log Receives one line per job; never the job data. */
    public function __construct(
        private readonly JobStore $store,
        private readonly JobRegistry $registry,
        private readonly Clock $clock,
        private readonly WorkerOptions $options,
        private readonly ?Closure $log = null,
        private readonly ?AuditLogger $audit = null,
    ) {
    }

    /** @return int Process exit code: 0 after a normal stop, 1 after a timeout. */
    public function run(): int
    {
        $this->listenForSignals();
        $startedAt = time();
        $processed = 0;

        while (!$this->stopping) {
            if ($this->runNext()) {
                $processed++;
            } elseif ($this->options->stopWhenEmpty) {
                break;
            } else {
                sleep($this->options->sleepSeconds); // a signal cuts this short
            }

            $reason = $this->limitReached($processed, $startedAt);
            if ($reason !== null) {
                $this->say("stopping: {$reason}");
                break;
            }
        }

        return $this->exitCode;
    }

    /** Claims and runs one job. False when nothing was due. */
    public function runNext(): bool
    {
        $now = $this->clock->now();
        $reserved = $this->store->reserve(
            $this->options->queues,
            $now,
            $now->modify("-{$this->options->retryAfter} seconds"),
        );
        if ($reserved === null) {
            return false;
        }

        $this->process($reserved);

        return true;
    }

    public function stop(): void
    {
        $this->stopping = true;
    }

    private function process(ReservedJob $reserved): void
    {
        $started = hrtime(true);
        $name = 'unknown';

        try {
            $payload = Job::decodePayload($reserved->payload);
            $name = $payload['job'];

            $max = $this->registry->maxAttempts($name, $this->options->maxAttempts);
            if ($reserved->attempts > $max) {
                throw new PermanentFailure("Out of attempts ({$max}): the previous run never finished (crash or timeout).");
            }

            $handler = $this->registry->handler($name);
            $job = new Job($reserved->id, $reserved->queue, $name, $payload['data'], $reserved->attempts, $reserved->createdAt);
            $this->withTimeout(static fn () => $handler->handle($job));

            $this->store->delete($reserved->id);
            $this->report($reserved, $name, 'done', $started);
        } catch (Throwable $e) {
            $this->store->rollBackOpenTransaction();
            $this->failed($reserved, $name, $e, $started);

            if ($e instanceof JobTimedOut) {
                $this->stopping = true;
                $this->exitCode = 1;
            }
        }
    }

    private function failed(ReservedJob $reserved, string $name, Throwable $e, int $started): void
    {
        $max = $this->registry->has($name) ? $this->registry->maxAttempts($name, $this->options->maxAttempts) : 1;
        $now = $this->clock->now();

        if ($e instanceof PermanentFailure || $reserved->attempts >= $max) {
            $this->store->fail($reserved, self::describe($e), $now);
            $this->report($reserved, $name, 'FAILED ' . get_class($e), $started);
            $this->auditFailure($reserved, $name, $e);

            return;
        }

        $delay = $this->options->backoffFor($reserved->attempts);
        $this->store->release($reserved->id, $now->modify("+{$delay} seconds"));
        $this->report($reserved, $name, "error, retry in {$delay}s (" . get_class($e) . ')', $started);
    }

    private function auditFailure(ReservedJob $reserved, string $name, Throwable $e): void
    {
        if ($this->audit === null) {
            return;
        }

        try {
            $this->audit->record('job.failed', 'job', (string) $reserved->id, [
                'job' => $name,
                'queue' => $reserved->queue,
                'attempts' => $reserved->attempts,
                'error' => get_class($e),
            ], AuditActor::system('worker'));
        } catch (Throwable $auditError) {
            // failed_jobs already holds the record; a broken audit write must not stop the worker.
            $this->say('audit write failed: ' . $auditError->getMessage());
        }
    }

    /** @param Closure(): void $work */
    private function withTimeout(Closure $work): void
    {
        if ($this->options->timeout <= 0 || !function_exists('pcntl_alarm')) {
            $work();

            return;
        }

        $timeout = $this->options->timeout;
        pcntl_async_signals(true);
        pcntl_signal(SIGALRM, static function () use ($timeout): void {
            throw new JobTimedOut("Job ran longer than {$timeout}s.");
        });
        pcntl_alarm($timeout);

        try {
            $work();
        } finally {
            pcntl_alarm(0);
        }
    }

    private function listenForSignals(): void
    {
        if (!function_exists('pcntl_async_signals')) {
            return;
        }

        pcntl_async_signals(true);
        $stop = function (): void {
            $this->stopping = true;
        };
        pcntl_signal(SIGTERM, $stop);
        pcntl_signal(SIGINT, $stop);
        pcntl_signal(SIGQUIT, $stop);
    }

    private function limitReached(int $processed, int $startedAt): ?string
    {
        return match (true) {
            $this->options->maxJobs > 0 && $processed >= $this->options->maxJobs => "processed {$processed} jobs",
            time() - $startedAt >= $this->options->maxSeconds => "ran {$this->options->maxSeconds}s",
            memory_get_usage(true) >= $this->options->memoryMb * 1024 * 1024 => "memory over {$this->options->memoryMb} MB",
            default => null,
        };
    }

    /** Class, message and location; no stack trace (it can hold arguments). */
    private static function describe(Throwable $e): string
    {
        return sprintf('%s: %s at %s:%d', get_class($e), $e->getMessage(), basename($e->getFile()), $e->getLine());
    }

    private function report(ReservedJob $reserved, string $name, string $status, int $started): void
    {
        $ms = intdiv(hrtime(true) - $started, 1_000_000);
        $this->say(sprintf('#%d %s [%s] %s %dms (attempt %d)', $reserved->id, $name, $reserved->queue, $status, $ms, $reserved->attempts));
    }

    private function say(string $line): void
    {
        if ($this->log !== null) {
            ($this->log)('[' . $this->clock->now()->format('Y-m-d\TH:i:s\Z') . '] ' . $line);
        }
    }
}
