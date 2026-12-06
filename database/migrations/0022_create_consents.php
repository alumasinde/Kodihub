<?php

declare(strict_types=1);

use App\Core\Migration;

return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE consents (
        id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id     BIGINT UNSIGNED   NOT NULL,
        purpose     VARCHAR(40)       NOT NULL,
        channel_id  SMALLINT UNSIGNED NOT NULL,
        given_at    DATETIME          NOT NULL,
        withdrawn_at DATETIME         NULL,
        INDEX idx_user (user_id),
        CONSTRAINT fk_consents_user FOREIGN KEY (user_id) REFERENCES users (id),
        CONSTRAINT fk_consents_channel FOREIGN KEY (channel_id) REFERENCES notification_channels (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS consents');
    }
};
