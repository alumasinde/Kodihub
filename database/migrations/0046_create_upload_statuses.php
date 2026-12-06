<?php

declare(strict_types=1);

use App\Core\Migration;

/** Lookup: pending (signed) -> uploaded -> processing -> ready | failed. */
return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE upload_statuses (
    id         SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code       VARCHAR(40)  NOT NULL UNIQUE,
    label      VARCHAR(80)  NOT NULL,
    sort_order SMALLINT     NOT NULL DEFAULT 0,
    is_active  TINYINT(1)   NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS upload_statuses');
    }
};
