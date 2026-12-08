<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Decides whether one message goes by WhatsApp (design §18), and builds it. Two ways:
 *
 * Template: the template has a WhatsApp version and is not critical; the recipient chose
 * WhatsApp (an account's contact_preferences, or an alert sign-up's choice) and is not marked
 * unreachable; the number has not opted out of WhatsApp; and Meta approved the template for
 * the locale (or English).
 *
 * Reply in an open chat: the person's newest message to us, within the last 23 hours, came by
 * WhatsApp (Meta allows free text for 24 hours after it). Then any non-critical message goes
 * back as plain WhatsApp text, with the same words as the SMS and the SMS as fallback.
 *
 * Anything else returns null: the message goes by SMS exactly as before.
 */
final class WhatsAppRouting
{
    /** Hours after the person's last WhatsApp message that we still reply there (Meta: 24). */
    private const WINDOW_HOURS = 23;

    /**
     * @param array<string, string> $languages Our locale => Meta language code.
     * @param list<string> $imagePrefixes URL prefixes a header image may start with (our photo hosts).
     */
    public function __construct(
        private readonly NotificationPolicy $policy,
        private readonly TemplateRepository $templates,
        private readonly WhatsAppPreferences $preferences,
        private readonly NotificationRepository $repo,
        private readonly ButtonPayload $payloads,
        private readonly string $appUrl,
        private readonly array $languages = ['en' => 'en'],
        private readonly array $imagePrefixes = [],
    ) {
    }

    /**
     * @param array<string, scalar> $params
     * @return array{message: WhatsAppTemplateMessage|null, template_id: int|null, body: string, fallback: bool}|null
     */
    public function plan(Recipient $to, string $code, string $locale, array $params, string $smsBody, DateTimeImmutable $now): ?array
    {
        if ($this->policy->isCritical($code) || $this->repo->isSuppressed('whatsapp', $to->phone->e164())) {
            return null;
        }

        return $this->template($to, $code, $locale, $params, $now) ?? $this->reply($to, $smsBody, $now);
    }

    /**
     * @param array<string, scalar> $params
     * @return array{message: WhatsAppTemplateMessage, template_id: int, body: string, fallback: bool}|null
     */
    private function template(Recipient $to, string $code, string $locale, array $params, DateTimeImmutable $now): ?array
    {
        $spec = $this->policy->whatsapp($code);
        if ($spec === null) {
            return null;
        }
        $chose = $to->userId !== null ? $this->preferences->wantsWhatsApp($to->userId, $now) : $to->whatsapp;
        if (!$chose) {
            return null;
        }
        $template = $this->templates->approvedWhatsApp($code, isset($this->languages[$locale]) ? $locale : 'en');
        if ($template === null || $template['name'] !== $spec['template']) {
            return null; // not approved yet, paused, or a row that does not match the config
        }

        $values = [];
        foreach ($spec['params'] as $name) {
            if (!array_key_exists($name, $params)) {
                throw new InvalidArgumentException("WhatsApp template '{$code}' needs {{$name}}.");
            }
            $values[] = WhatsAppTemplateMessage::cleanParam((string) $params[$name]);
        }

        $buttons = [];
        foreach ($spec['buttons'] as $button) {
            if ($button['type'] === 'url') {
                $suffix = $this->urlSuffix((string) ($params[$button['value']] ?? ''), $button['prefix']);
                if ($suffix === null) {
                    return null; // a link that is not ours: SMS carries it as text instead
                }
                $buttons[] = ['type' => 'url', 'value' => $suffix];
                continue;
            }
            $ref = $spec['ref'] === null ? null : ($params[$spec['ref']] ?? null);
            if ($spec['kind'] === null || !is_int($ref)) {
                throw new InvalidArgumentException("WhatsApp template '{$code}' needs an integer {{$spec['ref']}} for its buttons.");
            }
            $buttons[] = ['type' => 'payload', 'value' => $this->payloads->make($spec['kind'], $ref, $button['value'], $to->phone->e164())];
        }

        $image = null;
        if ($spec['image'] !== null) {
            $image = (string) ($params[$spec['image']] ?? '');
            if (!$this->isOurImage($image)) {
                return null; // no photo, or not one of ours: SMS instead
            }
        }

        return [
            'message' => new WhatsAppTemplateMessage($template['name'], $template['language'], $values, $buttons, $image),
            'template_id' => $template['id'],
            'body' => self::preview($template['body'], $values, $buttons),
            'fallback' => $spec['fallback'],
        ];
    }

    /** @return array{message: null, template_id: null, body: string, fallback: bool}|null */
    private function reply(Recipient $to, string $smsBody, DateTimeImmutable $now): ?array
    {
        $last = $this->repo->lastInboundChannel($to->phone->e164(), $now->modify('-' . self::WINDOW_HOURS . ' hours'));

        return $last === 'whatsapp' ? ['message' => null, 'template_id' => null, 'body' => $smsBody, 'fallback' => true] : null;
    }

    /** The part of an app link after app.url + prefix; null when the link is not one of ours. */
    private function urlSuffix(string $link, string $prefix): ?string
    {
        $base = rtrim($this->appUrl, '/') . $prefix;
        if ($this->appUrl === '' || !str_starts_with($link, $base)) {
            return null;
        }
        $suffix = substr($link, strlen($base));

        return preg_match('/^[A-Za-z0-9_-]{1,100}$/', $suffix) === 1 ? $suffix : null;
    }

    private function isOurImage(string $url): bool
    {
        foreach ($this->imagePrefixes as $prefix) {
            if ($prefix !== '' && str_starts_with($url, rtrim($prefix, '/') . '/') && !str_contains($url, '..')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Readable copy for the notifications log and sms.txt: {{1}}… filled in.
     *
     * @param list<string> $values
     * @param list<array{type: string, value: string}> $buttons
     */
    private static function preview(string $body, array $values, array $buttons): string
    {
        $map = [];
        foreach ($values as $i => $value) {
            $map['{{' . ($i + 1) . '}}'] = $value;
        }
        $text = strtr($body !== '' ? $body : implode(' | ', $values), $map);
        $labels = array_map(static fn (array $b): string => $b['type'] === 'url' ? '…/' . $b['value'] : 'reply', $buttons);

        return $labels === [] ? $text : $text . ' [buttons: ' . implode(', ', $labels) . ']';
    }
}
