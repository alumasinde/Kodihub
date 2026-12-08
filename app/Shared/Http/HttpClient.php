<?php

declare(strict_types=1);

namespace App\Shared\Http;

/** Outbound REST calls to providers. One small interface so gateways can be tested with a fake. */
interface HttpClient
{
    /**
     * @param array<string, string> $headers
     * @param array<string, string> $form    Sent as application/x-www-form-urlencoded.
     *
     * @throws HttpClientError on network failure or timeout (never on a 4xx/5xx status)
     */
    public function postForm(string $url, array $form, array $headers = []): HttpResponse;

    /**
     * @param array<string, mixed>  $json    Sent as application/json.
     * @param array<string, string> $headers
     *
     * @throws HttpClientError on network failure or timeout (never on a 4xx/5xx status)
     */
    public function postJson(string $url, array $json, array $headers = []): HttpResponse;

    /**
     * @param array<string, string> $query   Appended as a URL-encoded query string.
     * @param array<string, string> $headers
     *
     * @throws HttpClientError on network failure or timeout (never on a 4xx/5xx status)
     */
    public function get(string $url, array $query = [], array $headers = []): HttpResponse;

    /**
     * Any method with a raw body (object storage: PUT, GET, HEAD, DELETE).
     *
     * @param array<string, string> $headers
     * @param int $maxBytes Largest response body accepted; a bigger one aborts with HttpClientError.
     *
     * @throws HttpClientError on network failure, timeout or an oversized response (never on a 4xx/5xx status)
     */
    public function request(string $method, string $url, array $headers = [], string $body = '', int $maxBytes = 1048576): HttpResponse;
}
