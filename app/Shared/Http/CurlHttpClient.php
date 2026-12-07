<?php

declare(strict_types=1);

namespace App\Shared\Http;

/** curl with strict TLS, short timeouts, no redirects and a capped response size. */
final class CurlHttpClient implements HttpClient
{
    private const MAX_RESPONSE_BYTES = 1048576;

    public function __construct(
        private readonly int $connectTimeout = 5,
        private readonly int $timeout = 15,
    ) {
    }

    public function postForm(string $url, array $form, array $headers = []): HttpResponse
    {
        return $this->send($url, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($form, '', '&', PHP_QUERY_RFC3986),
        ], ['Content-Type' => 'application/x-www-form-urlencoded'] + $headers);
    }

    public function get(string $url, array $query = [], array $headers = []): HttpResponse
    {
        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        return $this->send($url, [CURLOPT_HTTPGET => true], $headers);
    }

    /**
     * @param array<int, mixed>     $options Method-specific curl options.
     * @param array<string, string> $headers
     */
    private function send(string $url, array $options, array $headers): HttpResponse
    {
        if (!str_starts_with($url, 'https://')) {
            throw new HttpClientError('Only https URLs are allowed.');
        }

        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . str_replace(["\r", "\n"], '', $value);
        }

        $body = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, $options + [
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                    return 0; // aborts the transfer
                }
                $body .= $chunk;

                return strlen($chunk);
            },
        ]);

        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($ok === false || $status === 0) {
            throw new HttpClientError('HTTP request failed: ' . ($error !== '' ? $error : 'no response'));
        }

        return new HttpResponse($status, $body);
    }
}
