<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use App\Shared\Lookups\LookupService;
use App\Shared\Lookups\LookupTable;
use App\Shared\Support\Time;
use Closure;
use DateTimeImmutable;
use PDO;

/** lead_events rows: a renter tapped Call or WhatsApp. Visitors are a salted hash, never an IP. */
final class LeadRepository
{
    /** @param PDO|Closure(): PDO $db */
    public function __construct(
        private PDO|Closure $db,
        private readonly LookupService $lookups,
    ) {
    }

    public function record(int $listingId, string $channel, string $visitorHash, DateTimeImmutable $now): void
    {
        $this->db()->prepare(
            'INSERT INTO lead_events (listing_id, channel_id, visitor_hash, created_at) VALUES (:l, :c, :v, :now)'
        )->execute([
            'l' => $listingId,
            'c' => $this->lookups->id(LookupTable::LEAD_CHANNELS, $channel),
            'v' => $visitorHash,
            'now' => Time::toDb($now),
        ]);
    }

    /** Same visitor, listing and channel since $since: a repeat tap, not a new lead. */
    public function seenSince(int $listingId, string $channel, string $visitorHash, DateTimeImmutable $since): bool
    {
        $stmt = $this->db()->prepare(
            'SELECT EXISTS (SELECT 1 FROM lead_events
               WHERE listing_id = :l AND channel_id = :c AND visitor_hash = :v AND created_at >= :since)'
        );
        $stmt->execute([
            'l' => $listingId,
            'c' => $this->lookups->id(LookupTable::LEAD_CHANNELS, $channel),
            'v' => $visitorHash,
            'since' => Time::toDb($since),
        ]);

        return (bool) $stmt->fetchColumn();
    }

    /** The caretaker's number, only for an explicit, rate-limited reveal; null if suspended or gone. */
    public function caretakerPhone(int $listingId): ?string
    {
        $stmt = $this->db()->prepare(
            'SELECT u.phone_e164 FROM listings l
             JOIN buildings b ON b.id = l.building_id
             JOIN users u ON u.id = b.caretaker_user_id
             WHERE l.id = :id AND u.deleted_at IS NULL AND u.suspended_at IS NULL'
        );
        $stmt->execute(['id' => $listingId]);
        $phone = $stmt->fetchColumn();

        return is_string($phone) && $phone !== '' ? $phone : null;
    }

    /**
     * Distinct renters per listing since $since, for the caretaker's own listings page.
     *
     * @param list<int> $listingIds
     * @return array<int, int> listing id => renters
     */
    public function rentersPerListing(array $listingIds, DateTimeImmutable $since): array
    {
        if ($listingIds === []) {
            return [];
        }
        $marks = [];
        $params = ['since' => Time::toDb($since)];
        foreach ($listingIds as $i => $id) {
            $marks[] = ':id' . $i;
            $params['id' . $i] = $id;
        }
        $stmt = $this->db()->prepare(
            'SELECT listing_id, COUNT(DISTINCT visitor_hash) FROM lead_events
             WHERE listing_id IN (' . implode(',', $marks) . ') AND created_at >= :since
             GROUP BY listing_id'
        );
        $stmt->execute($params);

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$listingId, $count]) {
            $out[(int) $listingId] = (int) $count;
        }

        return $out;
    }

    private function db(): PDO
    {
        if ($this->db instanceof Closure) {
            $this->db = ($this->db)();
        }

        return $this->db;
    }
}
