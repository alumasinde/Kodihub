<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

use App\Shared\Support\Phone;

/**
 * A module that answers WhatsApp button taps of one kind (see ButtonPayload). The payload's
 * signature was already checked for the sender's phone; the router still checks that the
 * target (a renewal, a consent, an alert) is open and belongs to that phone.
 */
interface PayloadRouter
{
    /** The ButtonPayload kind this router answers. */
    public function kind(): string;

    /** True when the tap was handled (or was for something already closed: no help reply then). */
    public function routePayload(int $inboundId, Phone $from, int $id, string $answer): bool;
}
