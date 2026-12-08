<?php

declare(strict_types=1);

namespace App\Shared\Notifications\Http;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Shared\Notifications\InboundWhatsApp;
use App\Shared\Notifications\InboundWhatsAppService;
use App\Shared\Notifications\NotificationRepository;
use App\Shared\Notifications\WhatsAppFallback;
use App\Shared\Notifications\WhatsAppPreferences;
use App\Shared\Support\Clock;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Meta WhatsApp webhook (design §18): delivery statuses (W1), and messages people send us:
 * text, button taps and media (W2, handed to InboundWhatsAppService).
 *
 *   GET  /hooks/whatsapp  subscription check: echoes hub.challenge for our verify token
 *   POST /hooks/whatsapp  signed with X-Hub-Signature-256 = HMAC-SHA256(raw body, app secret)
 *
 * The signature is checked before anything is parsed; there is no IP allowlist (Meta's
 * ranges change). Events for another phone number are ignored. Message text is cut to
 * TEXT_MAX with control characters removed; media is never downloaded, only noted. Meta
 * retries anything that is not a 200, so bad input gets a 4xx and valid input a quick 200.
 */
final class WhatsAppWebhookController
{
    private const REF_MAX = 120;
    private const TEXT_MAX = 500;
    /** At most this many messages are taken from one POST (Meta batches a handful). */
    private const MESSAGES_MAX = 50;
    private const MEDIA = ['image', 'audio', 'video', 'document', 'sticker', 'location', 'contacts', 'voice'];

    public function __construct(
        private readonly NotificationRepository $repo,
        private readonly WhatsAppFallback $fallback,
        private readonly WhatsAppPreferences $preferences,
        private readonly InboundWhatsAppService $inbound,
        private readonly Clock $clock,
        private readonly string $appSecret,
        private readonly string $verifyToken,
        private readonly string $phoneNumberId,
    ) {
    }

    /** @param array<string, string> $vars */
    public function verify(Request $request, array $vars): Response
    {
        $mode = $request->query['hub_mode'] ?? $request->query['hub.mode'] ?? '';
        $token = $request->query['hub_verify_token'] ?? $request->query['hub.verify_token'] ?? '';
        $challenge = $request->query['hub_challenge'] ?? $request->query['hub.challenge'] ?? '';

        if ($this->verifyToken === '' || $mode !== 'subscribe' || !hash_equals($this->verifyToken, $token)) {
            throw HttpException::forbidden('Bad verify token.');
        }
        if (preg_match('/^[A-Za-z0-9_-]{1,128}$/', $challenge) !== 1) {
            throw HttpException::badRequest('Bad challenge.');
        }

        return Response::text($challenge);
    }

    /** @param array<string, string> $vars */
    public function receive(Request $request, array $vars): Response
    {
        $raw = $request->rawBody;
        if ($raw === '' || strlen($raw) > Request::RAW_BODY_MAX) {
            throw HttpException::badRequest('Empty or oversized body.');
        }
        if (!$this->signatureOk($raw, (string) $request->header('X-Hub-Signature-256'))) {
            throw HttpException::forbidden('Bad signature.');
        }

        $data = json_decode($raw, true, 32);
        if (!is_array($data) || ($data['object'] ?? null) !== 'whatsapp_business_account') {
            throw HttpException::badRequest('Not a WhatsApp Business event.');
        }

        $recorded = 0;
        foreach (self::list($data['entry'] ?? null) as $entry) {
            foreach (self::list($entry['changes'] ?? null) as $change) {
                $value = is_array($change['value'] ?? null) ? $change['value'] : [];
                $for = $value['metadata']['phone_number_id'] ?? null;
                if (($change['field'] ?? null) !== 'messages' || ($this->phoneNumberId !== '' && $for !== $this->phoneNumberId)) {
                    continue;
                }
                foreach (self::list($value['statuses'] ?? null) as $status) {
                    $recorded += $this->status($status) ? 1 : 0;
                }
                foreach (array_slice(self::list($value['messages'] ?? null), 0, self::MESSAGES_MAX) as $message) {
                    $recorded += $this->message($message) ? 1 : 0;
                }
            }
        }

        return Response::json(['status' => 'ok', 'recorded' => $recorded]);
    }

