<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

/** What NotificationService::send() did: queued (maybe delayed) or suppressed with a reason. */
final class SendOutcome
{
    public function __construct(
        public readonly int $notificationId,
        public readonly string $status,
        public readonly ?string $reason = null,
        public readonly int $delaySeconds = 0,
        public readonly string $channel = 'sms',
    ) {
    }

    public function queued(): bool
    {
        return $this->status === 'queued';
    }
}
