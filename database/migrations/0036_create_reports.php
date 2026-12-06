<?php

declare(strict_types=1);

use App\Core\Migration;

return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE reports (
        id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        listing_id   BIGINT UNSIGNED   NOT NULL,
        reason_id    SMALLINT UNSIGNED NOT NULL,
        visitor_hash CHAR(64)          NOT NULL,
        note         VARCHAR(500)      NULL,
        created_at   DATETIME          NOT NULL,
        resolved_at  DATETIME          NULL,
        resolved_by  BIGINT UNSIGNED   NULL,
        INDEX idx_open (listing_id, resolved_at),
        INDEX idx_visitor (visitor_hash),
        CONSTRAINT fk_reports_listing FOREIGN KEY (listing_id) REFERENCES listings (id),
        CONSTRAINT fk_reports_reason FOREIGN KEY (reason_id) REFERENCES report_reasons (id),
        CONSTRAINT fk_reports_resolver FOREIGN KEY (resolved_by) REFERENCES users (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS reports');
    }
};
