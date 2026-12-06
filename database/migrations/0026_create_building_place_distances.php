<?php

declare(strict_types=1);

use App\Core\Migration;

return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE building_place_distances (
        id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        building_id   BIGINT UNSIGNED   NOT NULL,
        place_type_id SMALLINT UNSIGNED NOT NULL,
        place_id      BIGINT UNSIGNED   NOT NULL,
        distance_m    SMALLINT UNSIGNED NOT NULL,
        UNIQUE KEY uq_building_place (building_id, place_id),
        INDEX idx_place (place_id),
        CONSTRAINT fk_bpd_building FOREIGN KEY (building_id) REFERENCES buildings (id),
        CONSTRAINT fk_bpd_type FOREIGN KEY (place_type_id) REFERENCES place_types (id),
        CONSTRAINT fk_bpd_place FOREIGN KEY (place_id) REFERENCES places (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS building_place_distances');
    }
};
