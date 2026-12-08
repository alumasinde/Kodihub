<?php

declare(strict_types=1);

use App\Core\Migration;

/**
 * Renter alerts, A1 + W3 (design §16): "tell me when a matching vacancy goes live".
 *
 * - consents: renters consent without an account, so user_id may be NULL and phone_e164 is set
 *   instead (one of the two always is). STOP withdraws consents by phone either way.
 * - alert_subscribers: one row per phone. Pending until the person says YES; the manage link's
 *   token is stored only as its sha256; channel_id is how they want alerts (sms | whatsapp).
 * - alerts: a readable label built from data, where it came from, and its state as timestamps
 *   (confirmed, paused, ended, expires): no enums.
 * - alert_deliveries: one row per alert and listing, so a listing never alerts anyone twice.
 * - alert_runs: the matcher's watermark (the went_live_at it has handled up to).
 * - listings.went_live_at: when a listing last became visible, the one event the matcher needs.
 *   Backfilled for listings live now, so the first run alerts nothing old.
 */
return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
ALTER TABLE consents
    MODIFY COLUMN user_id BIGINT UNSIGNED NULL,
    ADD COLUMN phone_e164 VARCHAR(16) NULL AFTER user_id,
    ADD INDEX idx_phone (phone_e164),
    ADD CONSTRAINT chk_consents_who CHECK (user_id IS NOT NULL OR phone_e164 IS NOT NULL)
SQL);

        $db->exec(<<<'SQL'
ALTER TABLE alert_subscribers
    MODIFY COLUMN consent_id BIGINT UNSIGNED NULL,
    ADD COLUMN channel_id         SMALLINT UNSIGNED NULL AFTER phone_e164,
    ADD COLUMN token_hash         CHAR(64)          NULL AFTER channel_id,
    ADD COLUMN confirmed_at       DATETIME          NULL,
    ADD COLUMN confirm_sent_at    DATETIME          NULL,
    ADD COLUMN last_alert_sent_at DATETIME          NULL,
    DROP INDEX idx_phone,
    ADD UNIQUE KEY uq_phone (phone_e164),
    ADD UNIQUE KEY uq_token (token_hash),
    ADD CONSTRAINT fk_subs_channel FOREIGN KEY (channel_id) REFERENCES notification_channels (id)
SQL);

        $db->exec(<<<'SQL'
ALTER TABLE alerts
    ADD COLUMN label        VARCHAR(120) NOT NULL DEFAULT '' AFTER max_move_in,
    ADD COLUMN area_id      INT UNSIGNED NULL AFTER label,
    ADD COLUMN landmark_id  INT UNSIGNED NULL AFTER area_id,
    ADD COLUMN source_path  VARCHAR(200) NULL AFTER landmark_id,
    ADD COLUMN confirmed_at DATETIME     NULL,
    ADD COLUMN expires_at   DATETIME     NULL,
    ADD COLUMN paused_at    DATETIME     NULL,
    ADD COLUMN ended_at     DATETIME     NULL,
    ADD INDEX idx_match (kind_id, min_lat, max_lat),
    ADD INDEX idx_expiry (expires_at),
    ADD CONSTRAINT fk_alerts_area FOREIGN KEY (area_id) REFERENCES areas (id),
    ADD CONSTRAINT fk_alerts_landmark FOREIGN KEY (landmark_id) REFERENCES landmarks (id)
SQL);

        $db->exec(<<<'SQL'
CREATE TABLE alert_deliveries (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    alert_id        BIGINT UNSIGNED NOT NULL,
    listing_id      BIGINT UNSIGNED NOT NULL,
    notification_id BIGINT UNSIGNED NULL,
    created_at      DATETIME        NOT NULL,
    UNIQUE KEY uq_alert_listing (alert_id, listing_id),
    INDEX idx_listing (listing_id),
    CONSTRAINT fk_ad_alert FOREIGN KEY (alert_id) REFERENCES alerts (id) ON DELETE CASCADE,
    CONSTRAINT fk_ad_listing FOREIGN KEY (listing_id) REFERENCES listings (id),
    CONSTRAINT fk_ad_notification FOREIGN KEY (notification_id) REFERENCES notifications (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $db->exec(<<<'SQL'
CREATE TABLE alert_runs (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    started_at  DATETIME     NOT NULL,
    finished_at DATETIME     NULL,
    watermark   DATETIME     NOT NULL,
    matched     INT UNSIGNED NOT NULL DEFAULT 0,
    sent        INT UNSIGNED NOT NULL DEFAULT 0,
    INDEX idx_finished (finished_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $db->exec('ALTER TABLE listings ADD COLUMN went_live_at DATETIME NULL AFTER last_verified_at, ADD INDEX idx_went_live (went_live_at)');
        $db->exec(
            "UPDATE listings l JOIN listing_statuses s ON s.id = l.status_id
             SET l.went_live_at = l.last_verified_at
             WHERE s.code = 'active' AND l.last_verified_at IS NOT NULL"
        );
    }

    public function down(PDO $db): void
    {
        $db->exec('ALTER TABLE listings DROP INDEX idx_went_live, DROP COLUMN went_live_at');
        $db->exec('DROP TABLE IF EXISTS alert_runs');
        $db->exec('DROP TABLE IF EXISTS alert_deliveries');
        // idx_match also serves the kind foreign key: give that one its own index first.
        $has = $db->query("SHOW INDEX FROM alerts WHERE Key_name = 'idx_alerts_kind'");
        if ($has === false || $has->fetch() === false) {
            $db->exec('ALTER TABLE alerts ADD INDEX idx_alerts_kind (kind_id)');
        }
        $db->exec(<<<'SQL'
ALTER TABLE alerts
    DROP FOREIGN KEY fk_alerts_area, DROP FOREIGN KEY fk_alerts_landmark,
    DROP INDEX idx_match, DROP INDEX idx_expiry,
    DROP COLUMN label, DROP COLUMN area_id, DROP COLUMN landmark_id, DROP COLUMN source_path,
    DROP COLUMN confirmed_at, DROP COLUMN expires_at, DROP COLUMN paused_at, DROP COLUMN ended_at
SQL);
        $db->exec('DELETE FROM alerts');
        $db->exec('DELETE FROM alert_subscribers');
        $db->exec(<<<'SQL'
ALTER TABLE alert_subscribers
    DROP FOREIGN KEY fk_subs_channel, DROP INDEX uq_token, DROP INDEX uq_phone, ADD INDEX idx_phone (phone_e164),
    DROP COLUMN channel_id, DROP COLUMN token_hash, DROP COLUMN confirmed_at, DROP COLUMN confirm_sent_at,
    DROP COLUMN last_alert_sent_at,
    MODIFY COLUMN consent_id BIGINT UNSIGNED NOT NULL
SQL);
        $db->exec('DELETE FROM consents WHERE user_id IS NULL');
        $db->exec('ALTER TABLE consents DROP CONSTRAINT chk_consents_who, DROP INDEX idx_phone, DROP COLUMN phone_e164, MODIFY COLUMN user_id BIGINT UNSIGNED NOT NULL');
    }
};
