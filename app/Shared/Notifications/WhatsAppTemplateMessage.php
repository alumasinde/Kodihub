<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

use InvalidArgumentException;

/**
 * One approved WhatsApp template, filled: its Meta name and language, the body parameters
 * in {{1}}, {{2}}… order, an optional header image, and its buttons in their template order:
 *   url      the variable part of a URL button (the template fixes the host and path)
 *   payload  a quick-reply payload (signed, see ButtonPayload)
 * Built only from server-side values (design §18); cleaned again here because Meta rejects
 * newlines, tabs and long runs of spaces in parameters.
 */
final class WhatsAppTemplateMessage
{
    /** Meta's documented limit is larger; ours keeps messages short and predictable. */
    public const PARAM_MAX = 60;

    /**
     * @param list<string> $params
     * @param list<array{type: string, value: string}> $buttons
     */
    public function __construct(
        public readonly string $name,
        public readonly string $language,
        public readonly array $params,
        public readonly array $buttons = [],
        public readonly ?string $headerImage = null,
    ) {
        if (preg_match('/^[a-z0-9_]{1,512}$/', $name) !== 1) {
            throw new InvalidArgumentException("Bad WhatsApp template name '{$name}'.");
        }
        if (preg_match('/^[a-z]{2}(_[A-Z]{2})?$/', $language) !== 1) {
            throw new InvalidArgumentException("Bad WhatsApp language '{$language}'.");
        }
        if (count($buttons) > 10) {
            throw new InvalidArgumentException('A WhatsApp template has at most 10 buttons.');
        }
        foreach ($buttons as $button) {
            $ok = match ($button['type']) {
                'url' => preg_match('/^[A-Za-z0-9_-]{1,100}$/', $button['value']) === 1,
                'payload' => preg_match('/^[A-Za-z0-9._-]{1,64}$/', $button['value']) === 1,
                default => false,
            };
            if (!$ok) {
                throw new InvalidArgumentException('A WhatsApp button may only carry letters, digits, ".", "-" and "_".');
            }
        }
        if ($headerImage !== null && (preg_match('#^https?://[A-Za-z0-9.-]+(?::\d{1,5})?/[A-Za-z0-9/._-]{1,200}$#', $headerImage) !== 1)) {
            throw new InvalidArgumentException('A WhatsApp header image must be one of our photo URLs.');
        }
    }

    public static function cleanParam(string $value): string
    {
        $value = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value); // newlines and tabs are refused by Meta
        $value = (string) preg_replace('/ {2,}/', ' ', trim($value));

        return mb_substr($value, 0, self::PARAM_MAX);
    }

    /** @return array{name: string, language: string, params: list<string>, buttons: list<array{type: string, value: string}>, header_image: string|null} */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'language' => $this->language,
            'params' => $this->params,
            'buttons' => $this->buttons,
            'header_image' => $this->headerImage,
        ];
    }

    /** @param array<mixed> $data */
    public static function fromArray(array $data): self
    {
        $params = [];
        foreach (is_array($data['params'] ?? null) ? $data['params'] : [] as $param) {
            $params[] = is_scalar($param) ? (string) $param : '';
        }
        $buttons = [];
        foreach (is_array($data['buttons'] ?? null) ? $data['buttons'] : [] as $button) {
            if (is_array($button) && is_string($button['type'] ?? null) && is_string($button['value'] ?? null)) {
                $buttons[] = ['type' => $button['type'], 'value' => $button['value']];
            }
        }

        return new self(
            is_string($data['name'] ?? null) ? $data['name'] : '',
            is_string($data['language'] ?? null) ? $data['language'] : '',
            $params,
            $buttons,
            is_string($data['header_image'] ?? null) ? $data['header_image'] : null,
        );
    }
}
