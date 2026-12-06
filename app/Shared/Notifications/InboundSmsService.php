<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

use App\Shared\Audit\AuditActor;
use App\Shared\Audit\AuditLogger;
use App\Shared\Queue\Queue;
use App\Shared\Support\Clock;
use App\Shared\Support\Phone;

/**
 * Stores each reply once (provider_ref is unique). STOP and START take effect at once,
 * in the same transaction as the stored reply; everything else is routed by a queued job
 * so the provider gets its 200 quickly.
 */
final class InboundSmsService
{
    public const JOB = 'notification.inbound';

    public function __construct(
        private readonly NotificationRepository $repo,
        private readonly NotificationService $notifications,
        private readonly SmsKeywords $keywords,
        private readonly Queue $queue,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {
    }

    /** @return bool False when this message was already received (a provider retry). */
    public function receive(InboundSms $sms): bool
    {
        return $this->repo->transaction(function () use ($sms): bool {
            $now = $this->clock->now();
            $id = $this->repo->insertInbound('sms', $sms->from, $sms->text, $sms->providerRef, $sms->receivedAt, $now);
            if ($id === null) {
                return false;
            }

            $phone = Phone::tryParse($sms->from);
            if ($phone === null) {
                return true; // stored for the record; never answered (SMS pumping guard)
            }

            match ($this->keywords->command($sms->text)) {
                SmsKeywords::STOP => $this->optOut($id, $phone),
                SmsKeywords::START => $this->optIn($id, $phone),
                default => $this->queue->push(self::JOB, ['id' => $id], 'high'),
            };

            return true;
        });
    }

    private function optOut(int $inboundId, Phone $phone): void
    {
        $now = $this->clock->now();
        $this->repo->suppress('sms', $phone->e164(), 'stop', $now);
        $withdrawn = $this->repo->withdrawConsents($phone->e164(), 'sms', $now);

        $this->audit->record('notification.opted_out', 'inbound_message', $inboundId, [
            'phone' => $phone->e164(),
            'consents_withdrawn' => $withdrawn,
        ], AuditActor::system('sms'));

        $this->notifications->send(Recipient::phone($phone), 'opt_out');
    }

    private function optIn(int $inboundId, Phone $phone): void
    {
        $this->repo->unsuppress('sms', $phone->e164());
        $this->audit->record('notification.opted_in', 'inbound_message', $inboundId, [
            'phone' => $phone->e164(),
        ], AuditActor::system('sms'));

        $this->notifications->send(Recipient::phone($phone), 'opt_in');
    }
}
