<?php

declare(strict_types=1);

use App\Core\Migration;

/**
 * Enforces "audit_logs is append-only" in the database, not just in code:
 * any UPDATE or DELETE fails, whoever runs it. The app user cannot drop triggers.
 * Production (RDS with binlog on) needs log_bin_trust_function_creators=1 for this migration.
 */
return new class implements Migration {
    public function up(PDO $db): void
    {
        foreach (['UPDATE' => 'audit_logs_no_update', 'DELETE' => 'audit_logs_no_delete'] as $event => $name) {
            $db->exec(
                "CREATE TRIGGER {$name} BEFORE {$event} ON audit_logs FOR EACH ROW "
                . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs is append-only'"
            );
        }
    }

    public function down(PDO $db): void
    {
        $db->exec('DROP TRIGGER IF EXISTS audit_logs_no_update');
        $db->exec('DROP TRIGGER IF EXISTS audit_logs_no_delete');
    }
};
