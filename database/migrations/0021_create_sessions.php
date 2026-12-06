<?php

declare(strict_types=1);

use App\Core\Migration;

return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE sessions (
        id              VARCHAR(64) PRIMARY KEY,
        user_id         BIGINT UNSIGNED NOT NULL,
        ip_hash         CHAR(64)     NOT NULL,
        user_agent_hash CHAR(64)     NOT NULL,
        last_seen_at    DATETIME     NOT NULL,
        expires_at      DATETIME     NOT NULL,
        created_at      DATETIME     NOT NULL,
        INDEX idx_expires (expires_at),
        CONSTRAINT fk_sessions_user FOREIGN KEY (user_id) REFERENCES users (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS sessions');
    }
};
