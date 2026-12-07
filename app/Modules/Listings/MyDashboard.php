<?php

declare(strict_types=1);

namespace App\Modules\Listings;

use DateTimeImmutable;

/**
 * The caretaker overview (design §17): sorts the caretaker's units into
 * "needs action" buckets. Pure: built from the listings already loaded, so it
 * costs no extra queries and is easy to test at the 5- and 7-day edges.
 */
final class MyDashboard
{
    /** A live unit enters "Confirm today" this many days after its last confirmation (it drops off at LIVE_DAYS). */
    public const CONFIRM_AFTER_DAYS = 5;

    /** @var array<string, list<Listing>> */
    public readonly array $buckets;

    /**
     * @param list<Listing> $listings
     * @param array<int, int> $rentersThisWeek listing id => distinct renters
     */
    public function __construct(array $listings, private readonly array $rentersThisWeek, DateTimeImmutable $now)
    {
        $due = $now->modify('-' . self::CONFIRM_AFTER_DAYS . ' days');
        $buckets = ['confirm' => [], 'live' => [], 'off' => [], 'review' => [], 'disputed' => [], 'rejected' => [], 'taken' => []];

        foreach ($listings as $l) {
            match ($l->statusCode) {
                'active' => $this->sortActive($buckets, $l, $now, $due),
                'pending_review', 'draft' => $buckets['review'][] = $l,
                'disputed' => $buckets['disputed'][] = $l,
                'rejected' => $buckets['rejected'][] = $l,
                'taken' => $buckets['taken'][] = $l,
                default => null,
            };
        }
        // Most urgent first: the unit closest to dropping off the map leads.
        usort($buckets['confirm'], static fn (Listing $a, Listing $b): int => $a->lastVerifiedAt <=> $b->lastVerifiedAt);
        $this->buckets = $buckets;
    }

    public function count(string $bucket): int
    {
        return count($this->buckets[$bucket] ?? []);
    }

    /** Units that need the caretaker to do something now. */
    public function needsAction(): int
    {
        return $this->count('confirm') + $this->count('off') + $this->count('disputed');
    }

    public function rentersThisWeek(): int
    {
        return array_sum($this->rentersThisWeek);
    }

    /** @return array<int, int> */
    public function rentersPerListing(): array
    {
        return $this->rentersThisWeek;
    }

    /** @param array<string, list<Listing>> $buckets */
    private function sortActive(array &$buckets, Listing $l, DateTimeImmutable $now, DateTimeImmutable $due): void
    {
        if (!$l->isLive($now)) {
            $buckets['off'][] = $l;

            return;
        }
        $buckets['live'][] = $l;
        if ($l->lastVerifiedAt !== null && $l->lastVerifiedAt <= $due) {
            $buckets['confirm'][] = $l;
        }
    }
}
