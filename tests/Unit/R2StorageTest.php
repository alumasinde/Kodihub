<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Security\SecurityHeaders;
use App\Shared\Http\HttpClientError;
use App\Shared\Http\HttpResponse;
use App\Shared\Storage\FileNotFound;
use App\Shared\Storage\R2\R2Config;
use App\Shared\Storage\R2\R2Storage;
use App\Shared\Storage\R2\SigV4;
use App\Shared\Support\FrozenClock;
use App\Tests\Fakes\FakeHttpClient;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class R2StorageTest extends TestCase
{
    private const ACCOUNT = '0123456789abcdef0123456789abcdef';

    /** AWS's published Signature V4 examples (S3 docs, "examplebucket", 24 May 2013). */
    public function testSignerMatchesAwsPublishedExamples(): void
    {
        $signer = new SigV4('AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'us-east-1', 's3');
        $now = new DateTimeImmutable('2013-05-24T00:00:00Z');

        $url = $signer->presign('GET', 'https://examplebucket.s3.amazonaws.com/test.txt', [], 86400, $now);
        self::assertStringEndsWith('X-Amz-Signature=aeeed9bbccd4d02ee5c0109b86d86835f995330da4c265957d157751f604d404', $url);

        $headers = $signer->sign('GET', 'https://examplebucket.s3.amazonaws.com/test.txt', ['Range' => 'bytes=0-9'], SigV4::EMPTY_HASH, $now);
        self::assertStringEndsWith('Signature=f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41', $headers['authorization']);
        self::assertSame('20130524T000000Z', $headers['x-amz-date']);
        self::assertStringNotContainsString('wJalrXUtnFEMI', (string) json_encode($headers), 'the secret is never sent');
    }

    public function testSignerRefusesHeaderInjectionAndNonHttps(): void
    {
        $signer = new SigV4('AKIAEXAMPLE', 'secret-secret-secret');
        foreach ([
            static fn () => $signer->sign('PUT', 'https://a.example/b', ['content-type' => "image/png\r\nx-evil: 1"], SigV4::EMPTY_HASH, new DateTimeImmutable()),
            static fn () => $signer->presign('GET', 'http://a.example/b', [], 60, new DateTimeImmutable()),
            static fn () => $signer->presign('GET', 'https://a.example/b', [], 604801, new DateTimeImmutable()),
        ] as $i => $call) {
            try {
                $call();
                self::fail("accepted bad input #{$i}");
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    private FakeHttpClient $http;

    /** @param \Closure(string, array<string, string>): HttpResponse|HttpResponse $reply */
    private function storage(\Closure|HttpResponse $reply = new HttpResponse(200, '')): R2Storage
    {
        $this->http = new FakeHttpClient($reply);

        return new R2Storage($this->http, new SigV4('AKIAEXAMPLEKEY12345', 'secret-secret-secret-secret'), new FrozenClock('2026-12-08 10:00:00'),
            self::ACCOUNT, 'kh-photos', 'kh-incoming', 'https://files.example.com');
    }

    public function testKeysGoToTheirBucketSignedAndPhotosAreCachedForever(): void
    {
        $r2 = $this->storage();
        $r2->put('photos/01JABCDEFGHJKMNPQRSTVWXYZ0.webp', 'webp-bytes', 'image/webp');
        $r2->put('incoming/abc123', 'raw', 'image/jpeg');

        [$photo, $incoming] = $this->http->requests;
        self::assertSame('PUT', $photo['method']);
        self::assertSame('https://' . self::ACCOUNT . '.r2.cloudflarestorage.com/kh-photos/photos/01JABCDEFGHJKMNPQRSTVWXYZ0.webp', $photo['url']);
        self::assertSame('https://' . self::ACCOUNT . '.r2.cloudflarestorage.com/kh-incoming/incoming/abc123', $incoming['url']);
        self::assertSame('public, max-age=31536000, immutable', $photo['headers']['cache-control']);
        self::assertArrayNotHasKey('cache-control', $incoming['headers']);
        self::assertSame(hash('sha256', 'webp-bytes'), $photo['headers']['x-amz-content-sha256']);
        self::assertStringStartsWith('AWS4-HMAC-SHA256 Credential=AKIAEXAMPLEKEY12345/20261208/auto/s3/aws4_request', $photo['headers']['authorization']);
        self::assertSame('webp-bytes', $photo['body']);
    }

    public function testReadsAndErrors(): void
    {
        $r2 = $this->storage(static fn (string $url, array $p): HttpResponse => match (true) {
            str_ends_with($url, '/missing') => new HttpResponse(404, '<Error><Code>NoSuchKey</Code></Error>'),
            str_ends_with($url, '/broken') => new HttpResponse(503, '<Error><Code>ServiceUnavailable</Code></Error>'),
            ($p['_method'] ?? '') === 'HEAD' => new HttpResponse(200, '', ['content-length' => '1234', 'content-type' => 'image/JPEG; charset=x']),
            default => new HttpResponse(200, 'bytes'),
        });

        self::assertSame('bytes', $r2->get('incoming/ok'));
        self::assertSame(['bytes' => 1234, 'mime' => 'image/jpeg'], $r2->head('incoming/ok'));
        self::assertNull($r2->head('incoming/missing'));
        self::assertFalse($r2->has('incoming/missing'));
        $r2->delete('incoming/missing'); // a missing key is not an error

        try {
            $r2->get('incoming/missing');
            self::fail('missing should be FileNotFound');
        } catch (FileNotFound) {
            self::addToAssertionCount(1);
        }
        try {
            $r2->get('incoming/broken');
            self::fail('5xx should throw for the worker to retry');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('HTTP 503 ServiceUnavailable', $e->getMessage());
            self::assertStringNotContainsString('secret', $e->getMessage());
        }

        $down = $this->storage(static fn (): HttpResponse => throw new HttpClientError('timeout'));
        $this->expectException(RuntimeException::class);
        $down->put('photos/x.webp', 'b', 'image/webp');
    }

    public function testOnlyPhotosArePublicAndOnlyIncomingCanBePresigned(): void
    {
        $r2 = $this->storage();
        self::assertSame('https://files.example.com/photos/a_thumb.webp', $r2->url('photos/a_thumb.webp'));

        $target = $r2->presignPut('incoming/abc', 'image/png', 4096, 300);
        self::assertSame('PUT', $target['method']);
        self::assertSame(['Content-Type' => 'image/png'], $target['headers']);
        self::assertStringStartsWith('https://' . self::ACCOUNT . '.r2.cloudflarestorage.com/kh-incoming/incoming/abc?', $target['url']);
        self::assertStringContainsString('X-Amz-SignedHeaders=content-length%3Bcontent-type%3Bhost', $target['url']);
        self::assertStringContainsString('X-Amz-Expires=300', $target['url']);
        self::assertStringNotContainsString('secret', $target['url']);
        self::assertSame([], $this->http->requests, 'presigning makes no request');

        foreach ([
            static fn () => $r2->url('incoming/abc'),
            static fn () => $r2->presignPut('photos/a.webp', 'image/png', 10, 300),
            static fn () => $r2->presignPut('incoming/abc', 'image/png', 0, 300),
            static fn () => $r2->put('../etc/passwd', 'x', 'text/plain'),
        ] as $i => $call) {
            try {
                $call();
                self::fail("accepted bad call #{$i}");
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testConfigValidation(): void
    {
        $good = [
            'account_id' => self::ACCOUNT, 'access_key_id' => str_repeat('a', 32), 'secret_access_key' => str_repeat('b', 64),
            'bucket' => 'kodihub-photos', 'incoming_bucket' => 'kodihub-incoming', 'public_url' => 'https://files.kodihub.co.ke',
        ];
        $config = new R2Config($good, 'production');
        $config->validate();
        self::assertSame(self::ACCOUNT . '.r2.cloudflarestorage.com', $config->apiHost());
        self::assertSame('https://files.kodihub.co.ke', $config->publicOrigin());
        self::assertFalse((new R2Config([], 'production'))->configured());
        (new R2Config(['public_url' => 'http://localhost:8080'] + $good, 'local'))->validate();

        foreach ([
            ['account_id' => 'not-an-id'],
            ['secret_access_key' => ''],
            ['bucket' => 'Bad_Bucket'],
            ['incoming_bucket' => 'kodihub-photos'],
            ['public_url' => 'http://files.kodihub.co.ke'],
            ['public_url' => 'https://pub-123.r2.dev'],
            ['public_url' => 'files.kodihub.co.ke'],
        ] as $change) {
            try {
                (new R2Config($change + $good, 'production'))->validate();
                self::fail('accepted ' . json_encode($change));
            } catch (RuntimeException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /**
     * @param list<string> $img
     * @param list<string> $connect
     */
    private static function csp(array $img, array $connect): string
    {
        $headers = new SecurityHeaders(true, '', false, false, $img, $connect);

        return (string) ($headers->handle(new Request('GET', '/'), static fn (): Response => new Response('ok'))->headers()['Content-Security-Policy'] ?? '');
    }

    public function testCspAddsR2OriginsAndRefusesInjectedValues(): void
    {
        $policy = self::csp(['https://files.example.com'], ['https://' . self::ACCOUNT . '.r2.cloudflarestorage.com']);
        self::assertStringContainsString("img-src 'self' data: https://files.example.com;", $policy);
        self::assertStringContainsString("connect-src 'self' https://" . self::ACCOUNT . '.r2.cloudflarestorage.com;', $policy);

        $this->expectException(InvalidArgumentException::class);
        self::csp(['https://x.com; script-src *'], []);
    }
}
