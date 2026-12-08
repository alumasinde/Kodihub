<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

use App\Shared\Audit\AuditActor;
use App\Shared\Audit\AuditLogger;
use App\Shared\Support\Clock;
use App\Shared\Support\Phone;

/**
 * "Reminders by SMS or WhatsApp" on the account page (design §18, W2).
 *
 * Choosing WhatsApp is the opt-in Meta requires: the person ticks it themselves, signed in.
 * A welcome message goes at once with a "Stop WhatsApp" button. If it cannot go by WhatsApp
 * (WhatsApp off, its template not approved yet), the choice is undone and SMS stays: nobody
 * ends up "on WhatsApp" with nothing arriving there. Choosing WhatsApp again after a STOP on
 * WhatsApp lifts that block too: the choice is newer than the STOP.
 */
final class ReminderSettings
{
    public const ON = 'whatsapp-on';
    public const SMS = 'sms-on';
    public const UNAVAILABLE = 'whatsapp-unavailable';

    public function __construct(
        private readonly WhatsAppPreferences $preferences,
        private readonly NotificationRepository $repo,
        private readonly NotificationService $notifications,
        private readonly TemplateRepository $templates,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
        private readonly bool $whatsappEnabled,
    ) {
    }

    public function whatsappEnabled(): bool
    {
        return $this->whatsappEnabled;
    }

    /** @return array{channel: string, unreachable: bool} */
    public function status(int $userId): array
    {
        return $this->preferences->status($userId, $this->clock->now());
    }

    /** @return self::ON|self::SMS|self::UNAVAILABLE */
    public function choose(int $userId, string $userPublicId, Phone $phone, string $channel, AuditActor $actor): string
    {
        $now = $this->clock->now();
        if ($channel !== 'whatsapp') {
            $this->preferences->optOut($userId, $now);
            $this->audit->record('contact.whatsapp_opt_out', 'user', $userPublicId, ['via' => 'account'], $actor);

            return self::SMS;
        }
        // Checked first: once sent, an SMS copy saying "now on WhatsApp" could not be taken back.
        if (!$this->whatsappEnabled || $this->templates->approvedWhatsApp('whatsapp_welcome', 'en') === null) {
            return self::UNAVAILABLE;
        }

        $wasStopped = $this->repo->isSuppressed('whatsapp', $phone->e164());
        $this->repo->unsuppress('whatsapp', $phone->e164());
        $this->preferences->optIn($userId, $now);

        $outcome = $this->notifications->send(Recipient::user($userId, $phone), 'whatsapp_welcome', ['ref' => $userId]);
        if ($outcome->channel !== 'whatsapp') {
            // Not possible right now: put everything back as it was.
            $this->preferences->optOut($userId, $now);
            if ($wasStopped) {
                $this->repo->suppress('whatsapp', $phone->e164(), 'stop', $now);
            }

            return self::UNAVAILABLE;
        }

        $this->audit->record('contact.whatsapp_opt_in', 'user', $userPublicId, ['via' => 'account', 'welcome' => $outcome->notificationId], $actor);

        return self::ON;
    }
}
