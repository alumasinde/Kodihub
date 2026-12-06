<?php

declare(strict_types=1);

use App\Core\Migration;

return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE jobs (
        id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        queue        VARCHAR(60)      NOT NULL,
        payload      JSON             NOT NULL,
        attempts     TINYINT UNSIGNED NOT NULL DEFAULT 0,
        available_at DATETIME         NOT NULL,
        reserved_at  DATETIME         NULL,
        created_at   DATETIME         NOT NULL,
        INDEX idx_claim (queue, reserved_at, available_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS jobs');
    }
};
