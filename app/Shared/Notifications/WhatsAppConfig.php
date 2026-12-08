<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

use RuntimeException;

/**
 * The 'notifications.whatsapp' settings, checked before WhatsApp is used at all, so
 * a half-configured production setup fails loudly instead of sending to nobody.
 */
final class WhatsAppConfig
{
    /** @param array<string, mixed> $settings */
    public function __construct(private readonly array $settings, private readonly string $env)
    {
    }

    public function gateway(): string
    {
        return is_string($this->settings['gateway'] ?? null) ? $this->settings['gateway'] : 'off';
    }

    public function enabled(): bool
    {
        return $this->gateway() !== 'off';
    }

    public function string(string $key): string
    {
        $value = $this->settings[$key] ?? '';

        return is_scalar($value) ? (string) $value : '';
    }

    public function int(string $key, int $default): int
    {
        $value = $this->settings[$key] ?? null;

        return is_int($value) ? $value : $default;
    }

    /** @return array<string, string> */
    public function languages(): array
    {
        $out = [];
        foreach (is_array($this->settings['languages'] ?? null) ? $this->settings['languages'] : [] as $locale => $code) {
            if (is_string($locale) && is_string($code)) {
                $out[$locale] = $code;
            }
        }

        return $out !== [] ? $out : ['en' => 'en'];
    }

    /** @throws RuntimeException on a setting that would make WhatsApp unsafe or silently broken. */
    public function validate(): void
    {
        $gateway = $this->gateway();
        if (!in_array($gateway, ['off', 'log', 'meta'], true)) {
            throw new RuntimeException("Unknown WHATSAPP_GATEWAY '{$gateway}' (off | log | meta).");
        }
        if ($gateway === 'log' && $this->env === 'production') {
            throw new RuntimeException('WHATSAPP_GATEWAY=log is not allowed in production.');
        }
        if ($gateway !== 'meta') {
            return;
        }
        foreach (['phone_number_id', 'waba_id', 'token', 'app_secret', 'verify_token'] as $key) {
            if ($this->string($key) === '') {
                throw new RuntimeException('WHATSAPP_' . strtoupper($key) . ' is required when WHATSAPP_GATEWAY=meta.');
            }
        }
        foreach (['phone_number_id', 'waba_id'] as $key) {
            if (preg_match('/^\d{5,25}$/', $this->string($key)) !== 1) {
                throw new RuntimeException('WHATSAPP_' . strtoupper($key) . ' must be the numeric id Meta shows.');
            }
        }
        if (strlen($this->string('verify_token')) < 32) {
            throw new RuntimeException('WHATSAPP_VERIFY_TOKEN must be at least 32 characters.');
        }
        if (preg_match('/^v\d{1,3}\.\d$/', $this->string('graph_version')) !== 1) {
            throw new RuntimeException('WHATSAPP_GRAPH_VERSION must look like v23.0.');
        }
    }
}
