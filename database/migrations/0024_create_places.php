<?php

declare(strict_types=1);

use App\Core\Migration;

return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE places (
        id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        place_type_id SMALLINT UNSIGNED NOT NULL,
        name          VARCHAR(120)      NOT NULL,
        location      POINT             NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NULL,
    created_by BIGINT UNSIGNED NULL,
    updated_by BIGINT UNSIGNED NULL,
    deleted_at DATETIME NULL,
        SPATIAL INDEX sp_location (location),
        INDEX idx_type (place_type_id),
        CONSTRAINT fk_places_type FOREIGN KEY (place_type_id) REFERENCES place_types (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS places');
    }
};
