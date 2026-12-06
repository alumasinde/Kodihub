<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Shared\Notifications\SmsText;
use PHPUnit\Framework\TestCase;

final class SmsTextTest extends TestCase
{
    public function testGsmLimits(): void
    {
        self::assertSame(1, SmsText::segments(str_repeat('a', 160)));
        self::assertSame(2, SmsText::segments(str_repeat('a', 161)));
        self::assertSame(2, SmsText::segments(str_repeat('a', 306)));
        self::assertSame(3, SmsText::segments(str_repeat('a', 307)));
    }

    public function testExtendedCharactersCountTwice(): void
    {
        self::assertSame(1, SmsText::segments(str_repeat('€', 80)));
        self::assertSame(2, SmsText::segments(str_repeat('€', 81)));
    }

    public function testOneNonGsmCharacterSwitchesToUcs2(): void
    {
        self::assertSame(1, SmsText::segments(str_repeat('a', 69) . '’'));
        self::assertSame(2, SmsText::segments(str_repeat('a', 70) . '’'));
        // An emoji is two UTF-16 units.
        self::assertSame(2, SmsText::segments(str_repeat('a', 69) . '🙂'));
    }

    public function testRealTemplatesFitOnePart(): void
    {
        $messages = require dirname(__DIR__, 2) . '/config/messages.php';
        foreach ($messages as $code => $body) {
            $body = str_replace(['{app.name}', '{code}', '{unit}', '{link}', '{agent}', '{building}'], ['KodiHub', '123456', '1BR, Ruaka', 'https://kodihub.co.ke/r/abcdefghijklmnop', 'Wanjiru Kamau', 'Sample Court'], $body);
            self::assertLessThanOrEqual(2, SmsText::segments($body), "{$code} is too long");
        }
    }
}
