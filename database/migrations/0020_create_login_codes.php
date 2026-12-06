<?php

declare(strict_types=1);

use App\Core\Migration;

return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE login_codes (
        id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        phone_e164 VARCHAR(16) NOT NULL,
        code_hash  CHAR(64)    NOT NULL,
        expires_at DATETIME    NOT NULL,
        attempts   TINYINT UNSIGNED NOT NULL DEFAULT 0,
        ip_hash    CHAR(64)    NOT NULL,
        created_at DATETIME    NOT NULL,
        INDEX idx_phone (phone_e164)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS login_codes');
    }
};
