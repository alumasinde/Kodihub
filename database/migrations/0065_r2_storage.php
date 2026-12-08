<?php

declare(strict_types=1);

use App\Core\Migration;

/**
 * Cloudflare R2 storage (design §7).
 * - storage_drivers 'r2' (the old 's3' row stays: no file ever used it, but lookups are never deleted).
 * - upload_sessions.declared_bytes / declared_mime: what the browser said it would send. R2 signs the
 *   upload for exactly that size and type, and /uploads/complete checks the stored object against it.
 */
return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec("INSERT IGNORE INTO storage_drivers (code, label, sort_order) VALUES ('r2', 'Cloudflare R2', 5)");
        $db->exec(<<<'SQL'
ALTER TABLE upload_sessions
    ADD COLUMN declared_bytes INT UNSIGNED NULL AFTER storage_driver_id,
    ADD COLUMN declared_mime  VARCHAR(60)  NULL AFTER declared_bytes
SQL);
    }

    public function down(PDO $db): void
    {
        $db->exec('ALTER TABLE upload_sessions DROP COLUMN declared_mime, DROP COLUMN declared_bytes');
        $db->exec("DELETE FROM storage_drivers WHERE code = 'r2'");
    }
};
