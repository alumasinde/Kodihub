<?php

declare(strict_types=1);

use App\Core\Migration;

/**
 * Storage M8: an upload session carries the photo from signing to a processed WebP.
 * - user_id becomes NULL-able and session_hash is added: until Accounts (M9) a local-only
 *   anonymous upload is bound to the browser session (production refuses anonymous uploads).
 * - storage_driver_id: the driver the files live on, so drivers can change while files exist.
 * - result columns: filled by the ProcessPhoto job; a listing (M11) copies them into listing_photos
 *   and sets attached_at. Unattached results are pruned.
 */
return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
ALTER TABLE upload_sessions
    MODIFY COLUMN user_id BIGINT UNSIGNED NULL,
    ADD COLUMN session_hash      CHAR(64)          NULL AFTER user_id,
    ADD COLUMN storage_driver_id SMALLINT UNSIGNED NOT NULL AFTER incoming_key,
    ADD COLUMN status_id         SMALLINT UNSIGNED NOT NULL AFTER storage_driver_id,
    ADD COLUMN result_key        VARCHAR(200)      NULL,
    ADD COLUMN thumb_key         VARCHAR(200)      NULL,
    ADD COLUMN mime              VARCHAR(60)       NULL,
    ADD COLUMN bytes             INT UNSIGNED      NULL,
    ADD COLUMN width             SMALLINT UNSIGNED NULL,
    ADD COLUMN height            SMALLINT UNSIGNED NULL,
    ADD COLUMN phash             BIGINT UNSIGNED   NULL,
    ADD COLUMN gps_lat           DECIMAL(10,7)     NULL,
    ADD COLUMN gps_lng           DECIMAL(10,7)     NULL,
    ADD COLUMN taken_at          DATETIME          NULL,
    ADD COLUMN failed_reason     VARCHAR(255)      NULL,
    ADD COLUMN uploaded_at       DATETIME          NULL,
    ADD COLUMN attached_at       DATETIME          NULL,
    ADD INDEX idx_session (session_hash),
    ADD INDEX idx_status_created (status_id, created_at),
    ADD CONSTRAINT fk_uploads_driver FOREIGN KEY (storage_driver_id) REFERENCES storage_drivers (id),
    ADD CONSTRAINT fk_uploads_status FOREIGN KEY (status_id) REFERENCES upload_statuses (id)
SQL);
    }

    public function down(PDO $db): void
    {
        // Rows without an owner cannot go back under NOT NULL user_id.
        $db->exec('DELETE FROM upload_sessions WHERE user_id IS NULL');
        $db->exec(<<<'SQL'
ALTER TABLE upload_sessions
    DROP FOREIGN KEY fk_uploads_driver,
    DROP FOREIGN KEY fk_uploads_status
SQL);
        $db->exec(<<<'SQL'
ALTER TABLE upload_sessions
    -- Dropping a column only trims a multi-column index, so named indexes go explicitly.
    -- The FK's own single-column index on storage_driver_id goes with the column.
    DROP INDEX idx_session,
    DROP INDEX idx_status_created,
    DROP COLUMN session_hash, DROP COLUMN storage_driver_id, DROP COLUMN status_id,
    DROP COLUMN result_key, DROP COLUMN thumb_key, DROP COLUMN mime, DROP COLUMN bytes,
    DROP COLUMN width, DROP COLUMN height, DROP COLUMN phash, DROP COLUMN gps_lat, DROP COLUMN gps_lng,
    DROP COLUMN taken_at, DROP COLUMN failed_reason, DROP COLUMN uploaded_at, DROP COLUMN attached_at,
    MODIFY COLUMN user_id BIGINT UNSIGNED NOT NULL
SQL);
    }
};
