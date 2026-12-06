<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Shared\Notifications\SmsKeywords;
use PHPUnit\Framework\TestCase;

final class SmsKeywordsTest extends TestCase
{
    public function testKeywordIsStripped(): void
    {
        $k = new SmsKeywords('KODI');

        self::assertSame('1', $k->normalise('kodi  1 '));
        self::assertSame('2', $k->normalise('2'));
        self::assertSame('KODIAK 1', $k->normalise('Kodiak 1'), 'only the whole keyword is removed');
    }

    public function testCommands(): void
    {
        $k = new SmsKeywords('KODI');

        self::assertSame(SmsKeywords::STOP, $k->command('STOP'));
        self::assertSame(SmsKeywords::STOP, $k->command('kodi stop please'));
        self::assertSame(SmsKeywords::STOP, $k->command('Acha'));
        self::assertSame(SmsKeywords::START, $k->command('KODI START'));
        self::assertNull($k->command('1'));
        self::assertNull($k->command('stopping by later'));
    }
}
