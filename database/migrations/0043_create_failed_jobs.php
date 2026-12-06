<?php

declare(strict_types=1);

use App\Core\Migration;

/** Jobs that ran out of attempts. Kept for inspection and `queue:retry`. */
return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE failed_jobs (
        id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        queue      VARCHAR(60)      NOT NULL,
        job        VARCHAR(80)      NOT NULL,
        payload    JSON             NOT NULL,
        attempts   TINYINT UNSIGNED NOT NULL,
        error      TEXT             NOT NULL,
        failed_at  DATETIME         NOT NULL,
        INDEX idx_failed_at (failed_at),
        INDEX idx_job (job)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS failed_jobs');
    }
};
