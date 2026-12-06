<?php

declare(strict_types=1);

use App\Core\Migration;

return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
CREATE TABLE field_onboardings (
        id                 BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        agent_user_id      BIGINT UNSIGNED   NOT NULL,
        caretaker_user_id  BIGINT UNSIGNED   NOT NULL,
        building_id        BIGINT UNSIGNED   NOT NULL,
        listing_id         BIGINT UNSIGNED   NOT NULL,
        phone_e164         VARCHAR(20)       NOT NULL,
        status             VARCHAR(16)       NOT NULL DEFAULT 'awaiting',
        consent_id         BIGINT UNSIGNED   NULL,
        inbound_message_id BIGINT UNSIGNED   NULL,
        created_at         DATETIME          NOT NULL,
        updated_at         DATETIME          NULL,
        INDEX idx_phone_status (phone_e164, status),
        INDEX idx_agent (agent_user_id),
        CONSTRAINT fk_fo_agent FOREIGN KEY (agent_user_id) REFERENCES users (id),
        CONSTRAINT fk_fo_caretaker FOREIGN KEY (caretaker_user_id) REFERENCES users (id),
        CONSTRAINT fk_fo_building FOREIGN KEY (building_id) REFERENCES buildings (id),
        CONSTRAINT fk_fo_listing FOREIGN KEY (listing_id) REFERENCES listings (id),
        CONSTRAINT fk_fo_consent FOREIGN KEY (consent_id) REFERENCES consents (id),
        CONSTRAINT fk_fo_inbound FOREIGN KEY (inbound_message_id) REFERENCES inbound_messages (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS field_onboardings');
    }
};
