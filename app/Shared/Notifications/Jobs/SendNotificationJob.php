<?php

declare(strict_types=1);

namespace App\Shared\Notifications\Jobs;

use App\Core\Security\SecretBox;
use App\Shared\Notifications\Channel;
use App\Shared\Notifications\Message;
use App\Shared\Notifications\NotificationPolicy;
use App\Shared\Notifications\NotificationRepository;
use App\Shared\Queue\Job;
use App\Shared\Queue\JobHandler;
use App\Shared\Support\Clock;
use RuntimeException;

/**
 * 'notification.send': hands one queued message to its channel.
 * Safe to run twice: only a row still 'queued' is sent. Opt-outs are checked again here,
 * because a STOP can arrive while a message waits out quiet hours.
 */
final class SendNotificationJob implements JobHandler
{
    /** @param array<string, Channel> $channels Keyed by channel code. */
    public function __construct(
        private readonly NotificationRepository $repo,
        private readonly NotificationPolicy $policy,
        private readonly array $channels,
        private readonly SecretBox $box,
        private readonly Clock $clock,
        private readonly int $maxAttempts,
    ) {
    }

    public function handle(Job $job): void
    {
        $id = $job->int('id');
        $row = $this->repo->find($id);
        if ($row === null || $row['status'] !== 'queued') {
            return;
        }

        $now = $this->clock->now();
        $notAfter = is_int($job->data['not_after'] ?? null) ? $job->data['not_after'] : 0;
        if ($notAfter > 0 && $now->getTimestamp() > $notAfter) {
            $this->repo->close($id, 'failed', 'expired before it could be sent');

            return;
        }

        if (!$this->policy->isCritical($row['template_code']) && $this->repo->isSuppressed($row['channel'], $row['phone'])) {
            $this->repo->close($id, 'suppressed', 'opted_out');

            return;
        }

        $channel = $this->channels[$row['channel']] ?? null;
        if ($channel === null) {
            $this->repo->close($id, 'failed', "No channel '{$row['channel']}' is configured.");

            return;
        }

        try {
            $body = $this->box->open($job->string('body'));
        } catch (RuntimeException $e) {
            $this->repo->close($id, 'failed', $e->getMessage());

            return;
        }

        $result = $channel->send(new Message($id, $row['channel'], $row['phone'], $body));

        if ($result->accepted && $result->providerRef !== null) {
            $this->repo->markSent($id, $result->providerRef, $result->cost, $this->clock->now());

            return;
        }

        $error = $result->error ?? 'Gateway gave no reason.';
        if ($result->retryable && $job->attempts < $this->maxAttempts) {
            // The worker backs off and tries again; the row stays 'queued'.
            throw new RuntimeException("Not sent yet (attempt {$job->attempts}/{$this->maxAttempts}): {$error}");
        }

        $this->repo->close($id, 'failed', $error);
    }
}
