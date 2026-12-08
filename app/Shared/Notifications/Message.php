<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

/** A rendered message on its way to a gateway. */
final class Message
{
    public function __construct(
        public readonly int $notificationId,
        public readonly string $channel,
        public readonly string $to,
        public readonly string $body,
        /** Set for WhatsApp: the approved template to send; $body is then a readable copy for logs. */
        public readonly ?WhatsAppTemplateMessage $whatsapp = null,
    ) {
    }
}
