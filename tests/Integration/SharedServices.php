<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Core\Security\SecretBox;
use App\Shared\Audit\AuditLogger;
use App\Shared\Lookups\LookupRepository;
use App\Shared\Lookups\LookupService;
use App\Shared\Notifications\NotificationPolicy;
use App\Shared\Notifications\NotificationRepository;
use App\Shared\Notifications\NotificationService;
use App\Shared\Notifications\QuietHours;
use App\Shared\Notifications\TemplateRenderer;
use App\Shared\Notifications\TemplateRepository;
use App\Shared\Queue\Job;
use App\Shared\Queue\JobHandler;
use App\Shared\Queue\JobRegistry;
use App\Shared\Queue\JobRepository;
use App\Shared\Queue\Queue;
use App\Shared\Support\FrozenClock;
use App\Tests\Fakes\InMemoryLookupCache;
use PDO;
use RuntimeException;

/** Real services on the test connection, as config/services.php builds them. */
trait SharedServices
{
    private static ?LookupService $sharedLookups = null;

    /** Seeded lookups never change during a run; load them once per process. */
    protected function lookups(PDO $db): LookupService
    {
        return self::$sharedLookups ??= new LookupService(new LookupRepository($this->connect()), new InMemoryLookupCache());
    }

    protected function queue(PDO $db, FrozenClock $clock): Queue
    {
        /** @var array<string, array{handler: string, max_attempts?: int}> $jobs */
        $jobs = (require dirname(__DIR__, 2) . '/config/queue.php')['jobs'];
        $registry = new JobRegistry($jobs, static fn (): JobHandler => throw new RuntimeException('not run here'));

        return new Queue(new JobRepository($db), $registry, $clock, ['high', 'default', 'low'], 'default');
    }

    protected function box(): SecretBox
    {
        return new SecretBox(str_repeat('7', 64));
    }

    protected function notifications(PDO $db, FrozenClock $clock, ?NotificationRepository $repo = null, int $cap = 5): NotificationService
    {
        /** @var array<string, string> $messages */
        $messages = require dirname(__DIR__, 2) . '/config/messages.php';

        return new NotificationService(
            $repo ?? new NotificationRepository($db, $this->lookups($db)),
            new TemplateRenderer(new TemplateRepository($db, $messages), ['app.name' => 'KodiHub']),
            $this->policy(),
            new QuietHours(21, 7),
            $this->queue($db, $clock),
            $this->box(),
            $clock,
            $cap,
        );
    }

    protected function policy(): NotificationPolicy
    {
        /** @var array<string, array{critical?: bool, queue?: string, ttl?: int}> $templates */
        $templates = (require dirname(__DIR__, 2) . '/config/notifications.php')['templates'];

        return new NotificationPolicy($templates);
    }

    protected function audit(PDO $db, FrozenClock $clock): AuditLogger
    {
        return new AuditLogger($db, $clock);
    }

    /** The newest queued job, as a handler would receive it. */
    protected function lastJob(PDO $db, int $attempts = 1): Job
    {
        $stmt = $db->prepare('SELECT id, queue, payload FROM jobs ORDER BY id DESC LIMIT 1');
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new RuntimeException('No job queued.');
        }
        $payload = Job::decodePayload((string) $row['payload']);

        return new Job((int) $row['id'], (string) $row['queue'], $payload['job'], $payload['data'], $attempts, new \DateTimeImmutable());
    }

    /** @param list<scalar> $params */
    protected static function scalar(PDO $db, string $sql, array $params = []): mixed
    {
        $stmt = $db->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchColumn();
    }

    /** A Kenyan mobile no other test or manual run has used. */
    protected static function freshPhone(): string
    {
        return '+2547' . str_pad((string) random_int(0, 99_999_999), 8, '0', STR_PAD_LEFT);
    }
}
