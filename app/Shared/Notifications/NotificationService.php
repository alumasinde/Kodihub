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
        private readonly ?WhatsAppRouting $whatsapp = null,
    ) {
    }

    /**
     * SMS, or WhatsApp for a person who chose it when the template has an approved WhatsApp
     * version (design §18). Critical templates are always SMS. A WhatsApp message carries its
     * SMS copy (sealed) so it can fall back if it is not delivered.
     *
     * @param array<string, scalar> $params
     *
     * @throws InvalidArgumentException for an unknown template, a missing placeholder or an over-long message
     */
    public function send(Recipient $to, string $template, array $params = [], string $locale = 'en'): SendOutcome
    {
        $this->policy->assertKnown($template);

        // The SMS copy is always rendered: it is the message, or the WhatsApp fallback.
        $rendered = $this->renderer->render($template, 'sms', $locale, $params);
        $segments = SmsText::segments($rendered->body);
        if ($segments > $this->maxSegments) {
            throw new InvalidArgumentException("'{$template}' renders to {$segments} SMS parts; the limit is {$this->maxSegments}.");
        }

        $now = $this->clock->now();
        $phone = $to->phone->e164();
        $critical = $this->policy->isCritical($template);
        $plan = $critical ? null : $this->whatsapp?->plan($to, $template, $locale, $params, $rendered->body, $now);
        $channel = $plan === null ? 'sms' : 'whatsapp';
        $body = $plan === null ? $rendered->body : $plan['body'];

        $outcome = $this->repo->transaction(function () use ($to, $template, $rendered, $plan, $channel, $phone, $critical, $now): SendOutcome {
            $reason = $critical ? null : $this->suppressionReason($channel, $phone, $now);
            $status = $reason === null ? 'queued' : 'suppressed';
            $fallbackBody = $plan !== null && $plan['fallback'] ? $this->box->seal($rendered->body) : null;

            $id = $this->repo->insert(
                $to->userId, $phone, $channel, $plan['template_id'] ?? $rendered->id, $template, $status, $reason, $now,
                $reason === null ? $fallbackBody : null,
            );
            if ($reason !== null) {
                return new SendOutcome($id, $status, $reason, 0, $channel);
            }

            $delay = $critical ? 0 : $this->quietHours->delaySeconds($now);
            $ttl = $this->policy->ttl($template);

            // The body is sealed: payloads sit in the jobs table, and a login code is a secret.
            $job = [
                'id' => $id,
                'body' => $this->box->seal($plan === null ? $rendered->body : $plan['body']),
                'not_after' => $ttl > 0 ? $now->getTimestamp() + $delay + $ttl : 0,
            ];
            if ($plan !== null && $plan['message'] !== null) {
                // The template and its values (a renewal link token among them) are sealed too.
                $job['whatsapp'] = $this->box->seal(json_encode($plan['message']->toArray(), JSON_THROW_ON_ERROR));
            }
            $this->queue->push(self::JOB, $job, $this->policy->queue($template), $delay);

            return new SendOutcome($id, $status, null, $delay, $channel);
        });

        $label = $channel === 'sms' ? $template : $template . ' [whatsapp]';
        $this->devFile?->write($phone, $label, $body, $params, $outcome->reason ?? $outcome->status, $outcome->delaySeconds, $now);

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
