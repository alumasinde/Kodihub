<?php

declare(strict_types=1);

namespace App\Shared\Queue;

use App\Shared\Support\Time;
use Closure;
use DateTimeImmutable;
use PDO;
use Throwable;

/**
 * The jobs and failed_jobs tables. Claiming uses SELECT … FOR UPDATE SKIP LOCKED
 * (MySQL 8 / MariaDB 10.6+), so any number of workers can run without taking the same job.
 * A push inside a caller's transaction commits or rolls back with it.
 */
final class JobRepository implements JobStore
{
    private const ERROR_MAX = 4000;

    /** @param PDO|Closure(): PDO $db */
    public function __construct(private PDO|Closure $db)
    {
    }

    public function push(string $queue, string $payload, DateTimeImmutable $availableAt, DateTimeImmutable $now): int
    {
        $this->db()->prepare(
            'INSERT INTO jobs (queue, payload, attempts, available_at, reserved_at, created_at)
             VALUES (:queue, :payload, 0, :available_at, NULL, :created_at)'
        )->execute([
            'queue' => $queue,
            'payload' => $payload,
            'available_at' => Time::toDb($availableAt),
            'created_at' => Time::toDb($now),
        ]);

        return (int) $this->db()->lastInsertId();
    }

    public function reserve(array $queues, DateTimeImmutable $now, DateTimeImmutable $staleBefore): ?ReservedJob
    {
        foreach ($queues as $queue) {
            $job = $this->reserveFrom($queue, $now, $staleBefore);
            if ($job !== null) {
                return $job;
            }
        }

        return null;
    }

    public function delete(int $id): void
    {
        $this->db()->prepare('DELETE FROM jobs WHERE id = :id')->execute(['id' => $id]);
    }

    public function release(int $id, DateTimeImmutable $availableAt): void
    {
        $this->db()->prepare('UPDATE jobs SET reserved_at = NULL, available_at = :at WHERE id = :id')
            ->execute(['at' => Time::toDb($availableAt), 'id' => $id]);
    }

    public function fail(ReservedJob $job, string $error, DateTimeImmutable $now): void
    {
        $name = 'unknown';
        try {
            $name = Job::decodePayload($job->payload)['job'];
        } catch (PermanentFailure) {
            // Keep the raw payload; the name stays 'unknown'.
        }

        $this->transaction(function (PDO $db) use ($job, $error, $now, $name): void {
            $db->prepare(
                'INSERT INTO failed_jobs (queue, job, payload, attempts, error, failed_at)
                 VALUES (:queue, :job, :payload, :attempts, :error, :failed_at)'
            )->execute([
                'queue' => $job->queue,
                'job' => mb_substr($name, 0, 80),
                'payload' => $job->payload,
                'attempts' => min(255, $job->attempts),
                'error' => mb_substr($error, 0, self::ERROR_MAX),
                'failed_at' => Time::toDb($now),
            ]);
            $db->prepare('DELETE FROM jobs WHERE id = :id')->execute(['id' => $job->id]);
        });
    }

    public function rollBackOpenTransaction(): void
    {
        if ($this->db instanceof PDO && $this->db->inTransaction()) {
            $this->db->rollBack();
        }
    }

    /**
     * Newest failures first, for `queue:failed`.
     *
     * @return list<array{id: int, queue: string, job: string, attempts: int, error: string, failed_at: string}>
     */
    public function failed(int $limit = 50): array
    {
        $stmt = $this->db()->prepare(
            'SELECT id, queue, job, attempts, error, failed_at FROM failed_jobs ORDER BY id DESC LIMIT :limit'
        );
        $stmt->bindValue('limit', max(1, min($limit, 500)), PDO::PARAM_INT);
        $stmt->execute();

        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'id' => (int) $row['id'],
                'queue' => (string) $row['queue'],
                'job' => (string) $row['job'],
                'attempts' => (int) $row['attempts'],
                'error' => (string) $row['error'],
                'failed_at' => (string) $row['failed_at'],
            ];
        }

        return $rows;
    }

    /** Moves one failed job back onto its queue with a fresh attempt count. False if not found. */
    public function retry(int $failedId, DateTimeImmutable $now): bool
    {
        return $this->transaction(function (PDO $db) use ($failedId, $now): bool {
            $stmt = $db->prepare('SELECT queue, payload FROM failed_jobs WHERE id = :id FOR UPDATE');
            $stmt->execute(['id' => $failedId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                return false;
            }

            $this->push((string) $row['queue'], (string) $row['payload'], $now, $now);
            $db->prepare('DELETE FROM failed_jobs WHERE id = :id')->execute(['id' => $failedId]);

            return true;
        });
    }

    /** @return list<int> */
    public function failedIds(): array
    {
        $stmt = $this->db()->query('SELECT id FROM failed_jobs ORDER BY id');

        return $stmt === false ? [] : array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * Counts per queue for `queue:stats`.
     *
     * @return array<string, array{ready: int, delayed: int, reserved: int}>
     */
    public function stats(DateTimeImmutable $now): array
    {
        $stmt = $this->db()->prepare(
            // Aliases avoid DELAYED, a reserved word on MariaDB.
            'SELECT queue,
                    SUM(reserved_at IS NULL AND available_at <= :now1) AS ready_count,
                    SUM(reserved_at IS NULL AND available_at > :now2)  AS delayed_count,
                    SUM(reserved_at IS NOT NULL)                      AS reserved_count
             FROM jobs GROUP BY queue ORDER BY queue'
        );
        $at = Time::toDb($now);
        $stmt->execute(['now1' => $at, 'now2' => $at]);

        $stats = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $stats[(string) $row['queue']] = [
                'ready' => (int) $row['ready_count'],
                'delayed' => (int) $row['delayed_count'],
                'reserved' => (int) $row['reserved_count'],
            ];
        }

        return $stats;
    }

    private function reserveFrom(string $queue, DateTimeImmutable $now, DateTimeImmutable $staleBefore): ?ReservedJob
    {
        return $this->transaction(function (PDO $db) use ($queue, $now, $staleBefore): ?ReservedJob {
            $stmt = $db->prepare(
                'SELECT id, queue, payload, attempts, created_at FROM jobs
                 WHERE queue = :queue
                   AND available_at <= :now
                   AND (reserved_at IS NULL OR reserved_at <= :stale)
                 ORDER BY id
                 LIMIT 1
                 FOR UPDATE SKIP LOCKED'
            );
            $stmt->execute(['queue' => $queue, 'now' => Time::toDb($now), 'stale' => Time::toDb($staleBefore)]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                return null;
            }

            $db->prepare('UPDATE jobs SET reserved_at = :now, attempts = attempts + 1 WHERE id = :id')
                ->execute(['now' => Time::toDb($now), 'id' => $row['id']]);

            return new ReservedJob(
                (int) $row['id'],
                (string) $row['queue'],
                (string) $row['payload'],
                (int) $row['attempts'] + 1,
                Time::fromDb((string) $row['created_at']),
            );
        });
    }

    /**
     * @template T
     * @param Closure(PDO): T $work
     * @return T
     */
    private function transaction(Closure $work): mixed
    {
        $db = $this->db();
        $db->beginTransaction();
        try {
            $result = $work($db);
            $db->commit();

            return $result;
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    private function db(): PDO
    {
        if ($this->db instanceof Closure) {
            $this->db = ($this->db)();
        }

        return $this->db;
    }
}
