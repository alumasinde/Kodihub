<?php

declare(strict_types=1);

use App\Core\Migration;

return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE buildings (
        id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        public_id           CHAR(26)      NOT NULL UNIQUE,
        name                VARCHAR(120)  NOT NULL,
        location            POINT         NOT NULL,
        area                VARCHAR(80)   NOT NULL,
        street              VARCHAR(120)  NULL,
        caretaker_user_id   BIGINT UNSIGNED   NULL,
        water_source_id     SMALLINT UNSIGNED NULL,
        water_days_per_week TINYINT UNSIGNED  NULL,
        has_gate            TINYINT(1) NOT NULL DEFAULT 0,
        has_guard           TINYINT(1) NOT NULL DEFAULT 0,
        has_cctv            TINYINT(1) NOT NULL DEFAULT 0,
        has_parking         TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NULL,
    created_by BIGINT UNSIGNED NULL,
    updated_by BIGINT UNSIGNED NULL,
    deleted_at DATETIME NULL,
        SPATIAL INDEX sp_location (location),
        INDEX idx_area (area),
        CONSTRAINT fk_buildings_caretaker FOREIGN KEY (caretaker_user_id) REFERENCES users (id),
        CONSTRAINT fk_buildings_water FOREIGN KEY (water_source_id) REFERENCES water_sources (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS buildings');
    }
};
