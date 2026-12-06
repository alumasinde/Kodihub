<?php

declare(strict_types=1);

namespace App\Shared\Storage\Uploads;

use RuntimeException;

/** A refused upload step. $status is the HTTP status the controller answers with. */
final class UploadError extends RuntimeException
{
    private function __construct(string $message, public readonly int $status)
    {
        parent::__construct($message);
    }

    public static function notFound(): self
    {
        return new self('Upload not found.', 404);
    }

    public static function conflict(string $message): self
    {
        return new self($message, 409);
    }

    public static function expired(): self
    {
        return new self('This upload link has expired. Start again.', 410);
    }

    public static function rejected(string $message): self
    {
        return new self($message, 422);
    }

    public static function tooMany(string $message): self
    {
        return new self($message, 429);
    }
}
