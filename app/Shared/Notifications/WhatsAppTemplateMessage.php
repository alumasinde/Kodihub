<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

use InvalidArgumentException;

/**
 * One approved WhatsApp template, filled: its Meta name and language, the body
 * parameters in {{1}}, {{2}}… order, and the variable part of its URL button.
 * Built only from server-side values (design §18); cleaned again here because
 * Meta rejects newlines, tabs and long runs of spaces in parameters.
 */
final class WhatsAppTemplateMessage
{
    /** Meta's documented limit is larger; ours keeps messages short and predictable. */
    public const PARAM_MAX = 60;

    /** @param list<string> $params */
    public function __construct(
        public readonly string $name,
        public readonly string $language,
        public readonly array $params,
        public readonly ?string $urlSuffix = null,
    ) {
        if (preg_match('/^[a-z0-9_]{1,512}$/', $name) !== 1) {
            throw new InvalidArgumentException("Bad WhatsApp template name '{$name}'.");
        }
        if (preg_match('/^[a-z]{2}(_[A-Z]{2})?$/', $language) !== 1) {
            throw new InvalidArgumentException("Bad WhatsApp language '{$language}'.");
        }
        if ($urlSuffix !== null && preg_match('/^[A-Za-z0-9_-]{1,100}$/', $urlSuffix) !== 1) {
            throw new InvalidArgumentException('A WhatsApp URL button suffix may only hold letters, digits, - and _.');
        }
    }

    public static function cleanParam(string $value): string
    {
        $value = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value); // newlines and tabs are refused by Meta
        $value = (string) preg_replace('/ {2,}/', ' ', trim($value));

        return mb_substr($value, 0, self::PARAM_MAX);
    }

    /** @return array{name: string, language: string, params: list<string>, url_suffix: string|null} */
    public function toArray(): array
    {
        return ['name' => $this->name, 'language' => $this->language, 'params' => $this->params, 'url_suffix' => $this->urlSuffix];
    }

    /** @param array<mixed> $data */
    public static function fromArray(array $data): self
    {
        $params = [];
        foreach (is_array($data['params'] ?? null) ? $data['params'] : [] as $param) {
            $params[] = is_scalar($param) ? (string) $param : '';
        }

        return new self(
            is_string($data['name'] ?? null) ? $data['name'] : '',
            is_string($data['language'] ?? null) ? $data['language'] : '',
            $params,
            is_string($data['url_suffix'] ?? null) ? $data['url_suffix'] : null,
        );
    }
}
