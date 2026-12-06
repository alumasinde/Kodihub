<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Core\Security\SecretBox;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SecretBoxTest extends TestCase
{
    public function testRoundTripAndFreshNonce(): void
    {
        $box = new SecretBox(str_repeat('k', 64));
        $a = $box->seal('KodiHub: your login code is 482913.');

        self::assertSame('KodiHub: your login code is 482913.', $box->open($a));
        self::assertNotSame($a, $box->seal('KodiHub: your login code is 482913.'));
        self::assertStringNotContainsString('482913', $a);
    }

    public function testTamperingIsDetected(): void
    {
        $box = new SecretBox(str_repeat('k', 64));
        $sealed = $box->seal('secret');
        $tampered = substr($sealed, 0, -2) . ($sealed[-2] === 'A' ? 'B' : 'A') . $sealed[-1];

        $this->expectException(RuntimeException::class);
        $box->open($tampered);
    }

    public function testAnotherKeyCannotOpen(): void
    {
        $sealed = (new SecretBox(str_repeat('a', 64)))->seal('secret');

        $this->expectException(RuntimeException::class);
        (new SecretBox(str_repeat('b', 64)))->open($sealed);
    }

    public function testGarbageIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        (new SecretBox(str_repeat('k', 64)))->open('not base64 !!');
    }
}
