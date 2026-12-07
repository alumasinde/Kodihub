<?php

declare(strict_types=1);

use App\Core\Migration;

/**
 * Reports (M14, design §10 flow C).
 *   disputed_at              when two "taken" reports hid the listing; the caretaker is asked once per dispute
 *   viewing_fee_reported_at  a renter reported a viewing fee: the Free viewing badge is gone until staff clear it
 */
return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(
            'ALTER TABLE listings
                ADD COLUMN disputed_at DATETIME NULL AFTER field_verified_at,
                ADD COLUMN viewing_fee_reported_at DATETIME NULL AFTER disputed_at'
        );
        // Dispute counting: open reports per listing and reason, newest first.
        $db->exec('ALTER TABLE reports ADD INDEX idx_listing_reason (listing_id, reason_id, created_at)');
    }

    public function down(PDO $db): void
    {
        $db->exec('ALTER TABLE reports DROP INDEX idx_listing_reason');
        $db->exec('ALTER TABLE listings DROP COLUMN viewing_fee_reported_at, DROP COLUMN disputed_at');
    }
};
