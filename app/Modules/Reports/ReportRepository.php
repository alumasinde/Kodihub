<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Shared\Lookups\LookupService;
use App\Shared\Lookups\LookupTable;
use App\Shared\Support\Time;
use App\Shared\Support\Transactional;
use Closure;
use DateTimeImmutable;
use PDO;

/** reports rows: renter reports against a listing, keyed by a salted visitor hash (no PII). */
final class ReportRepository
{
    use Transactional;

    /** @param PDO|Closure(): PDO $db */
    public function __construct(
        private PDO|Closure $db,
        private readonly LookupService $lookups,
    ) {
    }

    /**
     * Locks the listing row for the report transaction and returns what the
     * dispute rules need. Null when the listing is gone.
     *
     * @return array{status: string, posted_by: ?int, caretaker: ?int}|null
     */
    public function lockListing(int $listingId): ?array
    {
        $this->db()->prepare('SELECT id FROM listings WHERE id = :id AND deleted_at IS NULL FOR UPDATE')
            ->execute(['id' => $listingId]);

        $stmt = $this->db()->prepare(
            'SELECT s.code AS status, l.posted_by, b.caretaker_user_id
             FROM listings l
             JOIN ' . LookupTable::LISTING_STATUSES . ' s ON s.id = l.status_id
             JOIN buildings b ON b.id = l.building_id
             WHERE l.id = :id AND l.deleted_at IS NULL'
        );
        $stmt->execute(['id' => $listingId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'status' => (string) $row['status'],
            'posted_by' => $row['posted_by'] === null ? null : (int) $row['posted_by'],
            'caretaker' => $row['caretaker_user_id'] === null ? null : (int) $row['caretaker_user_id'],
        ];
    }

    /** One report per listing per visitor (design §12 rate limits), whatever the reason. */
    public function hasReported(int $listingId, string $visitorHash): bool
    {
        $stmt = $this->db()->prepare('SELECT EXISTS (SELECT 1 FROM reports WHERE listing_id = :l AND visitor_hash = :v)');
        $stmt->execute(['l' => $listingId, 'v' => $visitorHash]);

        return (bool) $stmt->fetchColumn();
    }

    public function insert(int $listingId, string $reasonCode, string $visitorHash, ?string $note, DateTimeImmutable $now): int
    {
        $this->db()->prepare(
            'INSERT INTO reports (listing_id, reason_id, visitor_hash, note, created_at) VALUES (:l, :r, :v, :n, :now)'
        )->execute([
            'l' => $listingId,
            'r' => $this->lookups->id(LookupTable::REPORT_REASONS, $reasonCode),
            'v' => $visitorHash,
            'n' => $note,
            'now' => Time::toDb($now),
        ]);

        return (int) $this->db()->lastInsertId();
    }

    /** Different visitors with an open report of this reason since $since. */
    public function distinctReporters(int $listingId, string $reasonCode, DateTimeImmutable $since): int
    {
        $stmt = $this->db()->prepare(
            'SELECT COUNT(DISTINCT visitor_hash) FROM reports
             WHERE listing_id = :l AND reason_id = :r AND resolved_at IS NULL AND created_at >= :since'
        );
        $stmt->execute([
            'l' => $listingId,
            'r' => $this->lookups->id(LookupTable::REPORT_REASONS, $reasonCode),
            'since' => Time::toDb($since),
        ]);

        return (int) $stmt->fetchColumn();
    }

    /** Close the open reports of one reason, e.g. "taken" once the caretaker answered the dispute. */
    public function resolveOpen(int $listingId, string $reasonCode, ?int $resolvedBy, DateTimeImmutable $now): int
    {
        $stmt = $this->db()->prepare(
            'UPDATE reports SET resolved_at = :now, resolved_by = :by
             WHERE listing_id = :l AND reason_id = :r AND resolved_at IS NULL'
        );
        $stmt->execute([
            'now' => Time::toDb($now),
            'by' => $resolvedBy,
            'l' => $listingId,
            'r' => $this->lookups->id(LookupTable::REPORT_REASONS, $reasonCode),
        ]);

        return $stmt->rowCount();
    }

    private function db(): PDO
    {
        if ($this->db instanceof Closure) {
            $this->db = ($this->db)();
        }

        return $this->db;
    }
}
