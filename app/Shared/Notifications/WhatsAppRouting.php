<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Decides whether one message goes by WhatsApp (design §18), and builds it. WhatsApp only
 * when ALL hold: the template has a WhatsApp version and is not critical, the recipient is
 * an account that chose WhatsApp and is not marked unreachable, the number has not opted
 * out of WhatsApp, and Meta approved the template for the locale (or English). Anything
 * else returns null: the message goes by SMS exactly as before.
 */
final class WhatsAppRouting
{
    /** @param array<string, string> $languages Our locale => Meta language code. */
    public function __construct(
        private readonly NotificationPolicy $policy,
        private readonly TemplateRepository $templates,
        private readonly WhatsAppPreferences $preferences,
        private readonly NotificationRepository $repo,
        private readonly string $appUrl,
        private readonly array $languages = ['en' => 'en'],
    ) {
    }

    /**
     * @param array<string, scalar> $params
     * @return array{message: WhatsAppTemplateMessage, template_id: int, body: string, fallback: bool}|null
     */
    public function plan(Recipient $to, string $code, string $locale, array $params, DateTimeImmutable $now): ?array
    {
        $spec = $this->policy->whatsapp($code);
        if ($spec === null || $to->userId === null) {
            return null;
        }
        if (!$this->preferences->wantsWhatsApp($to->userId, $now) || $this->repo->isSuppressed('whatsapp', $to->phone->e164())) {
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

        $suffix = null;
        if ($spec['url'] !== null) {
            $suffix = $this->urlSuffix((string) ($params[$spec['url']['param']] ?? ''), $spec['url']['prefix']);
            if ($suffix === null) {
                return null; // a link that is not ours: SMS carries it as text instead
            }
        }

        $message = new WhatsAppTemplateMessage($template['name'], $template['language'], $values, $suffix);

        return [
            'message' => $message,
            'template_id' => $template['id'],
            'body' => self::preview($template['body'], $values, $suffix),
            'fallback' => $spec['fallback'],
        ];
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

    /**
     * Readable copy for the notifications log and sms.txt: {{1}}… filled in.
     *
     * @param list<string> $values
     */
    private static function preview(string $body, array $values, ?string $suffix): string
    {
        $map = [];
        foreach ($values as $i => $value) {
            $map['{{' . ($i + 1) . '}}'] = $value;
        }
        $text = strtr($body !== '' ? $body : implode(' | ', $values), $map);

        return $suffix === null ? $text : $text . ' [button → …/' . $suffix . ']';
    }
}
