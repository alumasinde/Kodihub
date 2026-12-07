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
     * @param array<string, string> $query   Appended as a URL-encoded query string.
     * @param array<string, string> $headers
     *
     * @throws HttpClientError on network failure or timeout (never on a 4xx/5xx status)
     */
    public function get(string $url, array $query = [], array $headers = []): HttpResponse;
}
