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

    public function postJson(string $url, array $json, array $headers = []): HttpResponse
    {
        return $this->send($url, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($json, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ], ['Content-Type' => 'application/json'] + $headers);
    }

    public function get(string $url, array $query = [], array $headers = []): HttpResponse
    {
        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        return $this->send($url, [CURLOPT_HTTPGET => true], $headers);
    }

    public function request(string $method, string $url, array $headers = [], string $body = '', int $maxBytes = self::MAX_RESPONSE_BYTES): HttpResponse
    {
        $options = match ($method) {
            'GET' => [CURLOPT_HTTPGET => true],
            'HEAD' => [CURLOPT_NOBODY => true],
            'PUT', 'POST', 'DELETE' => [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_POSTFIELDS => $body],
            default => throw new HttpClientError("Method {$method} is not allowed."),
        };

        return $this->send($url, $options, $headers, $maxBytes);
    }

    /**
     * @param array<int, mixed>     $options Method-specific curl options.
     * @param array<string, string> $headers
     */
    private function send(string $url, array $options, array $headers, int $maxBytes = self::MAX_RESPONSE_BYTES): HttpResponse
    {
        if (!str_starts_with($url, 'https://')) {
            throw new HttpClientError('Only https URLs are allowed.');
        }

        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . str_replace(["\r", "\n"], '', $value);
        }

        $body = '';
        $tooBig = false;
        $responseHeaders = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, $options + [
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders): int {
                $pair = explode(':', $line, 2);
                if (count($pair) === 2) {
                    $responseHeaders[strtolower(trim($pair[0]))] = trim($pair[1]);
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body, &$tooBig, $maxBytes): int {
                if (strlen($body) + strlen($chunk) > $maxBytes) {
                    $tooBig = true;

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

        if ($tooBig) {
            throw new HttpClientError("Response larger than {$maxBytes} bytes.");
        }
        if ($ok === false || $status === 0) {
            throw new HttpClientError('HTTP request failed: ' . ($error !== '' ? $error : 'no response'));
        }

        return new HttpResponse($status, $body, $responseHeaders);
    }
}
