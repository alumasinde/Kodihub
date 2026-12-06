<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

use DateTimeImmutable;

/** A reply as the provider delivered it, already cleaned and length-capped by the webhook. */
final class InboundSms
{
    public function __construct(
        public readonly string $providerRef,
        public readonly string $from,
        public readonly string $text,
        public readonly DateTimeImmutable $receivedAt,
    ) {
    }
}
