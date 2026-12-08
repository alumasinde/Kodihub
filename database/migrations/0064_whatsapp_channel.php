<?php

declare(strict_types=1);

use App\Core\Migration;

/**
 * WhatsApp channel, W1 (design §18). 0063 stays reserved for the §16 alerts.
 *
 * - provider_template_statuses: Meta's review state of a template (lookup, no enum).
 *   Only 'approved' WhatsApp templates are ever sent; anything else goes by SMS.
 * - notification_templates: which Meta template and language a row is, its state, when synced.
 * - notifications: fallback_due_at (no delivery report by then: send the SMS instead),
 *   fallback_body (the SMS copy, sealed with APP_KEY, cleared once delivered or used),
 *   read_at and provider_error for reports.
 * - notification_statuses 'read'.
 * - contact_preferences: consecutive WhatsApp failures; after 3 the number is
 *   "unreachable" and gets SMS for 30 days.
 * - inbound_messages.payload: a button's payload (routed in W2).
 */
return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE provider_template_statuses (
    id         SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code       VARCHAR(40)  NOT NULL UNIQUE,
    label      VARCHAR(80)  NOT NULL,
    sort_order SMALLINT     NOT NULL DEFAULT 0,
    is_active  TINYINT(1)   NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
        $db->exec("INSERT IGNORE INTO provider_template_statuses (code, label, sort_order) VALUES
            ('approved', 'Approved', 10), ('pending', 'Pending review', 20), ('rejected', 'Rejected', 30),
            ('paused', 'Paused', 40), ('disabled', 'Disabled', 50), ('unknown', 'Unknown', 60)");

        $db->exec('ALTER TABLE notification_templates
            ADD COLUMN provider_language  VARCHAR(10)       NULL AFTER provider_template_name,
            ADD COLUMN provider_status_id SMALLINT UNSIGNED NULL AFTER provider_language,
            ADD COLUMN provider_synced_at DATETIME          NULL AFTER provider_status_id,
            ADD CONSTRAINT fk_nt_provider_status FOREIGN KEY (provider_status_id) REFERENCES provider_template_statuses (id)');

        $db->exec('ALTER TABLE notifications
            ADD COLUMN fallback_due_at DATETIME     NULL AFTER fallback_of_id,
            ADD COLUMN fallback_body   TEXT         NULL AFTER fallback_due_at,
            ADD COLUMN read_at         DATETIME     NULL AFTER delivered_at,
            ADD COLUMN provider_error  VARCHAR(120) NULL AFTER failed_reason,
            ADD INDEX idx_fallback_due (fallback_due_at)');

        $db->exec("INSERT IGNORE INTO notification_statuses (code, label, sort_order) VALUES ('read', 'Read', 35)");

        $db->exec('ALTER TABLE contact_preferences
            ADD COLUMN whatsapp_failures       TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER whatsapp_opt_in_at,
            ADD COLUMN whatsapp_unreachable_at DATETIME         NULL AFTER whatsapp_failures');

        $db->exec('ALTER TABLE inbound_messages ADD COLUMN payload VARCHAR(160) NULL AFTER body');
    }

    public function down(PDO $db): void
    {
        $db->exec('ALTER TABLE inbound_messages DROP COLUMN payload');
        $db->exec('ALTER TABLE contact_preferences DROP COLUMN whatsapp_unreachable_at, DROP COLUMN whatsapp_failures');
        // The 'read' status stays: rows may point at it.
        $db->exec('ALTER TABLE notifications DROP INDEX idx_fallback_due, DROP COLUMN provider_error,
            DROP COLUMN read_at, DROP COLUMN fallback_body, DROP COLUMN fallback_due_at');
        $db->exec('ALTER TABLE notification_templates DROP FOREIGN KEY fk_nt_provider_status,
            DROP COLUMN provider_synced_at, DROP COLUMN provider_status_id, DROP COLUMN provider_language');
        $db->exec('DROP TABLE IF EXISTS provider_template_statuses');
    }
};
