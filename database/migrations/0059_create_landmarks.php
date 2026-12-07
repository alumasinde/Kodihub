<?php

declare(strict_types=1);

use App\Core\Migration;
use App\Shared\Support\Geo\SpatialSql;

/**
 * Landmark pages (S3, design §15): malls, roads, campuses. A landmark is one or
 * more points ("near" = within radius_m of any of them), so a road is a trail of
 * points. live_count / indexable / zero_since follow the seo_pages index gate.
 */
return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE landmark_types (
    id         SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code       VARCHAR(40)  NOT NULL UNIQUE,
    label      VARCHAR(80)  NOT NULL,
    sort_order SMALLINT     NOT NULL DEFAULT 0,
    is_active  TINYINT(1)   NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $db->exec(<<<'SQL'
CREATE TABLE landmarks (
    id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    slug             VARCHAR(80)       NOT NULL,
    name             VARCHAR(80)       NOT NULL,
    landmark_type_id SMALLINT UNSIGNED NOT NULL,
    area_id          INT UNSIGNED      NULL,
    radius_m         INT UNSIGNED      NOT NULL DEFAULT 1500,
    intro            TEXT              NULL,
    meta_description VARCHAR(160)      NULL,
    slug_locked      TINYINT(1)        NOT NULL DEFAULT 0,
    live_count       INT UNSIGNED      NOT NULL DEFAULT 0,
    indexable        TINYINT(1)        NOT NULL DEFAULT 0,
    indexed_since    DATETIME          NULL,
    zero_since       DATETIME          NULL,
    refreshed_at     DATETIME          NULL,
    published_at     DATETIME          NULL,
    version          INT UNSIGNED      NOT NULL DEFAULT 1,
    created_at       DATETIME          NOT NULL,
    updated_at       DATETIME          NULL,
    created_by       BIGINT UNSIGNED   NULL,
    updated_by       BIGINT UNSIGNED   NULL,
    UNIQUE KEY uq_slug (slug),
    INDEX idx_published (published_at),
    CONSTRAINT fk_lm_type FOREIGN KEY (landmark_type_id) REFERENCES landmark_types (id),
    CONSTRAINT fk_lm_area FOREIGN KEY (area_id) REFERENCES areas (id),
    CONSTRAINT chk_lm_slug CHECK (slug REGEXP '^[a-z0-9]+(-[a-z0-9]+)*$'),
    CONSTRAINT chk_lm_radius CHECK (radius_m BETWEEN 100 AND 5000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $srid = SpatialSql::detect($db)->columnSrid();
        $db->exec(<<<SQL
CREATE TABLE landmark_points (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    landmark_id INT UNSIGNED  NOT NULL,
    location    POINT {$srid} NOT NULL,
    sort_order  SMALLINT      NOT NULL DEFAULT 0,
    SPATIAL INDEX sp_location (location),
    INDEX idx_landmark (landmark_id, sort_order),
    CONSTRAINT fk_lmp_landmark FOREIGN KEY (landmark_id) REFERENCES landmarks (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS landmark_points');
        $db->exec('DROP TABLE IF EXISTS landmarks');
        $db->exec('DROP TABLE IF EXISTS landmark_types');
    }
};
