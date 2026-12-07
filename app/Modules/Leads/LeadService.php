<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use App\Modules\Listings\Listing;
use App\Shared\Support\Clock;

/**
 * Phone reveal (design §8, M15). The number is never in the page HTML: a
 * renter taps Call/WhatsApp, the POST is rate limited per visitor and per IP,
 * and each tap is a lead event the caretaker sees as interest.
 */
final class LeadService
{
    public const CHANNELS = ['call', 'whatsapp'];
    /** Repeat taps from one renter within this window count once. */
    public const DEDUPE_HOURS = 24;

    public function __construct(
        private readonly LeadRepository $leads,
        private readonly Clock $clock,
    ) {
    }

    /** The caretaker's E.164 number, or null when the listing is not live or nobody can take calls. */
    public function reveal(Listing $listing, string $channel, string $visitorHash): ?string
    {
        $now = $this->clock->now();
        if (!in_array($channel, self::CHANNELS, true) || !$listing->isLive($now)) {
            return null;
        }
        $phone = $this->leads->caretakerPhone($listing->id);
        if ($phone === null) {
            return null; // no lead: the renter got nothing to call
        }

        if (!$this->leads->seenSince($listing->id, $channel, $visitorHash, $now->modify('-' . self::DEDUPE_HOURS . ' hours'))) {
            $this->leads->record($listing->id, $channel, $visitorHash, $now);
        }

        return $phone;
    }
}
