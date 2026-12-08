<?php

declare(strict_types=1);

namespace App\Modules\Renewals;

use App\Shared\Notifications\ButtonPayload;
use App\Shared\Notifications\InboundRouter;
use App\Shared\Notifications\PayloadRouter;
use App\Shared\Support\Phone;

/**
 * "1" (still vacant) or "2" (taken) answers the phone's open renewal question.
 * Anything else, or a digit with no open question, is not ours: the sender
 * then gets the help reply.
 */
final class RenewalInboundRouter implements InboundRouter, PayloadRouter
{
    public function __construct(private readonly RenewalService $renewals)
    {
    }

    public function route(int $inboundId, Phone $from, string $text): bool
    {
        // "1", "1.", "1 yes" all count; "12" or "1000" do not.
        if (preg_match('/^\s*([12])(?![0-9])/', $text, $m) !== 1) {
            return false;
        }

        return $this->renewals->answerFromSms($from, $m[1] === '1' ? Renewal::VACANT : Renewal::TAKEN, $inboundId);
    }

    public function kind(): string
    {
        return ButtonPayload::RENEWAL;
    }

    /** "Still vacant" (v) or "Taken" (t) tapped on the WhatsApp question for renewal $id. */
    public function routePayload(int $inboundId, Phone $from, int $id, string $answer): bool
    {
        $mapped = ['v' => Renewal::VACANT, 't' => Renewal::TAKEN][$answer] ?? null;

        return $mapped !== null && $this->renewals->answerFromButton($from, $id, $mapped, $inboundId);
    }
}
