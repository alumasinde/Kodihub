<?php

declare(strict_types=1);

use App\Core\Migration;

return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE contact_preferences (
        user_id               BIGINT UNSIGNED PRIMARY KEY,
        preferred_channel_id  SMALLINT UNSIGNED NULL,
        whatsapp_opt_in_at    DATETIME          NULL,
        quiet_hours_opt_out   TINYINT(1)        NOT NULL DEFAULT 0,
        updated_at            DATETIME          NULL,
        CONSTRAINT fk_prefs_user FOREIGN KEY (user_id) REFERENCES users (id),
        CONSTRAINT fk_prefs_channel FOREIGN KEY (preferred_channel_id) REFERENCES notification_channels (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS contact_preferences');
    }
};
