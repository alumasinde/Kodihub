<?php

declare(strict_types=1);

use App\Core\Migration;

/**
 * WhatsApp W2 (design §18): replies and button taps.
 * - inbound_messages: (sender, received_at) to find "did this phone write to us on
 *   WhatsApp in the last 24 hours" quickly; replies then go back on WhatsApp as plain text.
 * - renewal_channels: 'whatsapp', for questions answered with the WhatsApp buttons.
 */
return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
ALTER TABLE inbound_messages
    ADD INDEX idx_sender_received (sender, received_at)
SQL);
        $db->exec("INSERT IGNORE INTO renewal_channels (code, label, sort_order) VALUES ('whatsapp', 'WhatsApp', 40)");
    }

    public function down(PDO $db): void
    {
        // The 'whatsapp' renewal channel stays: answered renewals point at it.
        $db->exec('ALTER TABLE inbound_messages DROP INDEX idx_sender_received');
    }
};
