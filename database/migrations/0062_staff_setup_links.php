<?php

declare(strict_types=1);

use App\Core\Migration;

/**
 * Office staff (admin, moderator, editor) sign in with email + password only
 * (design §7). Their accounts are created on the server with `staff:create`,
 * which prints a one-time link where the person picks their own password, so a
 * password never passes through a terminal or another admin. Only a keyed hash
 * of the link token is stored; it expires and is cleared on use.
 *
 * totp_last_step: the last authenticator time step accepted for the account,
 * so a code (seen over a shoulder, or replayed) works only once.
 */
return new class implements Migration {
    public function up(PDO $db): void
    {
        $db->exec('ALTER TABLE users
            ADD COLUMN password_setup_hash       CHAR(64) NULL AFTER password_locked_until,
            ADD COLUMN password_setup_expires_at DATETIME NULL AFTER password_setup_hash,
            ADD COLUMN totp_last_step            BIGINT UNSIGNED NULL AFTER totp_secret_enc,
            ADD UNIQUE INDEX uq_users_password_setup (password_setup_hash)');
    }

    public function down(PDO $db): void
    {
        $db->exec('ALTER TABLE users DROP INDEX uq_users_password_setup, DROP COLUMN totp_last_step,
            DROP COLUMN password_setup_expires_at, DROP COLUMN password_setup_hash');
    }
};
