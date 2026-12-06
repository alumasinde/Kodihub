<?php

declare(strict_types=1);

use App\Core\Migration;

return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE listings (
        id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        public_id         CHAR(26)          NOT NULL UNIQUE,
        building_id       BIGINT UNSIGNED   NOT NULL,
        category_id       SMALLINT UNSIGNED NOT NULL,
        status_id         SMALLINT UNSIGNED NOT NULL,
        floor             VARCHAR(20)       NULL,
        rent              INT UNSIGNED      NOT NULL,
        deposit_months    TINYINT UNSIGNED  NOT NULL DEFAULT 1,
        water_deposit     INT UNSIGNED      NOT NULL DEFAULT 0,
        power_deposit     INT UNSIGNED      NOT NULL DEFAULT 0,
        agent_fee         INT UNSIGNED      NOT NULL DEFAULT 0,
        viewing_fee       INT UNSIGNED      NOT NULL DEFAULT 0,
        power_type_id     SMALLINT UNSIGNED NULL,
        has_three_phase   TINYINT(1)        NOT NULL DEFAULT 0,
        frontage_m        DECIMAL(6,2)      NULL,
        description       TEXT              NULL,
        posted_by         BIGINT UNSIGNED   NULL,
        last_verified_at  DATETIME          NULL,
        field_verified_at DATETIME          NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NULL,
    created_by BIGINT UNSIGNED NULL,
    updated_by BIGINT UNSIGNED NULL,
    deleted_at DATETIME NULL,
        INDEX idx_building (building_id),
        INDEX idx_live (status_id, last_verified_at),
        INDEX idx_category (category_id),
        CONSTRAINT fk_listings_building FOREIGN KEY (building_id) REFERENCES buildings (id),
        CONSTRAINT fk_listings_category FOREIGN KEY (category_id) REFERENCES property_categories (id),
        CONSTRAINT fk_listings_status FOREIGN KEY (status_id) REFERENCES listing_statuses (id),
        CONSTRAINT fk_listings_power FOREIGN KEY (power_type_id) REFERENCES power_types (id),
        CONSTRAINT fk_listings_poster FOREIGN KEY (posted_by) REFERENCES users (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS listings');
    }
};
