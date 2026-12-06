<?php

declare(strict_types=1);

use App\Core\Migration;

return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE notification_templates (
        id                     BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        code                   VARCHAR(60)       NOT NULL,
        channel_id             SMALLINT UNSIGNED NOT NULL,
        locale                 CHAR(2)           NOT NULL DEFAULT 'en',
        body                   TEXT              NOT NULL,
        provider_template_name VARCHAR(120)      NULL,
        is_active              TINYINT(1)        NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NULL,
    created_by BIGINT UNSIGNED NULL,
    updated_by BIGINT UNSIGNED NULL,
    deleted_at DATETIME NULL,
        UNIQUE KEY uq_code_channel_locale (code, channel_id, locale),
        CONSTRAINT fk_nt_channel FOREIGN KEY (channel_id) REFERENCES notification_channels (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS notification_templates');
    }
};
