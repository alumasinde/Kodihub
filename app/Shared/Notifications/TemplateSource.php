<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

interface TemplateSource
{
    public function find(string $code, string $channel, string $locale): ?Template;
}
