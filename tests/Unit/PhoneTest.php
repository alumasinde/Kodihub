<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Shared\Support\InvalidPhone;
use App\Shared\Support\Phone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PhoneTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function validNumbers(): array
    {
        return [
            'local 07' => ['0712345678', '+254712345678'],
            'local 01' => ['0110123456', '+254110123456'],
            'no trunk zero' => ['712345678', '+254712345678'],
            'country code' => ['254712345678', '+254712345678'],
            'e164' => ['+254712345678', '+254712345678'],
            'spaces' => ['0712 345 678', '+254712345678'],
            'dashes' => ['0712-345-678', '+254712345678'],
            'brackets' => ['(0712) 345678', '+254712345678'],
            'dots' => ['0712.345.678', '+254712345678'],
            'plus with spaces' => ['+254 712 345 678', '+254712345678'],
            'plus with trunk zero' => ['+254 0712 345 678', '+254712345678'],
            'international 00' => ['00254712345678', '+254712345678'],
            'surrounding whitespace' => ["  0712345678\t", '+254712345678'],
            'non-breaking space' => ["0712\u{00A0}345\u{00A0}678", '+254712345678'],
        ];
    }

    #[DataProvider('validNumbers')]
    public function testNormalizesToE164(string $input, string $expected): void
    {
        self::assertSame($expected, Phone::parse($input)->e164());
    }

    /** @return array<string, array{string}> */
    public static function invalidNumbers(): array
    {
        return [
            'empty' => [''],
            'too short' => ['071234567'],
            'too long' => ['07123456789'],
            'nairobi landline' => ['0201234567'],
            'foreign' => ['+447911123456'],
            'foreign premium' => ['+882351234567'],
            'us number' => ['+1 555 123 4567'],
            'letters' => ['0712abc678'],
            'two plus signs' => ['++254712345678'],
            'plus in middle' => ['0712+345678'],
            'sql' => ["0712345678' OR 1=1"],
            'unicode digits' => ['٠٧١٢٣٤٥٦٧٨'],
            'oversized' => [str_repeat('0', 40)],
            'bad prefix 05' => ['0512345678'],
        ];
    }

    #[DataProvider('invalidNumbers')]
    public function testRejects(string $input): void
    {
        $this->expectException(InvalidPhone::class);
        Phone::parse($input);
    }

    public function testTryParseReturnsNullInsteadOfThrowing(): void
    {
        self::assertNull(Phone::tryParse('nope'));
        self::assertNull(Phone::tryParse(null));
        self::assertNull(Phone::tryParse(''));
        self::assertSame('+254712345678', Phone::tryParse('0712345678')?->e164());
    }

    public function testDisplayForms(): void
    {
        $phone = Phone::parse('+254712345678');

        self::assertSame('0712 345 678', $phone->national());
        self::assertSame('+2547*****678', $phone->masked());
        self::assertSame(13, strlen($phone->masked()));
    }

    public function testEquality(): void
    {
        self::assertTrue(Phone::parse('0712 345 678')->equals(Phone::parse('+254712345678')));
        self::assertFalse(Phone::parse('0712345678')->equals(Phone::parse('0712345679')));
    }

    public function testErrorMessageIsSafeToShow(): void
    {
        try {
            Phone::parse('<script>');
            self::fail('Expected InvalidPhone');
        } catch (InvalidPhone $e) {
            self::assertStringNotContainsString('<script>', $e->getMessage());
        }
    }
}
