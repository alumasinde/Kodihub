<?php

declare(strict_types=1);

use App\Core\Migration;

return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE renewals (
        id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        listing_id  BIGINT UNSIGNED   NOT NULL,
        channel_id  SMALLINT UNSIGNED NOT NULL,
        token_hash  CHAR(64)          NOT NULL,
        sent_at     DATETIME          NOT NULL,
        answered_at DATETIME          NULL,
        answer_id   SMALLINT UNSIGNED NULL,
        created_at  DATETIME          NOT NULL,
        UNIQUE KEY uq_token (token_hash),
        INDEX idx_open (listing_id, answered_at),
        CONSTRAINT fk_renewals_listing FOREIGN KEY (listing_id) REFERENCES listings (id),
        CONSTRAINT fk_renewals_channel FOREIGN KEY (channel_id) REFERENCES renewal_channels (id),
        CONSTRAINT fk_renewals_answer FOREIGN KEY (answer_id) REFERENCES renewal_answers (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS renewals');
    }
};
