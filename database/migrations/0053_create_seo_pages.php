<?php

declare(strict_types=1);

use App\Core\Migration;

return new class implements Migration {
    public function name(): string
    {
        return '0053_create_seo_pages';
    }

    public function up(PDO $db): void
    {
        // One row per property type + area pair; the index gate lives here (design §15).
        // seo:refresh recounts live listings hourly; zero_since drives the 14-day drop.
        $db->exec('
CREATE TABLE seo_pages (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    type_key      VARCHAR(40)      NOT NULL,
    area_id       INT UNSIGNED     NOT NULL,
    live_count    INT UNSIGNED     NOT NULL DEFAULT 0,
    min_rent      INT UNSIGNED     NULL,
    max_rent      INT UNSIGNED     NULL,
    indexable     TINYINT(1)       NOT NULL DEFAULT 0,
    indexed_since DATETIME         NULL,
    zero_since    DATETIME         NULL,
    refreshed_at  DATETIME         NOT NULL,
    UNIQUE KEY uq_seo_page (type_key, area_id),
    CONSTRAINT fk_seo_area FOREIGN KEY (area_id) REFERENCES areas (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS seo_pages');
    }
};
