<?php

declare(strict_types=1);

namespace App\Modules\Alerts;

use App\Shared\Notifications\ButtonPayload;
use App\Shared\Notifications\InboundRouter;
use App\Shared\Notifications\PayloadRouter;
use App\Shared\Support\Phone;

/**
 * YES confirms the phone's newest alert sign-up (design §16, step 3). It runs after FieldOps
 * and Renewals, so a caretaker's YES to a consent ask is never taken for an alert. On WhatsApp
 * the "Yes, alert me" button (payload kind "a", the alert id) confirms that sign-up exactly.
 */
final class AlertsInboundRouter implements InboundRouter, PayloadRouter
{
    private const YES = ['YES', 'Y', 'NDIO', 'NDIYO', 'SAWA', 'OK'];

    public function __construct(private readonly AlertService $alerts)
    {
    }

    public function route(int $inboundId, Phone $from, string $text): bool
    {
        $word = explode(' ', trim($text))[0];

        return in_array($word, self::YES, true) && $this->alerts->confirm($from, $inboundId);
    }

    public function kind(): string
    {
        return ButtonPayload::ALERT;
    }

    public function routePayload(int $inboundId, Phone $from, int $id, string $answer): bool
    {
        return $answer === 'y' && $this->alerts->confirm($from, $inboundId, $id);
    }
}
