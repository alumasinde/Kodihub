<?php

declare(strict_types=1);

namespace App\Shared\Notifications\Jobs;

use App\Core\Security\SecretBox;
use App\Shared\Notifications\Channel;
use App\Shared\Notifications\Message;
use App\Shared\Notifications\NotificationPolicy;
use App\Shared\Notifications\NotificationRepository;
use App\Shared\Notifications\WhatsAppFallback;
use App\Shared\Notifications\WhatsAppTemplateMessage;
use App\Shared\Queue\Job;
use App\Shared\Queue\JobHandler;
use App\Shared\Support\Clock;
use DateInterval;
use InvalidArgumentException;
use JsonException;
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
        private readonly ?WhatsAppFallback $fallback = null,
        private readonly int $fallbackAfter = 900,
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
            // Stale either way: no SMS copy either (it would be just as late).
            $this->repo->endWhatsApp($id, 'queued', 'failed', 'expired before it could be sent');

            return;
        }

        $whatsapp = $row['channel'] === 'whatsapp';
        if (!$this->policy->isCritical($row['template_code']) && $this->repo->isSuppressed($row['channel'], $row['phone'])) {
            if ($whatsapp && $this->fallback !== null) {
                // Opted out of WhatsApp only, while this waited: the SMS copy still goes.
                $this->fallback->fallBack($id, 'opted out of WhatsApp', false);

                return;
            }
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
            $template = null;
            if ($whatsapp && isset($job->data['whatsapp'])) { // none: a plain reply in an open chat
                $data = json_decode($this->box->open($job->string('whatsapp')), true, 8, JSON_THROW_ON_ERROR);
                $template = WhatsAppTemplateMessage::fromArray(is_array($data) ? $data : []);
            }
        } catch (RuntimeException | JsonException | InvalidArgumentException $e) {
            $this->fail($id, $whatsapp, $e->getMessage());

            return;
        }

        $result = $channel->send(new Message($id, $row['channel'], $row['phone'], $body, $template));

        if ($result->accepted && $result->providerRef !== null) {
            $sentAt = $this->clock->now();
            $due = $whatsapp && $row['has_fallback'] ? $sentAt->add(new DateInterval('PT' . max(60, $this->fallbackAfter) . 'S')) : null;
            $this->repo->markSent($id, $result->providerRef, $result->cost, $sentAt, $due);

            return;
        }

        $error = $result->error ?? 'Gateway gave no reason.';
        if ($result->retryable && $job->attempts < $this->maxAttempts) {
            // The worker backs off and tries again; the row stays 'queued'.
            throw new RuntimeException("Not sent yet (attempt {$job->attempts}/{$this->maxAttempts}): {$error}");
        }

        $this->fail($id, $whatsapp, $error);
    }

    /** Failed for good. WhatsApp hands over to its SMS copy (or ends as failed when it has none). */
    private function fail(int $id, bool $whatsapp, string $error): void
    {
        if ($whatsapp && $this->fallback !== null) {
            $this->repo->setProviderError($id, $error);
            $this->fallback->fallBack($id, $error);

            return;
        }

        $this->repo->close($id, 'failed', $error);
    }
}
