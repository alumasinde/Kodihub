<?php

declare(strict_types=1);

namespace App\Shared\Notifications\Http;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Shared\Notifications\NotificationRepository;
use App\Shared\Notifications\WhatsAppFallback;
use App\Shared\Notifications\WhatsAppPreferences;
use App\Shared\Support\Clock;

/**
 * Meta WhatsApp webhook (design §18), W1: delivery statuses only.
 *
 *   GET  /hooks/whatsapp  subscription check: echoes hub.challenge for our verify token
 *   POST /hooks/whatsapp  signed with X-Hub-Signature-256 = HMAC-SHA256(raw body, app secret)
 *
 * The signature is checked before anything is parsed; there is no IP allowlist (Meta's
 * ranges change). Events for another phone number are ignored. Replies and button taps
 * (`messages`) are acknowledged but not handled until W2. Meta retries anything that is
 * not a 200, so bad input gets a 4xx and valid input always a quick 200.
 */
final class WhatsAppWebhookController
{
    private const REF_MAX = 120;

    public function __construct(
        private readonly NotificationRepository $repo,
        private readonly WhatsAppFallback $fallback,
        private readonly WhatsAppPreferences $preferences,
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
