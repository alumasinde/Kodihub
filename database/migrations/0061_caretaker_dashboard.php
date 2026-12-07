<?php

declare(strict_types=1);

use App\Core\Migration;

/**
 * Caretaker home (design §17): a "web" renewal channel for the Still vacant /
 * Taken buttons, and the index the per-unit lead counts read
 * (listing + time window; the single-column indexes made it scan).
 */
return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec("INSERT IGNORE INTO renewal_channels (code, label, sort_order) VALUES ('web', 'Web', 30)");
        $db->exec('ALTER TABLE lead_events ADD INDEX idx_listing_created (listing_id, created_at)');
    }

    public function down(PDO $db): void
    {
        $db->exec('ALTER TABLE lead_events DROP INDEX idx_listing_created');
        // The 'web' channel stays: renewals answered on the web point at it.
    }
};
