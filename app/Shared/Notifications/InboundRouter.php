<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

use App\Shared\Support\Phone;

/**
 * A module that understands some replies, e.g. Renewals (M13) claims "1" and "2"
 * from a phone with an open renewal. Return true when the reply was handled.
 */
interface InboundRouter
{
    public function route(int $inboundId, Phone $from, string $text): bool;
}
