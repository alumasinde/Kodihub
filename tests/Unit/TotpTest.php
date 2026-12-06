<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Modules\Accounts\Totp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TotpTest extends TestCase
{
    // RFC 6238 test secret: ASCII "12345678901234567890" in base32.
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    /** RFC 6238 Appendix B vectors, trimmed to 6 digits (we use 6, spec uses 8). */
    /** @return array<int, array{int, string}> */
    public static function vectors(): array
    {
        return [
            [59, '287082'],
            [1111111109, '081804'],
            [1111111111, '050471'],
            [1234567890, '005924'],
            [2000000000, '279037'],
            [20000000000, '353130'],
        ];
    }

    #[DataProvider('vectors')]
    public function testRfc6238Vectors(int $timestamp, string $expected): void
    {
        self::assertSame($expected, Totp::code(self::SECRET, $timestamp));
    }

    public function testVerifyAcceptsCurrentAndPreviousStep(): void
    {
        $now = 1_700_000_000;
        $current = Totp::code(self::SECRET, $now);
        $previous = Totp::code(self::SECRET, $now - 30);

        self::assertTrue(Totp::verify(self::SECRET, $current, $now));
        self::assertTrue(Totp::verify(self::SECRET, $previous, $now));
        self::assertFalse(Totp::verify(self::SECRET, '000000', $now));
        self::assertFalse(Totp::verify(self::SECRET, 'not-a-code', $now));
        self::assertFalse(Totp::verify(self::SECRET, Totp::code(self::SECRET, $now - 60), $now));
    }

    public function testGeneratedSecretVerifiesItself(): void
    {
        $secret = Totp::generateSecret();
        $now = time();

        self::assertTrue(Totp::verify($secret, Totp::code($secret, $now), $now));
    }

    public function testProvisioningUri(): void
    {
        $uri = Totp::provisioningUri('ABC123', '+254712345678', 'KodiHub');

        self::assertStringStartsWith('otpauth://totp/', $uri);
        self::assertStringContainsString('secret=ABC123', $uri);
        self::assertStringContainsString('issuer=KodiHub', $uri);
    }
}
