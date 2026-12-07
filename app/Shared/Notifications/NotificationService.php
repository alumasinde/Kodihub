<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

use App\Core\Security\SecretBox;
use App\Shared\Queue\Queue;
use App\Shared\Support\Clock;
use InvalidArgumentException;

/**
 * The only way to send a message. It renders the copy, applies opt-outs, the daily cap and
 * quiet hours, writes a notifications row and queues the send in the same transaction.
 * Controllers and services never call a gateway (design §9).
 *
 *   $notifications->send(Recipient::phone($phone, $userId), 'renewal_check', ['unit' => '1BR, Ruaka']);
 */
final class NotificationService
{
    public const JOB = 'notification.send';

    public function __construct(
        private readonly NotificationRepository $repo,
        private readonly TemplateRenderer $renderer,
        private readonly NotificationPolicy $policy,
        private readonly QuietHours $quietHours,
        private readonly Queue $queue,
        private readonly SecretBox $box,
        private readonly Clock $clock,
        private readonly int $dailyCap = 5,
        private readonly int $maxSegments = 3,
        private readonly ?DevSmsFile $devFile = null,
    ) {
    }

    /**
     * SMS only for now: WhatsApp (contact_preferences) arrives in Phase 2.
     *
     * @param array<string, scalar> $params
     *
     * @throws InvalidArgumentException for an unknown template, a missing placeholder or an over-long message
     */
    public function send(Recipient $to, string $template, array $params = [], string $locale = 'en'): SendOutcome
    {
        $this->policy->assertKnown($template);
        $channel = 'sms';

        $rendered = $this->renderer->render($template, $channel, $locale, $params);
        $segments = SmsText::segments($rendered->body);
        if ($segments > $this->maxSegments) {
            throw new InvalidArgumentException("'{$template}' renders to {$segments} SMS parts; the limit is {$this->maxSegments}.");
        }

        $now = $this->clock->now();
        $phone = $to->phone->e164();
        $critical = $this->policy->isCritical($template);

        $outcome = $this->repo->transaction(function () use ($to, $template, $rendered, $channel, $phone, $critical, $now): SendOutcome {
            $reason = $critical ? null : $this->suppressionReason($channel, $phone, $now);
            $status = $reason === null ? 'queued' : 'suppressed';

            $id = $this->repo->insert($to->userId, $phone, $channel, $rendered->id, $template, $status, $reason, $now);
            if ($reason !== null) {
                return new SendOutcome($id, $status, $reason);
            }

            $delay = $critical ? 0 : $this->quietHours->delaySeconds($now);
            $ttl = $this->policy->ttl($template);

            // The body is sealed: payloads sit in the jobs table, and a login code is a secret.
            $this->queue->push(self::JOB, [
                'id' => $id,
                'body' => $this->box->seal($rendered->body),
                'not_after' => $ttl > 0 ? $now->getTimestamp() + $delay + $ttl : 0,
            ], $this->policy->queue($template), $delay);

            return new SendOutcome($id, $status, null, $delay);
        });

        $this->devFile?->write($phone, $template, $rendered->body, $params, $outcome->reason ?? $outcome->status, $outcome->delaySeconds, $now);

        return $outcome;
    }

    private function suppressionReason(string $channel, string $phone, \DateTimeImmutable $now): ?string
    {
        if ($this->repo->isSuppressed($channel, $phone)) {
            return 'opted_out';
        }

        $sent = $this->repo->countForCap($phone, $now->modify('-24 hours'), $this->policy->criticalCodes());

        return $sent >= $this->dailyCap ? 'daily_cap' : null;
    }
}
