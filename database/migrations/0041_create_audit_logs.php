<?php

declare(strict_types=1);

use App\Core\Migration;

return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE audit_logs (
        id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        actor_user_id BIGINT UNSIGNED NULL,
        action        VARCHAR(80)     NOT NULL,
        entity_type   VARCHAR(60)     NOT NULL,
        entity_id     VARCHAR(64)     NULL,
        ip_hash       CHAR(64)        NULL,
        user_agent    VARCHAR(255)    NULL,
        changes       JSON            NULL,
        created_at    DATETIME        NOT NULL,
        INDEX idx_entity (entity_type, entity_id),
        INDEX idx_created (created_at),
        INDEX idx_actor (actor_user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS audit_logs');
    }
};
