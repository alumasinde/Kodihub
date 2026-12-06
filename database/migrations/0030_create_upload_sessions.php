<?php

declare(strict_types=1);

use App\Core\Migration;

return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE upload_sessions (
        id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        public_id    CHAR(26)       NOT NULL UNIQUE,
        user_id      BIGINT UNSIGNED NOT NULL,
        incoming_key VARCHAR(200)   NOT NULL UNIQUE,
        expires_at   DATETIME       NOT NULL,
        completed_at DATETIME       NULL,
        created_at   DATETIME       NOT NULL,
        INDEX idx_user (user_id),
        CONSTRAINT fk_uploads_user FOREIGN KEY (user_id) REFERENCES users (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS upload_sessions');
    }
};
