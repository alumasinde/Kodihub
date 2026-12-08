<?php

declare(strict_types=1);

namespace App\Shared\Storage\R2;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * AWS Signature Version 4, the request signing R2's S3 API uses (design §7), written out
 * so no AWS SDK is needed. Two forms:
 *   sign()    headers for a request the server sends itself (Authorization header)
 *   presign() a URL the browser can use until it expires (signature in the query)
 * The secret never leaves this object; only derived signatures are sent.
 */
final class SigV4
{
    public const EMPTY_HASH = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';
    private const ALGORITHM = 'AWS4-HMAC-SHA256';

    public function __construct(
        private readonly string $accessKeyId,
        #[\SensitiveParameter] private readonly string $secretAccessKey,
        private readonly string $region = 'auto',
        private readonly string $service = 's3',
    ) {
    }

    /**
     * @param array<string, string> $headers Headers to sign and send (Host is added from the URL).
     * @param string $payloadHash Hex SHA-256 of the body (EMPTY_HASH for none).
     * @return array<string, string> The headers to send, with x-amz-date, x-amz-content-sha256 and Authorization.
     */
    public function sign(string $method, string $url, array $headers, string $payloadHash, DateTimeImmutable $now): array
    {
        [$host, $path, $query] = self::parse($url);
        $amzDate = self::amzDate($now);
        $headers = array_change_key_case($headers, CASE_LOWER) + [
            'host' => $host,
            'x-amz-content-sha256' => $payloadHash,
            'x-amz-date' => $amzDate,
        ];

        [$canonicalHeaders, $signedHeaders] = self::canonicalHeaders($headers);
        $canonical = implode("\n", [$method, $path, self::canonicalQuery($query), $canonicalHeaders, $signedHeaders, $payloadHash]);
        $scope = $this->scope($now);
        $signature = $this->signature($canonical, $amzDate, $scope, $now);

        unset($headers['host']); // curl sends it from the URL
        $headers['authorization'] = self::ALGORITHM . " Credential={$this->accessKeyId}/{$scope}, SignedHeaders={$signedHeaders}, Signature={$signature}";

        return $headers;
    }

    /**
     * @param array<string, string> $headers Headers the client MUST send with these exact values (e.g. content-type).
     */
    public function presign(string $method, string $url, array $headers, int $ttlSeconds, DateTimeImmutable $now): string
    {
        if ($ttlSeconds < 1 || $ttlSeconds > 604800) {
            throw new InvalidArgumentException('A presigned URL lives between 1 second and 7 days.');
        }
        [$host, $path, $query] = self::parse($url);
        $amzDate = self::amzDate($now);
        $headers = array_change_key_case($headers, CASE_LOWER) + ['host' => $host];
        [$canonicalHeaders, $signedHeaders] = self::canonicalHeaders($headers);
        $scope = $this->scope($now);

        $query += [
            'X-Amz-Algorithm' => self::ALGORITHM,
            'X-Amz-Credential' => "{$this->accessKeyId}/{$scope}",
            'X-Amz-Date' => $amzDate,
            'X-Amz-Expires' => (string) $ttlSeconds,
            'X-Amz-SignedHeaders' => $signedHeaders,
        ];
        $canonicalQuery = self::canonicalQuery($query);
        $canonical = implode("\n", [$method, $path, $canonicalQuery, $canonicalHeaders, $signedHeaders, 'UNSIGNED-PAYLOAD']);

        return 'https://' . $host . $path . '?' . $canonicalQuery . '&X-Amz-Signature=' . $this->signature($canonical, $amzDate, $scope, $now);
    }

    /** Encodes one path segment the way S3 expects (RFC 3986; '/' kept between segments by the caller). */
    public static function encodePath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    private function signature(string $canonical, string $amzDate, string $scope, DateTimeImmutable $now): string
    {
        $toSign = implode("\n", [self::ALGORITHM, $amzDate, $scope, hash('sha256', $canonical)]);
        $key = hash_hmac('sha256', self::date($now), 'AWS4' . $this->secretAccessKey, true);
        $key = hash_hmac('sha256', $this->region, $key, true);
        $key = hash_hmac('sha256', $this->service, $key, true);
        $key = hash_hmac('sha256', 'aws4_request', $key, true);

        return hash_hmac('sha256', $toSign, $key);
    }

    private function scope(DateTimeImmutable $now): string
    {
        return self::date($now) . "/{$this->region}/{$this->service}/aws4_request";
    }

    /**
     * @param array<string, string> $headers Lower-case names.
     * @return array{string, string} Canonical header block (each line ends in \n) and the signed header list.
     */
    private static function canonicalHeaders(array $headers): array
    {
        ksort($headers, SORT_STRING);
        $lines = '';
        foreach ($headers as $name => $value) {
            if (preg_match('/^[a-z0-9-]+$/', $name) !== 1 || preg_match('/[\r\n]/', $value) === 1) {
                throw new InvalidArgumentException("Bad header '{$name}'.");
            }
            $lines .= $name . ':' . preg_replace('/\s+/', ' ', trim($value)) . "\n";
        }

        return [$lines, implode(';', array_keys($headers))];
    }

    /** @param array<string, string> $query */
    private static function canonicalQuery(array $query): string
    {
        $pairs = [];
        foreach ($query as $name => $value) {
            $pairs[rawurlencode((string) $name)] = rawurlencode($value);
        }
        ksort($pairs, SORT_STRING);
        $out = [];
        foreach ($pairs as $name => $value) {
            $out[] = $name . '=' . $value;
        }

        return implode('&', $out);
    }

    /** @return array{string, string, array<string, string>} host, already-encoded path, decoded query */
    private static function parse(string $url): array
    {
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || !isset($parts['host'])) {
            throw new InvalidArgumentException('Only https URLs can be signed.');
        }
        $query = [];
        if (isset($parts['query'])) {
            foreach (explode('&', $parts['query']) as $pair) {
                [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
                $query[rawurldecode($name)] = rawurldecode($value);
            }
        }

        return [$parts['host'], $parts['path'] ?? '/', $query];
    }

    private static function amzDate(DateTimeImmutable $now): string
    {
        return $now->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
    }

    private static function date(DateTimeImmutable $now): string
    {
        return $now->setTimezone(new DateTimeZone('UTC'))->format('Ymd');
    }
}
