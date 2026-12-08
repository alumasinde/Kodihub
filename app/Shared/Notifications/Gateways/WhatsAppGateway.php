<?php

declare(strict_types=1);

namespace App\Shared\Notifications\Gateways;

use App\Shared\Notifications\SendResult;
use App\Shared\Notifications\WhatsAppTemplateMessage;

/** Sends approved WhatsApp templates (and plain replies inside an open chat) and reads template state (design §18). */
interface WhatsAppGateway
{
    /** $to is E.164 (+2547…). A permanent failure means "use SMS"; a retryable one is tried again. */
    public function send(string $to, WhatsAppTemplateMessage $message): SendResult;

    /**
     * A plain text reply. Meta accepts it only within 24 hours of the person's last message
     * to us; outside that window it fails permanently and the SMS copy goes instead.
     */
    public function sendText(string $to, string $body): SendResult;

    /**
     * Every template on the WhatsApp Business account, as Meta reports it.
     *
     * @return list<array{name: string, language: string, status: string, body: string}>
     */
    public function templates(): array;
}
