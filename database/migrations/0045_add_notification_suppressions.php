<?php

declare(strict_types=1);

use App\Core\Migration;

/**
 * Notifications M7:
 * - notifications.template_code: which message it was (the daily cap skips login codes),
 *   kept even when the copy came from config/messages.php and template_id is NULL.
 * - idx_phone_queued: the per-recipient daily cap counts by phone and time.
 * - notification_suppressions: STOP replies (and later email bounces) per channel and recipient.
 *   Recipients need not be users, so this cannot live in consents.
 */
return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
ALTER TABLE notifications
    ADD COLUMN template_code VARCHAR(60) NOT NULL DEFAULT '' AFTER template_id,
    ADD INDEX idx_phone_queued (phone_e164, queued_at)
SQL);

        $db->exec(<<<'SQL'
CREATE TABLE notification_suppressions (
        id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        channel_id  SMALLINT UNSIGNED NOT NULL,
        recipient   VARCHAR(190)      NOT NULL,
        reason      VARCHAR(40)       NOT NULL,
        created_at  DATETIME          NOT NULL,
        UNIQUE KEY uq_channel_recipient (channel_id, recipient),
        CONSTRAINT fk_suppress_channel FOREIGN KEY (channel_id) REFERENCES notification_channels (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS notification_suppressions');
        $db->exec('ALTER TABLE notifications DROP INDEX idx_phone_queued, DROP COLUMN template_code');
    }
};
