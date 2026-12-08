<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

use App\Shared\Audit\AuditActor;
use App\Shared\Audit\AuditLogger;
use App\Shared\Queue\Queue;
use App\Shared\Support\Clock;
use App\Shared\Support\Phone;

/**
 * Stores each WhatsApp message once (the WhatsApp message id is the unique provider_ref).
 * STOP and START act at once, in the same transaction; everything else is routed by the
 * same queued job as SMS replies, so Meta gets its 200 quickly.
 *
 * STOP on WhatsApp (or ACHA, or the welcome's "Stop WhatsApp" button) stops WhatsApp only:
 * the number is suppressed on WhatsApp, accounts on it go back to SMS, and consents given
 * on WhatsApp are withdrawn. The confirmation goes by SMS, which still works.
 */
final class InboundWhatsAppService
{
    /** Older messages (Meta retrying for days) are stored but not answered. */
    private const MAX_AGE_SECONDS = 7 * 86400;

    public function __construct(
        private readonly NotificationRepository $repo,
        private readonly NotificationService $notifications,
        private readonly WhatsAppPreferences $preferences,
        private readonly SmsKeywords $keywords,
        private readonly Queue $queue,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {
    }

    /** @return bool False when this message was already received (a webhook retry). */
    public function receive(InboundWhatsApp $message): bool
    {
        return $this->repo->transaction(function () use ($message): bool {
            $now = $this->clock->now();
            $payload = $message->media !== null ? 'media:' . $message->media : $message->payload;
            $id = $this->repo->insertInbound('whatsapp', $message->from, $message->text, $message->providerRef, $message->receivedAt, $now, $payload);
            if ($id === null) {
                return false;
            }

            $phone = Phone::tryParse($message->from);
            if ($phone === null || $message->receivedAt < $now->modify('-' . self::MAX_AGE_SECONDS . ' seconds')) {
                return true; // stored for the record; never answered
            }

            $command = $message->payload === null && $message->media === null ? $this->keywords->command($message->text) : null;
            match ($command) {
                SmsKeywords::STOP => $this->stop($id, $phone),
                SmsKeywords::START => $this->start($id, $phone),
                default => $this->queue->push(InboundSmsService::JOB, ['id' => $id], 'high'),
            };

            return true;
        });
    }

    /** Also used by the welcome message's "Stop WhatsApp" button (payload router). */
    public function stop(int $inboundId, Phone $phone): void
    {
        $now = $this->clock->now();
        $this->repo->suppress('whatsapp', $phone->e164(), 'stop', $now);
        $switched = $this->preferences->optOutByPhone($phone->e164(), $now);
        $withdrawn = $this->repo->withdrawConsents($phone->e164(), 'whatsapp', $now);

        $this->audit->record('notification.whatsapp_opted_out', 'inbound_message', $inboundId, [
            'phone' => $phone->e164(),
            'accounts_switched' => $switched,
            'consents_withdrawn' => $withdrawn,
        ], AuditActor::system('whatsapp'));

        $this->notifications->send(Recipient::phone($phone), 'whatsapp_stopped');
    }

    private function start(int $inboundId, Phone $phone): void
    {
        $this->repo->unsuppress('whatsapp', $phone->e164());
        $this->audit->record('notification.whatsapp_opted_in', 'inbound_message', $inboundId, [
            'phone' => $phone->e164(),
        ], AuditActor::system('whatsapp'));

        // A plain reply in the chat they just wrote in. Reminders stay on SMS until they
        // choose WhatsApp again in their account (START lifts the block, it is not an opt-in).
        $this->notifications->send(Recipient::phone($phone), 'whatsapp_started');
    }
}
