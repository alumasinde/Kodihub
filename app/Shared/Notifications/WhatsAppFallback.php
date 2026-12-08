<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

use App\Shared\Queue\Queue;
use App\Shared\Support\Clock;

/**
 * WhatsApp -> SMS (design §18). Used when a WhatsApp send fails for good, when Meta reports
 * "failed", and by `notifications:fallback` for messages not delivered in time. The row is
 * locked first, so a late delivery report and the sweep never both act; a message falls
 * back at most once and an SMS never falls back again.
 *
 * The SMS copy was rendered and sealed when the message was created, so it is queued as
 * is: no params are kept, and it replaces a message already counted against the daily cap.
 */
final class WhatsAppFallback
{
    public function __construct(
        private readonly NotificationRepository $repo,
        private readonly NotificationPolicy $policy,
        private readonly WhatsAppPreferences $preferences,
        private readonly QuietHours $quietHours,
        private readonly Queue $queue,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @param bool $countFailure Counts toward the "unreachable" mark (a hard failure or no delivery).
     * @return int|null The SMS notification id, or null when nothing was sent.
     */
    public function fallBack(int $id, string $reason, bool $countFailure = true): ?int
    {
        $now = $this->clock->now();

        return $this->repo->transaction(function () use ($id, $reason, $countFailure, $now): ?int {
            $row = $this->repo->lockForFallback($id);
            if ($row === null || $row['channel'] !== 'whatsapp' || !in_array($row['status'], ['queued', 'sent'], true)) {
                return null; // delivered, read, already fell back, or not WhatsApp
            }
            if ($countFailure && $row['user_id'] !== null) {
                $this->preferences->recordFailure($row['user_id'], $now);
            }
            if ($row['fallback_body'] === null) {
                $this->repo->endWhatsApp($id, $row['status'], 'failed', $reason);

                return null;
            }

            $this->repo->endWhatsApp($id, $row['status'], 'fell_back', $reason);
            $code = $row['template_code'];
            $critical = $this->policy->isCritical($code);
            if (!$critical && $this->repo->isSuppressed('sms', $row['phone'])) {
                return $this->repo->insert($row['user_id'], $row['phone'], 'sms', null, $code, 'suppressed', 'opted_out', $now, null, $id);
            }

            $smsId = $this->repo->insert($row['user_id'], $row['phone'], 'sms', null, $code, 'queued', null, $now, null, $id);
            $delay = $critical ? 0 : $this->quietHours->delaySeconds($now);
            $ttl = $this->policy->ttl($code);
            $this->queue->push(NotificationService::JOB, [
                'id' => $smsId,
                'body' => $row['fallback_body'], // already sealed
                'not_after' => $ttl > 0 ? $now->getTimestamp() + $delay + $ttl : 0,
            ], $this->policy->queue($code), $delay);

            return $smsId;
        });
    }

    /** `notifications:fallback`: WhatsApp messages with no delivery report by their due time. */
    public function sweep(int $limit = 200): int
    {
        $sent = 0;
        foreach ($this->repo->dueFallbacks($this->clock->now(), $limit) as $id) {
            if ($this->fallBack($id, 'WhatsApp not delivered in time') !== null) {
                $sent++;
            }
        }

        return $sent;
    }
}
