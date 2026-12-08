<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

use App\Shared\Support\Phone;

/**
 * The "Stop WhatsApp" button on the welcome message (payload kind "w"): the same as sending
 * STOP on WhatsApp. The payload is signed for the phone it was sent to, so it stops only that
 * phone's WhatsApp, whoever taps it.
 */
final class WelcomePayloadRouter implements PayloadRouter
{
    public function __construct(private readonly InboundWhatsAppService $inbound)
    {
    }

    public function kind(): string
    {
        return ButtonPayload::WELCOME;
    }

    public function routePayload(int $inboundId, Phone $from, int $id, string $answer): bool
    {
        if ($answer !== 's') {
            return false;
        }
        $this->inbound->stop($inboundId, $from);

        return true;
    }
}
