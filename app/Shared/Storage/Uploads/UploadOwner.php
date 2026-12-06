<?php

declare(strict_types=1);

namespace App\Shared\Storage\Uploads;

/**
 * Who may see and finish an upload: a signed-in user, or (local development only, until
 * Accounts in M9) the browser session, stored as a keyed hash so the session id never hits the DB.
 */
final class UploadOwner
{
    private function __construct(
        public readonly ?int $userId,
        public readonly ?string $sessionHash,
    ) {
    }

    public static function user(int $userId): self
    {
        return new self($userId, null);
    }

    public static function session(string $sessionHash): self
    {
        return new self(null, $sessionHash);
    }

    /** @param int|null $userId @param string|null $sessionHash Values from an upload_sessions row. */
    public function owns(?int $userId, ?string $sessionHash): bool
    {
        if ($this->userId !== null) {
            return $userId === $this->userId;
        }

        return $userId === null && $sessionHash !== null && $this->sessionHash !== null
            && hash_equals($sessionHash, $this->sessionHash);
    }

    /** Rate-limit and cap key. */
    public function key(): string
    {
        return $this->userId !== null ? 'u:' . $this->userId : 's:' . $this->sessionHash;
    }
}
