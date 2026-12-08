<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

/**
 * The payload on a WhatsApp quick-reply button (design §18, "Button payloads").
 *
 *   v1.{kind}.{id}.{answer}.{mac}     e.g. v1.r.4182.v.3f9c0a…
 *
 * kind: r renewal · c field consent · a alert sign-up · w WhatsApp welcome.
 * mac: the first 16 hex characters of HMAC-SHA256(key, kind|id|answer|phone), where phone
 * is the number the button was sent to. A tap comes back from a phone; the MAC must verify
 * for THAT phone, so a payload copied to another number does nothing. The key is derived
 * from APP_KEY and used for nothing else.
 */
final class ButtonPayload
{
    public const RENEWAL = 'r';
    public const CONSENT = 'c';
    public const ALERT = 'a';
    public const WELCOME = 'w';
    private const KINDS = [self::RENEWAL, self::CONSENT, self::ALERT, self::WELCOME];
    private const PATTERN = '/^v1\.([a-z])\.([0-9]{1,18})\.([a-z]{1,8})\.([0-9a-f]{16})$/';

    private readonly string $key;

    public function __construct(#[\SensitiveParameter] string $appKey)
    {
        $this->key = hash_hmac('sha256', 'whatsapp-button-payload', $appKey, true);
    }

    public function make(string $kind, int $id, string $answer, string $phoneE164): string
    {
        if (!in_array($kind, self::KINDS, true) || $id < 1 || preg_match('/^[a-z]{1,8}$/', $answer) !== 1) {
            throw new \InvalidArgumentException('Bad button payload parts.');
        }

        return "v1.{$kind}.{$id}.{$answer}." . $this->mac($kind, $id, $answer, $phoneE164);
    }

    /** @return array{kind: string, id: int, answer: string}|null Null for anything forged, copied or malformed. */
    public function verify(string $payload, string $phoneE164): ?array
    {
        if (strlen($payload) > 64 || preg_match(self::PATTERN, $payload, $m) !== 1 || !in_array($m[1], self::KINDS, true)) {
            return null;
        }
        $id = (int) $m[2];
        if ($id < 1 || !hash_equals($this->mac($m[1], $id, $m[3], $phoneE164), $m[4])) {
            return null;
        }

        return ['kind' => $m[1], 'id' => $id, 'answer' => $m[3]];
    }

    private function mac(string $kind, int $id, string $answer, string $phoneE164): string
    {
        return substr(hash_hmac('sha256', "{$kind}|{$id}|{$answer}|{$phoneE164}", $this->key), 0, 16);
    }
}
