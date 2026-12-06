<?php

declare(strict_types=1);

namespace App\Tests\Fakes;

use App\Shared\Http\HttpClient;
use App\Shared\Http\HttpClientError;
use App\Shared\Http\HttpResponse;
use Closure;

/** Returns a canned response, a computed one (Closure: url, params => response) or throws; records what was sent. */
final class FakeHttpClient implements HttpClient
{
    /** @var list<array{url: string, form: array<string, string>, headers: array<string, string>}> */
    public array $sent = [];

    /** @param HttpResponse|HttpClientError|Closure(string, array<string, string>): HttpResponse $reply */
    public function __construct(private readonly HttpResponse|HttpClientError|Closure $reply)
    {
    }

    /** @return array<string, string> The form of the last call. */
    public function lastForm(): array
    {
        return $this->sent[array_key_last($this->sent) ?? 0]['form'] ?? [];
    }

    public function postForm(string $url, array $form, array $headers = []): HttpResponse
    {
        return $this->answer($url, $form, $headers);
    }

    public function get(string $url, array $query = [], array $headers = []): HttpResponse
    {
        return $this->answer($url, $query, $headers);
    }

    /**
     * @param array<string, string> $params
     * @param array<string, string> $headers
     */
    private function answer(string $url, array $params, array $headers): HttpResponse
    {
        $this->sent[] = ['url' => $url, 'form' => $params, 'headers' => $headers];
        if ($this->reply instanceof HttpClientError) {
            throw $this->reply;
        }

        return $this->reply instanceof Closure ? ($this->reply)($url, $params) : $this->reply;
    }
}
