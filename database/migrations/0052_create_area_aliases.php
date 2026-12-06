<?php

declare(strict_types=1);

use App\Core\Migration;

/**
 * Other names people search for an area ("Kitusuru", "CBD", "Githurai Kimbo"), design §15.
 * Alias slugs share one namespace with area slugs (checked by `areas:check`), so an
 * alias URL can 301 to its area. is_managed rows come from database/data/areas.json and
 * are rewritten by the seed; admin-added rows (is_managed = 0) are never touched by it.
 */
return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE area_aliases (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    area_id     INT UNSIGNED NOT NULL,
    name        VARCHAR(80)  NOT NULL,
    slug        VARCHAR(80)  NOT NULL,
    is_managed  TINYINT(1)   NOT NULL DEFAULT 0,
    created_at  DATETIME     NOT NULL,
    created_by  BIGINT UNSIGNED NULL,
    UNIQUE KEY uq_slug (slug),
    INDEX idx_area (area_id),
    CONSTRAINT fk_area_aliases_area FOREIGN KEY (area_id) REFERENCES areas (id) ON DELETE CASCADE,
    CONSTRAINT chk_area_aliases_slug CHECK (slug REGEXP '^[a-z0-9]+(-[a-z0-9]+)*$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        // osm_ref: where the centre came from ("node/289905600"). is_managed: from areas.json.
        $db->exec("ALTER TABLE areas
            ADD COLUMN osm_ref VARCHAR(40) NULL AFTER radius_m,
            ADD COLUMN is_managed TINYINT(1) NOT NULL DEFAULT 0 AFTER is_active");
    }

    public function down(PDO $db): void
    {
        $db->exec('ALTER TABLE areas DROP COLUMN osm_ref, DROP COLUMN is_managed');
        $db->exec('DROP TABLE IF EXISTS area_aliases');
    }
};
