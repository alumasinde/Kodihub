<?php

declare(strict_types=1);

use App\Core\Migration;

return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE building_fibre_providers (
        building_id        BIGINT UNSIGNED   NOT NULL,
        fibre_provider_id  SMALLINT UNSIGNED NOT NULL,
        PRIMARY KEY (building_id, fibre_provider_id),
        CONSTRAINT fk_bfp_building FOREIGN KEY (building_id) REFERENCES buildings (id),
        CONSTRAINT fk_bfp_provider FOREIGN KEY (fibre_provider_id) REFERENCES fibre_providers (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS building_fibre_providers');
    }
};
