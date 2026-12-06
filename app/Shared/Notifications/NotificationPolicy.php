<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

use InvalidArgumentException;

/** Per-template sending rules from config/notifications.php 'templates'. */
final class NotificationPolicy
{
    /** @param array<string, array{critical?: bool, queue?: string, ttl?: int}> $templates */
    public function __construct(private readonly array $templates)
    {
    }

    public function assertKnown(string $code): void
    {
        if (!isset($this->templates[$code])) {
            throw new InvalidArgumentException("Template '{$code}' has no policy in config/notifications.php.");
        }
    }

    /** Critical messages skip quiet hours, the daily cap and opt-outs. */
    public function isCritical(string $code): bool
    {
        return ($this->templates[$code]['critical'] ?? false) === true;
    }

    public function queue(string $code): string
    {
        return $this->templates[$code]['queue'] ?? 'default';
    }

    /** Seconds a message may wait before it is dropped as stale; 0 = no limit. */
    public function ttl(string $code): int
    {
        return (int) ($this->templates[$code]['ttl'] ?? 0);
    }

    /** @return list<string> */
    public function criticalCodes(): array
    {
        return array_values(array_filter(array_keys($this->templates), fn (string $c): bool => $this->isCritical($c)));
    }
}
