<?php

declare(strict_types=1);

namespace App\Tests\Fakes;

use App\Shared\Http\HttpClient;
use App\Shared\Http\HttpClientError;
use App\Shared\Http\HttpResponse;

/** Returns a canned response (or throws) and records what was sent. */
final class FakeHttpClient implements HttpClient
{
    /** @var list<array{url: string, form: array<string, string>, headers: array<string, string>}> */
    public array $sent = [];

    public function __construct(private readonly HttpResponse|HttpClientError $reply)
    {
    }

    /** @return array<string, string> The form of the last call. */
    public function lastForm(): array
    {
        return $this->sent[array_key_last($this->sent) ?? 0]['form'] ?? [];
    }

    public function postForm(string $url, array $form, array $headers = []): HttpResponse
    {
        $this->sent[] = ['url' => $url, 'form' => $form, 'headers' => $headers];
        if ($this->reply instanceof HttpClientError) {
            throw $this->reply;
        }

        return $this->reply;
    }
}
