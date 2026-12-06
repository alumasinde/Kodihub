<?php

declare(strict_types=1);

use App\Core\Migration;

return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE listing_photos (
        id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        listing_id        BIGINT UNSIGNED   NOT NULL,
        storage_driver_id SMALLINT UNSIGNED NOT NULL,
        storage_key       VARCHAR(200)      NOT NULL UNIQUE,
        mime              VARCHAR(60)       NOT NULL,
        bytes             INT UNSIGNED      NOT NULL,
        width             SMALLINT UNSIGNED NULL,
        height            SMALLINT UNSIGNED NULL,
        phash             BIGINT UNSIGNED   NULL,
        gps_lat           DECIMAL(10,7)     NULL,
        gps_lng           DECIMAL(10,7)     NULL,
        taken_at          DATETIME          NULL,
        sort_order        SMALLINT          NOT NULL DEFAULT 0,
        created_at        DATETIME          NOT NULL,
        INDEX idx_listing (listing_id, sort_order),
        CONSTRAINT fk_photos_listing FOREIGN KEY (listing_id) REFERENCES listings (id),
        CONSTRAINT fk_photos_driver FOREIGN KEY (storage_driver_id) REFERENCES storage_drivers (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS listing_photos');
    }
};
