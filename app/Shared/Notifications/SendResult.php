<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

/** What a gateway said. A retryable failure is tried again by the queue; a permanent one is not. */
final class SendResult
{
    private function __construct(
        public readonly bool $accepted,
        public readonly ?string $providerRef,
        public readonly ?string $cost,
        public readonly ?string $error,
        public readonly bool $retryable,
    ) {
    }

    /** @param string|null $cost Decimal string in KES, e.g. '0.8000'. */
    public static function sent(string $providerRef, ?string $cost = null): self
    {
        return new self(true, $providerRef, $cost, null, false);
    }

    public static function failed(string $error): self
    {
        return new self(false, null, null, $error, false);
    }

    public static function retryLater(string $error): self
    {
        return new self(false, null, null, $error, true);
    }
}
