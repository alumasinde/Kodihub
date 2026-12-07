<?php

declare(strict_types=1);

use App\Core\Migration;

/**
 * Staff sign-in by email + password (then TOTP, as with the SMS code).
 * The hash is Argon2id from password_hash(); failures lock the account for
 * 30 minutes after 5 in a row. users.email is already UNIQUE (0017).
 */
return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec(<<<'SQL'
ALTER TABLE users
    ADD COLUMN password_hash         VARCHAR(255)      NULL AFTER totp_secret_enc,
    ADD COLUMN password_changed_at   DATETIME          NULL AFTER password_hash,
    ADD COLUMN password_failed_count SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER password_changed_at,
    ADD COLUMN password_locked_until DATETIME          NULL AFTER password_failed_count
SQL);
    }

    public function down(PDO $db): void
    {
        $db->exec('ALTER TABLE users DROP COLUMN password_locked_until, DROP COLUMN password_failed_count,
            DROP COLUMN password_changed_at, DROP COLUMN password_hash');
    }
};
