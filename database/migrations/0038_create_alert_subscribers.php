<?php

declare(strict_types=1);

use App\Core\Migration;

return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE alert_subscribers (
        id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        first_name  VARCHAR(60)    NOT NULL,
        last_name   VARCHAR(60)    NOT NULL,
        phone_e164  VARCHAR(16)    NOT NULL,
        consent_id  BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NULL,
    created_by BIGINT UNSIGNED NULL,
    updated_by BIGINT UNSIGNED NULL,
    deleted_at DATETIME NULL,
        INDEX idx_phone (phone_e164),
        CONSTRAINT fk_subs_consent FOREIGN KEY (consent_id) REFERENCES consents (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS alert_subscribers');
    }
};
