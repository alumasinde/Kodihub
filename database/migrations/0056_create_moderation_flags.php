<?php

declare(strict_types=1);

use App\Core\Migration;

/**
 * Moderation (M16, design §8 anti-fraud #4): why a listing was pushed into
 * review — duplicate post, photo reuse across accounts. Reviewing resolves them.
 */
return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE moderation_flags (
        id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        listing_id  BIGINT UNSIGNED NOT NULL,
        code        VARCHAR(32)     NOT NULL,
        detail      VARCHAR(255)    NULL,
        created_at  DATETIME        NOT NULL,
        resolved_at DATETIME        NULL,
        resolved_by BIGINT UNSIGNED NULL,
        INDEX idx_open (resolved_at, created_at),
        INDEX idx_listing (listing_id),
        CONSTRAINT fk_mflags_listing FOREIGN KEY (listing_id) REFERENCES listings (id),
        CONSTRAINT fk_mflags_mod FOREIGN KEY (resolved_by) REFERENCES users (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS moderation_flags');
    }
};
