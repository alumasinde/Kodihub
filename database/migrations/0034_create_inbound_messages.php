<?php

declare(strict_types=1);

use App\Core\Migration;

return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE inbound_messages (
        id                 BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        channel_id         SMALLINT UNSIGNED NOT NULL,
        sender             VARCHAR(60)       NOT NULL,
        body               TEXT              NOT NULL,
        provider_ref       VARCHAR(120)      NOT NULL UNIQUE,
        matched_renewal_id BIGINT UNSIGNED   NULL,
        received_at        DATETIME          NOT NULL,
        created_at         DATETIME          NOT NULL,
        INDEX idx_sender (sender),
        CONSTRAINT fk_inbound_channel FOREIGN KEY (channel_id) REFERENCES notification_channels (id),
        CONSTRAINT fk_inbound_renewal FOREIGN KEY (matched_renewal_id) REFERENCES renewals (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS inbound_messages');
    }
};
