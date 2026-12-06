<?php

declare(strict_types=1);

use App\Core\Migration;

return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE notifications (
        id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id        BIGINT UNSIGNED   NULL,
        phone_e164     VARCHAR(16)       NULL,
        email          VARCHAR(190)      NULL,
        channel_id     SMALLINT UNSIGNED NOT NULL,
        template_id    BIGINT UNSIGNED   NULL,
        status_id      SMALLINT UNSIGNED NOT NULL,
        provider_ref   VARCHAR(120)      NULL UNIQUE,
        cost           DECIMAL(10,4)     NULL,
        fallback_of_id BIGINT UNSIGNED   NULL,
        queued_at      DATETIME          NOT NULL,
        sent_at        DATETIME          NULL,
        delivered_at   DATETIME          NULL,
        failed_reason  VARCHAR(255)      NULL,
        created_at     DATETIME          NOT NULL,
        INDEX idx_status_queue (status_id, queued_at),
        INDEX idx_user (user_id),
        CONSTRAINT fk_notif_user FOREIGN KEY (user_id) REFERENCES users (id),
        CONSTRAINT fk_notif_channel FOREIGN KEY (channel_id) REFERENCES notification_channels (id),
        CONSTRAINT fk_notif_template FOREIGN KEY (template_id) REFERENCES notification_templates (id),
        CONSTRAINT fk_notif_status FOREIGN KEY (status_id) REFERENCES notification_statuses (id),
        CONSTRAINT fk_notif_fallback FOREIGN KEY (fallback_of_id) REFERENCES notifications (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS notifications');
    }
};
