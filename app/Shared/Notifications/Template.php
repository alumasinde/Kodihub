<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

/** Message copy before placeholders are filled. $id is null when it came from config/messages.php. */
final class Template
{
    public function __construct(
        public readonly ?int $id,
        public readonly string $code,
        public readonly string $body,
    ) {
    }
}
