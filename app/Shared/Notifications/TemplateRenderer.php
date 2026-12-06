<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

use InvalidArgumentException;

/**
 * Fills {placeholders}. Values are cleaned (no control characters, capped length) because
 * some come from users, e.g. a building name. Any placeholder left unfilled is an error.
 */
final class TemplateRenderer
{
    private const VALUE_MAX = 120;

    /** @param array<string, string> $globals Always available, cannot be overridden: ['app.name' => 'KodiHub']. */
    public function __construct(
        private readonly TemplateSource $source,
        private readonly array $globals,
    ) {
    }

    /** @param array<string, scalar> $params */
    public function render(string $code, string $channel, string $locale, array $params): Template
    {
        $template = $this->source->find($code, $channel, $locale);
        if ($template === null) {
            throw new InvalidArgumentException("No '{$code}' template for {$channel}.");
        }

        $map = [];
        foreach ($params as $key => $value) {
            if (preg_match('/^[a-z][a-z0-9_]{0,39}$/', (string) $key) !== 1) {
                throw new InvalidArgumentException("Bad placeholder name '{$key}'.");
            }
            $map['{' . $key . '}'] = self::clean((string) $value);
        }
        foreach ($this->globals as $key => $value) {
            $map['{' . $key . '}'] = $value;
        }

        $body = strtr($template->body, $map);
        if (preg_match('/\{[a-z][a-z0-9_.]*\}/', $body, $m) === 1) {
            throw new InvalidArgumentException("Template '{$code}' needs {$m[0]}.");
        }

        return new Template($template->id, $code, $body);
    }

    private static function clean(string $value): string
    {
        $value = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value);

        return mb_substr(trim($value), 0, self::VALUE_MAX);
    }
}
