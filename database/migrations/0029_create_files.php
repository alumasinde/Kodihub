<?php

declare(strict_types=1);

use App\Core\Migration;

return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE files (
        storage_key VARCHAR(200) PRIMARY KEY,
        mime        VARCHAR(60)  NOT NULL,
        bytes       INT UNSIGNED NOT NULL,
        data        LONGBLOB     NOT NULL,
        created_at  DATETIME     NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS files');
    }
};
