<?php

declare(strict_types=1);

use App\Core\Migration;

/**
 * Step one of replacing free-text buildings.area (design §15, S0). area_id starts
 * nullable so existing rows survive; `php bin/console areas:backfill` fills it, and the
 * Buildings cut-over makes it NOT NULL and drops the old column.
 */
return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec('ALTER TABLE buildings
            ADD COLUMN area_id INT UNSIGNED NULL AFTER area,
            ADD INDEX idx_area_id (area_id),
            ADD CONSTRAINT fk_buildings_area FOREIGN KEY (area_id) REFERENCES areas (id)');
    }

    public function down(PDO $db): void
    {
        $db->exec('ALTER TABLE buildings DROP FOREIGN KEY fk_buildings_area');
        $db->exec('ALTER TABLE buildings DROP INDEX idx_area_id, DROP COLUMN area_id');
    }
};