    /** @param array<mixed> $status */
    private function status(array $status): bool
    {
        $ref = is_string($status['id'] ?? null) ? mb_substr($status['id'], 0, self::REF_MAX) : '';
        $state = is_string($status['status'] ?? null) ? $status['status'] : '';
        if ($ref === '') {
            return false;
        }
        $row = $this->repo->findByRef($ref);
        if ($row === null || $row['channel'] !== 'whatsapp') {
            return false; // not ours (another app on the number) or not a WhatsApp row
        }

        $now = $this->clock->now();
        switch ($state) {
            case 'delivered':
            case 'read':
                $changed = $this->repo->recordWhatsAppSeen($ref, $state === 'read', $now);
                if ($changed && $row['user_id'] !== null) {
                    $this->preferences->recordSuccess($row['user_id']);
                }

                return $changed;
            case 'failed':
                $error = self::list($status['errors'] ?? null)[0] ?? [];
                $code = is_scalar($error['code'] ?? null) ? (string) $error['code'] : '?';
                $title = is_string($error['title'] ?? null) ? $error['title'] : 'failed';
                $why = mb_substr("WhatsApp {$code}: " . preg_replace('/[\x00-\x1F\x7F]/u', '', $title), 0, 120);
                $this->repo->setProviderError($row['id'], $why);

                return $this->fallback->fallBack($row['id'], $why) !== null || $row['status'] === 'sent';
            default:
                return false; // 'sent' is already recorded when Meta accepted the message
        }
    }

    /** @param array<mixed> $message */
    private function message(array $message): bool
    {
        $ref = is_string($message['id'] ?? null) ? mb_substr($message['id'], 0, self::REF_MAX) : '';
        $from = is_string($message['from'] ?? null) ? $message['from'] : '';
        if ($ref === '' || preg_match('/^\+?[0-9]{6,15}$/', $from) !== 1) {
            return false;
        }
        $type = is_string($message['type'] ?? null) ? $message['type'] : '';
        $part = is_array($message[$type] ?? null) ? $message[$type] : [];
        $text = '';
        $payload = null;
        $media = null;

        if ($type === 'text') {
            $text = is_string($part['body'] ?? null) ? $part['body'] : '';
        } elseif ($type === 'button') { // a quick reply on one of our templates
            $text = is_string($part['text'] ?? null) ? $part['text'] : '';
            $payload = is_string($part['payload'] ?? null) ? $part['payload'] : null;
        } elseif ($type === 'interactive') {
            $reply = is_array($part['button_reply'] ?? null) ? $part['button_reply'] : [];
            $text = is_string($reply['title'] ?? null) ? $reply['title'] : '';
            $payload = is_string($reply['id'] ?? null) ? $reply['id'] : null;
        } elseif (in_array($type, self::MEDIA, true)) {
            $media = $type;
            $text = is_string($part['caption'] ?? null) ? $part['caption'] : '';
        } else {
            $media = 'other'; // reactions, orders, unsupported…: noted, answered with the media reply
        }

        $text = mb_substr(trim((string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/u', ' ', $text)), 0, self::TEXT_MAX);
        if ($payload !== null && strlen($payload) > 160) {
            $payload = null;
        }
        $at = is_numeric($message['timestamp'] ?? null) ? (int) $message['timestamp'] : 0;
        $now = $this->clock->now();
        $receivedAt = $at > 0 && $at <= $now->getTimestamp() + 300
            ? (new DateTimeImmutable('@' . $at))->setTimezone(new DateTimeZone('UTC'))
            : $now;

        return $this->inbound->receive(new InboundWhatsApp($ref, '+' . ltrim($from, '+'), $text, $payload, $media, $receivedAt));
    }

    private function signatureOk(string $raw, string $header): bool
    {
        if ($this->appSecret === '' || !str_starts_with($header, 'sha256=')) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $raw, $this->appSecret), strtolower(substr($header, 7)));
    }

    /** @return list<array<mixed>> */
    private static function list(mixed $value): array
    {
        $out = [];
        foreach (is_array($value) ? $value : [] as $item) {
            if (is_array($item)) {
                $out[] = $item;
            }
        }

        return $out;
    }
}
