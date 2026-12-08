<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

use DateTimeImmutable;

/**
 * One message a person sent us on WhatsApp, as the webhook read it (design §18, W2).
 * $payload: a quick-reply button's payload (verified later, never trusted here);
 * $media: the type of a photo, voice note, location… that we do not read; null for text and taps.
 */
final class InboundWhatsApp
{
    public function __construct(
        public readonly string $providerRef,
        public readonly string $from,
        public readonly string $text,
        public readonly ?string $payload,
        public readonly ?string $media,
        public readonly DateTimeImmutable $receivedAt,
    ) {
    }
}
