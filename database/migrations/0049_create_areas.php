<?php

declare(strict_types=1);

use App\Core\Migration;

/**
 * Named places a building belongs to, and the {area} part of SEO URLs (design §15).
 * The centre is plain lat/lng: a few dozen rows need no spatial index, and plain
 * decimals seed the same way on MySQL and MariaDB.
 */
return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE areas (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    parent_id     INT UNSIGNED      NULL,
    area_level_id SMALLINT UNSIGNED NOT NULL,
    slug          VARCHAR(80)   NOT NULL,
    name          VARCHAR(80)   NOT NULL,
    centre_lat    DECIMAL(9,7)  NULL,
    centre_lng    DECIMAL(10,7) NULL,
    radius_m      INT UNSIGNED  NULL,
    guide         TEXT          NULL,
    sort_order    SMALLINT      NOT NULL DEFAULT 0,
    is_active     TINYINT(1)    NOT NULL DEFAULT 1,
    created_at    DATETIME      NOT NULL,
    updated_at    DATETIME      NULL,
    created_by    BIGINT UNSIGNED NULL,
    updated_by    BIGINT UNSIGNED NULL,
    UNIQUE KEY uq_slug (slug),
    UNIQUE KEY uq_parent_name (parent_id, name),
    INDEX idx_level (area_level_id),
    CONSTRAINT fk_areas_parent FOREIGN KEY (parent_id) REFERENCES areas (id),
    CONSTRAINT fk_areas_level FOREIGN KEY (area_level_id) REFERENCES area_levels (id),
    CONSTRAINT chk_areas_slug CHECK (slug REGEXP '^[a-z0-9]+(-[a-z0-9]+)*$'),
    CONSTRAINT chk_areas_centre CHECK ((centre_lat IS NULL) = (centre_lng IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS areas');
    }
};
