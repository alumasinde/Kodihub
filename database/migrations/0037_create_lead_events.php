<?php

declare(strict_types=1);

use App\Core\Migration;

return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE lead_events (
        id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        listing_id   BIGINT UNSIGNED   NOT NULL,
        channel_id   SMALLINT UNSIGNED NOT NULL,
        visitor_hash CHAR(64)          NOT NULL,
        created_at   DATETIME          NOT NULL,
        INDEX idx_listing (listing_id),
        INDEX idx_created (created_at),
        CONSTRAINT fk_leads_listing FOREIGN KEY (listing_id) REFERENCES listings (id),
        CONSTRAINT fk_leads_channel FOREIGN KEY (channel_id) REFERENCES lead_channels (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS lead_events');
    }
};
