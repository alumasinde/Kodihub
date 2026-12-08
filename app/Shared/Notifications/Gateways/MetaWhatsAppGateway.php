<?php

declare(strict_types=1);

namespace App\Shared\Notifications\Gateways;

use App\Shared\Http\HttpClient;
use App\Shared\Http\HttpClientError;
use App\Shared\Notifications\SendResult;
use App\Shared\Notifications\WhatsAppTemplateMessage;

/**
 * Meta WhatsApp Cloud API, called directly over REST (design §18). The token travels
 * only in the Authorization header and is never logged or stored.
 *
 * Error codes are Meta's; they change over time, so anything not listed is retried
 * (a retry that keeps failing ends as a failure and the SMS copy goes instead).
 */
final class MetaWhatsAppGateway implements WhatsAppGateway
{
    private const BASE = 'https://graph.facebook.com/';

    /** Codes that sending again will not fix: fall back to SMS now. */
    private const PERMANENT = [
        100 => 'Invalid parameter',
        131008 => 'Required parameter is missing',
        131009 => 'Parameter value is not valid',
        131021 => 'Recipient cannot be the sender',
        131026 => 'Message undeliverable (not on WhatsApp, or old app)',
        131030 => 'Recipient not in the allowed list (test number)',
        131047 => 'Re-engagement message (outside the 24-hour window)',
        131049 => 'Meta chose not to deliver (ecosystem engagement)',
        131050 => 'Recipient stopped marketing messages',
        131051 => 'Unsupported message type',
        132000 => 'Template parameter count mismatch',
        132001 => 'Template does not exist in this language',
        132005 => 'Template text too long',
        132007 => 'Template format character policy violated',
        132012 => 'Template parameter format mismatch',
        132015 => 'Template is paused',
        132016 => 'Template is disabled',
        133010 => 'Phone number not registered',
    ];

    /** Pages of templates read at most (100 each): a guard against a paging loop. */
    private const MAX_PAGES = 20;

    public function __construct(
        private readonly HttpClient $http,
        private readonly string $phoneNumberId,
        private readonly string $wabaId,
        private readonly string $token,
        private readonly string $graphVersion,
    ) {
    }

    public function send(string $to, WhatsAppTemplateMessage $message): SendResult
    {
        if ($this->phoneNumberId === '' || $this->token === '') {
            return SendResult::retryLater('WhatsApp is not configured (WHATSAPP_PHONE_NUMBER_ID, WHATSAPP_TOKEN).');
        }

        $components = [];
        if ($message->headerImage !== null) {
            $components[] = ['type' => 'header', 'parameters' => [['type' => 'image', 'image' => ['link' => $message->headerImage]]]];
        }
        if ($message->params !== []) {
            $components[] = [
                'type' => 'body',
                'parameters' => array_map(static fn (string $p): array => ['type' => 'text', 'text' => $p], $message->params),
            ];
        }
        foreach ($message->buttons as $index => $button) {
            $components[] = $button['type'] === 'url'
                ? ['type' => 'button', 'sub_type' => 'url', 'index' => (string) $index, 'parameters' => [['type' => 'text', 'text' => $button['value']]]]
                : ['type' => 'button', 'sub_type' => 'quick_reply', 'index' => (string) $index, 'parameters' => [['type' => 'payload', 'payload' => $button['value']]]];
        }

        $template = ['name' => $message->name, 'language' => ['code' => $message->language]];
        if ($components !== []) {
            $template['components'] = $components;
        }

        return $this->post($to, ['type' => 'template', 'template' => $template]);
    }

    public function sendText(string $to, string $body): SendResult
    {
        if ($this->phoneNumberId === '' || $this->token === '') {
            return SendResult::retryLater('WhatsApp is not configured (WHATSAPP_PHONE_NUMBER_ID, WHATSAPP_TOKEN).');
        }

        // No link previews: they would fetch the page and show its image to the reader.
        return $this->post($to, ['type' => 'text', 'text' => ['body' => mb_substr($body, 0, 4096), 'preview_url' => false]]);
    }

    /** @param array<string, mixed> $message */
    private function post(string $to, array $message): SendResult
    {
        try {
            $response = $this->http->postJson(
                $this->url($this->phoneNumberId . '/messages'),
                ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => ltrim($to, '+')] + $message,
                $this->headers(),
            );
        } catch (HttpClientError $e) {
            return SendResult::retryLater($e->getMessage());
        }

        $data = $response->json() ?? [];
        $id = $data['messages'][0]['id'] ?? null;
        if ($response->status >= 200 && $response->status < 300 && is_string($id) && $id !== '') {
            return SendResult::sent($id);
        }

        $error = is_array($data['error'] ?? null) ? $data['error'] : [];
        $code = (int) ($error['code'] ?? 0);
        $why = self::PERMANENT[$code] ?? (is_string($error['message'] ?? null) ? mb_substr($error['message'], 0, 120) : "HTTP {$response->status}");
        if (isset(self::PERMANENT[$code])) {
            return SendResult::failed("WhatsApp {$code}: {$why}");
        }

        // Throttling (130429, 131048, 131056), 5xx, an expired token being rotated, anything new.
        return SendResult::retryLater("WhatsApp {$code}: {$why}");
    }

    public function templates(): array
    {
        if ($this->wabaId === '' || $this->token === '') {
            throw new HttpClientError('WhatsApp is not configured (WHATSAPP_WABA_ID, WHATSAPP_TOKEN).');
        }

        $out = [];
        $url = $this->url($this->wabaId . '/message_templates');
        $query = ['fields' => 'name,language,status,components', 'limit' => '100'];
        for ($page = 0; $page < self::MAX_PAGES && $url !== null; $page++) {
            $response = $this->http->get($url, $query, $this->headers());
            if ($response->status !== 200) {
                throw new HttpClientError("WhatsApp templates: HTTP {$response->status}");
            }
            $data = $response->json() ?? [];
            foreach (is_array($data['data'] ?? null) ? $data['data'] : [] as $row) {
                if (!is_array($row) || !is_string($row['name'] ?? null) || !is_string($row['language'] ?? null)) {
                    continue;
                }
                $out[] = [
                    'name' => $row['name'],
                    'language' => $row['language'],
                    'status' => strtolower(is_string($row['status'] ?? null) ? $row['status'] : 'unknown'),
                    'body' => self::bodyText($row['components'] ?? null),
                ];
            }
            // Follow Meta's own next link only (it already carries the query), never another host.
            $next = $data['paging']['next'] ?? null;
            $url = is_string($next) && str_starts_with($next, self::BASE) ? $next : null;
            $query = [];
        }

        return $out;
    }

    private function url(string $path): string
    {
        return self::BASE . rawurlencode($this->graphVersion) . '/' . $path;
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['Authorization' => 'Bearer ' . $this->token, 'Accept' => 'application/json'];
    }

    private static function bodyText(mixed $components): string
    {
        foreach (is_array($components) ? $components : [] as $component) {
            if (is_array($component) && ($component['type'] ?? null) === 'BODY' && is_string($component['text'] ?? null)) {
                return $component['text'];
            }
        }

        return '';
    }
}
