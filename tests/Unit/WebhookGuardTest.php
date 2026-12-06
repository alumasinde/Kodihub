<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Shared\Notifications\Http\WebhookGuard;
use PHPUnit\Framework\TestCase;

final class WebhookGuardTest extends TestCase
{
    /**
     * @param array<string, string> $query
     * @param array<string, string> $headers
     */
    private static function request(string $ip, array $query = [], array $headers = []): Request
    {
        return new Request('POST', '/hooks/sms/inbound', $query, [], $headers, [], ['REMOTE_ADDR' => $ip]);
    }

    private static function denied(WebhookGuard $guard, Request $request): bool
    {
        try {
            $guard->check($request);

            return false;
        } catch (HttpException $e) {
            return $e->status() === 403;
        }
    }

    public function testIpAllowListAndSecret(): void
    {
        $guard = new WebhookGuard(['196.201.214.0/24'], 's3cret', 'production');

        self::assertFalse(self::denied($guard, self::request('196.201.214.10', ['secret' => 's3cret'])));
        self::assertFalse(self::denied($guard, self::request('196.201.214.10', [], ['X-Webhook-Secret' => 's3cret'])));
        self::assertTrue(self::denied($guard, self::request('8.8.8.8', ['secret' => 's3cret'])));
        self::assertTrue(self::denied($guard, self::request('196.201.214.10', ['secret' => 'wrong'])));
        self::assertTrue(self::denied($guard, self::request('196.201.214.10')));
    }

    public function testEmptySecretIsOnlyAllowedOutsideProduction(): void
    {
        self::assertFalse(self::denied(new WebhookGuard(['127.0.0.1'], '', 'local'), self::request('127.0.0.1')));
        self::assertTrue(self::denied(new WebhookGuard(['127.0.0.1'], '', 'production'), self::request('127.0.0.1')));
    }
}
