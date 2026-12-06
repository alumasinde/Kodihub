<?php

declare(strict_types=1);

use App\Core\Migration;

return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE alerts (
        id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        subscriber_id BIGINT UNSIGNED   NOT NULL,
        min_lat       DECIMAL(10,7)     NOT NULL,
        min_lng       DECIMAL(10,7)     NOT NULL,
        max_lat       DECIMAL(10,7)     NOT NULL,
        max_lng       DECIMAL(10,7)     NOT NULL,
        kind_id       SMALLINT UNSIGNED NOT NULL,
        category_id   SMALLINT UNSIGNED NULL,
        max_move_in   INT UNSIGNED      NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NULL,
    created_by BIGINT UNSIGNED NULL,
    updated_by BIGINT UNSIGNED NULL,
    deleted_at DATETIME NULL,
        CONSTRAINT fk_alerts_subscriber FOREIGN KEY (subscriber_id) REFERENCES alert_subscribers (id),
        CONSTRAINT fk_alerts_kind FOREIGN KEY (kind_id) REFERENCES property_kinds (id),
        CONSTRAINT fk_alerts_category FOREIGN KEY (category_id) REFERENCES property_categories (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS alerts');
    }
};
