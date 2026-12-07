<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Core\Http\HttpException;
use App\Modules\Accounts\UserRepository;
use App\Modules\Listings\Listing;
use App\Modules\Listings\ListingRepository;
use App\Modules\Renewals\RenewalService;
use App\Shared\Audit\AuditActor;
use App\Shared\Audit\AuditLogger;
use App\Shared\Lookups\LookupService;
use App\Shared\Lookups\LookupTable;
use App\Shared\Support\Clock;

/**
 * Renter reports (design §10 flow C).
 *  - Two "taken" reports from different visitors within 48 hours set the
 *    listing to `disputed` (off the map) and the caretaker is asked 1/2 through
 *    the renewal question (RenewalService), which settles it.
 *  - A "viewing fee" report removes the Free viewing badge.
 *  - Both cost the poster trust, once per dispute / once per listing.
 * One report per listing per visitor; every report lands for moderators.
 */
final class ReportService
{
    public const RECORDED = 'recorded';
    public const DUPLICATE = 'duplicate';
    public const DISPUTED = 'disputed';

    public const DISPUTE_REPORTS = 2;
    public const DISPUTE_WINDOW_HOURS = 48;
    public const TRUST_PENALTY = 1;

    /** Statuses the public can see and report. */
    private const REPORTABLE = ['active', 'disputed'];

    public function __construct(
        private readonly ReportRepository $reports,
        private readonly ListingRepository $listings,
        private readonly UserRepository $users,
        private readonly RenewalService $renewals,
        private readonly LookupService $lookups,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {
    }

    public function report(Listing $listing, string $reason, string $visitorHash, ?string $note, AuditActor $actor): string
    {
        if ($this->lookups->find(LookupTable::REPORT_REASONS, $reason) === null) {
            throw HttpException::badRequest('Pick a reason.');
        }
        $note = self::cleanNote($note);
        $now = $this->clock->now();

        $result = $this->reports->transaction(function () use ($listing, $reason, $visitorHash, $note, $actor, $now): array {
            // Locked: two reports racing in cannot both miss the second-report trigger.
            $state = $this->reports->lockListing($listing->id);
            if ($state === null || !in_array($state['status'], self::REPORTABLE, true)) {
                throw HttpException::notFound();
            }
            if ($this->reports->hasReported($listing->id, $visitorHash)) {
                return ['outcome' => self::DUPLICATE, 'caretaker' => null];
            }

            $reportId = $this->reports->insert($listing->id, $reason, $visitorHash, $note, $now);
            $this->audit->record('report.created', 'report', (string) $reportId, [
                'listing' => $listing->publicId,
                'reason' => $reason,
            ], $actor);

            $outcome = self::RECORDED;
            if ($reason === 'taken' && $state['status'] === 'active'
                && $this->reports->distinctReporters($listing->id, 'taken', $now->modify('-' . self::DISPUTE_WINDOW_HOURS . ' hours')) >= self::DISPUTE_REPORTS
            ) {
                $this->listings->markDisputed($listing->id, $now);
                $this->penalise($state['posted_by'], 'dispute', $listing, $actor);
                $this->audit->record('listing.disputed', 'listing', $listing->publicId, ['reports' => self::DISPUTE_REPORTS], $actor);
                $outcome = self::DISPUTED;
            }
            if ($reason === 'viewing_fee' && $this->listings->flagViewingFee($listing->id, $now)) {
                $this->penalise($state['posted_by'], 'viewing_fee', $listing, $actor);
                $this->audit->record('listing.viewing_fee_reported', 'listing', $listing->publicId, [], $actor);
            }

            return ['outcome' => $outcome, 'caretaker' => $state['caretaker']];
        });

        // After commit: the caretaker's 1/2 question (waits if another one is open for that phone).
        if ($result['outcome'] === self::DISPUTED && $result['caretaker'] !== null) {
            $this->renewals->askNext($result['caretaker']);
        }

        return $result['outcome'];
    }

    private function penalise(?int $userId, string $why, Listing $listing, AuditActor $actor): void
    {
        if ($userId === null) {
            return;
        }
        $this->users->lowerTrust($userId, self::TRUST_PENALTY, $this->clock->now());
        $this->audit->record('user.trust_lowered', 'user', (string) $userId, [
            'by' => self::TRUST_PENALTY,
            'why' => $why,
            'listing' => $listing->publicId,
        ], $actor);
    }

    /** Free text from the public: no control characters, single spaces, 500 chars. */
    private static function cleanNote(?string $note): ?string
    {
        if ($note === null) {
            return null;
        }
        $note = (string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $note);
        $note = trim((string) preg_replace('/\s+/u', ' ', $note));

        return $note === '' ? null : mb_substr($note, 0, 500);
    }
}
