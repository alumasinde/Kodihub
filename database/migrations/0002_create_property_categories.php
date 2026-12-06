<?php

declare(strict_types=1);

use App\Core\Migration;

return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE property_categories (
        id         SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        kind_id    SMALLINT UNSIGNED NOT NULL,
        code       VARCHAR(40)  NOT NULL UNIQUE,
        label      VARCHAR(80)  NOT NULL,
        sort_order SMALLINT     NOT NULL DEFAULT 0,
        is_active  TINYINT(1)   NOT NULL DEFAULT 1,
        INDEX idx_kind (kind_id),
        CONSTRAINT fk_categories_kind FOREIGN KEY (kind_id) REFERENCES property_kinds (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS property_categories');
    }
};
