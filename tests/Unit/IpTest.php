<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Core\Security\Ip;
use PHPUnit\Framework\TestCase;

final class IpTest extends TestCase
{
    public function testCidrV4(): void
    {
        self::assertTrue(Ip::inCidr('10.0.0.7', '10.0.0.0/8'));
        self::assertTrue(Ip::inCidr('192.168.1.5', '192.168.1.0/24'));
        self::assertFalse(Ip::inCidr('192.168.2.5', '192.168.1.0/24'));
        self::assertTrue(Ip::inCidr('1.2.3.4', '1.2.3.4'));
        self::assertFalse(Ip::inCidr('1.2.3.4', '1.2.3.5'));
        self::assertFalse(Ip::inCidr('::1', '10.0.0.0/8')); // family mismatch never matches
    }

    public function testCidrV6(): void
    {
        self::assertTrue(Ip::inCidr('2001:db8::1', '2001:db8::/32'));
        self::assertFalse(Ip::inCidr('2001:db9::1', '2001:db8::/32'));
        self::assertFalse(Ip::inCidr('1.2.3.4', '2001:db8::/32'));
    }

    public function testRateLimitKeyCollapsesV6To64(): void
    {
        $a = Ip::rateLimitKey('2001:db8:abcd:1234:1111::1');
        $b = Ip::rateLimitKey('2001:db8:abcd:1234:9999::99');

        self::assertSame($a, $b);
        self::assertStringEndsWith('/64', $a);
        self::assertSame('1.2.3.4', Ip::rateLimitKey('1.2.3.4'));
    }
}
