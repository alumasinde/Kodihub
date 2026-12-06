<?php

declare(strict_types=1);

use App\Core\Migration;

return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE users (
        id                 BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        public_id          CHAR(26)     NOT NULL UNIQUE,
        first_name         VARCHAR(60)  NOT NULL,
        last_name          VARCHAR(60)  NOT NULL,
        phone_e164         VARCHAR(16)  NOT NULL UNIQUE,
        email              VARCHAR(190) NULL UNIQUE,
        phone_verified_at  DATETIME     NULL,
        totp_secret_enc    VARBINARY(255) NULL,
        trust_score        SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        suspended_at       DATETIME     NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NULL,
    created_by BIGINT UNSIGNED NULL,
    updated_by BIGINT UNSIGNED NULL,
    deleted_at DATETIME NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS users');
    }
};
