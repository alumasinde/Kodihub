<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

use InvalidArgumentException;

/** Per-template sending rules from config/notifications.php 'templates'. */
final class NotificationPolicy
{
    /** @param array<string, array{critical?: bool, queue?: string, ttl?: int, whatsapp?: array<string, mixed>}> $templates */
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

    /**
     * The WhatsApp version of a template, or null when it has none. Critical templates
     * (login codes, security notices, opt-out replies) never go by WhatsApp (design §18).
     *
     * Buttons, in the template's order: ['reply' => answer] (quick reply, payload signed for
     * `kind` and the id in placeholder `ref`) or ['url' => placeholder, 'prefix' => '/r/'].
     *
     * @return array{template: string, params: list<string>, buttons: list<array{type: string, value: string, prefix: string}>, kind: string|null, ref: string|null, image: string|null, fallback: bool}|null
     */
    public function whatsapp(string $code): ?array
    {
        $spec = $this->templates[$code]['whatsapp'] ?? null;
        if (!is_array($spec) || $this->isCritical($code) || !is_string($spec['template'] ?? null) || $spec['template'] === '') {
            return null;
        }
        $params = [];
        foreach (is_array($spec['params'] ?? null) ? $spec['params'] : [] as $param) {
            if (is_string($param)) {
                $params[] = $param;
            }
        }
        $buttons = [];
        foreach (is_array($spec['buttons'] ?? null) ? $spec['buttons'] : [] as $button) {
            if (is_array($button) && is_string($button['reply'] ?? null)) {
                $buttons[] = ['type' => 'reply', 'value' => $button['reply'], 'prefix' => ''];
            } elseif (is_array($button) && is_string($button['url'] ?? null) && is_string($button['prefix'] ?? null)) {
                $buttons[] = ['type' => 'url', 'value' => $button['url'], 'prefix' => $button['prefix']];
            }
        }
        $string = static fn (mixed $v): ?string => is_string($v) && $v !== '' ? $v : null;

        return [
            'template' => $spec['template'],
            'params' => $params,
            'buttons' => $buttons,
            'kind' => $string($spec['kind'] ?? null),
            'ref' => $string($spec['ref'] ?? null),
            'image' => $string($spec['image'] ?? null),
            'fallback' => ($spec['fallback'] ?? false) === true,
        ];
    }

    /** @return list<string> Codes that have a WhatsApp version. */
    public function whatsappCodes(): array
    {
        return array_values(array_filter(array_keys($this->templates), fn (string $c): bool => $this->whatsapp($c) !== null));
    }

    /** @return list<string> */
    public function criticalCodes(): array
    {
        return array_values(array_filter(array_keys($this->templates), fn (string $c): bool => $this->isCritical($c)));
    }
}
