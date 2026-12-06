<?php

declare(strict_types=1);

namespace App\Core\Security;

use RuntimeException;

/**
 * Authenticated encryption (libsodium secretbox) with a key derived from APP_KEY.
 * Used where a secret must sit in the database briefly, e.g. a login code in a queued SMS.
 */
final class SecretBox
{
    private const CONTEXT = 'kodihub.secretbox.v1';

    public function __construct(private readonly string $appKey)
    {
    }

    public function seal(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return sodium_bin2base64($nonce . sodium_crypto_secretbox($plain, $nonce, $this->key()), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    /** @throws RuntimeException when the value was tampered with or sealed under another key */
    public function open(string $sealed): string
    {
        try {
            $raw = sodium_base642bin($sealed, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        } catch (\SodiumException) {
            throw new RuntimeException('Sealed value is not valid base64.');
        }

        if (strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new RuntimeException('Sealed value is too short.');
        }

        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->key(),
        );
        if ($plain === false) {
            throw new RuntimeException('Sealed value failed authentication.');
        }

        return $plain;
    }

    private function key(): string
    {
        if ($this->appKey === '') {
            throw new RuntimeException('APP_KEY is empty. Run `php bin/console key:generate`.');
        }

        return sodium_crypto_generichash(self::CONTEXT, $this->appKey, SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }
}
