<?php

declare(strict_types=1);

namespace App\Modules\Alerts;

use DateTimeImmutable;

/** A renter who left their phone for alerts: one row per phone, no account. */
final class AlertSubscriber
{
    public function __construct(
        public readonly int $id,
        public readonly string $firstName,
        public readonly string $lastName,
        public readonly string $phoneE164,
        /** 'sms' or 'whatsapp': how they asked to be told. */
        public readonly string $channel,
        public readonly ?string $tokenHash,
        public readonly ?int $consentId,
        public readonly ?DateTimeImmutable $confirmedAt,
        public readonly ?DateTimeImmutable $confirmSentAt,
        public readonly ?DateTimeImmutable $lastAlertSentAt,
    ) {
    }

    /** "07•• ••• 678": every page shows the number like this. */
    public function maskedPhone(): string
    {
        return self::mask($this->phoneE164);
    }

    public static function mask(string $e164): string
    {
        $digits = preg_replace('/\D/', '', $e164) ?? '';
        $last = substr($digits, -3);

        return '0' . substr($digits, 3, 1) . '•• ••• ' . $last;
    }
}
