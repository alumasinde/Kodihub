<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Core\Security\Hasher;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class HasherTest extends TestCase
{
    public function testKeyedIsDeterministicAndVerifiable(): void
    {
        $hasher = new Hasher('test-key');

        $hash = $hasher->keyed('+254712345678');

        self::assertSame(hash_hmac('sha256', '+254712345678', 'test-key'), $hash);
        self::assertTrue($hasher->verify('+254712345678', $hash));
        self::assertFalse($hasher->verify('+254799999999', $hash));
    }

    public function testEmptyKeyThrows(): void
    {
        $this->expectException(RuntimeException::class);
        (new Hasher(''))->keyed('x');
    }
}
