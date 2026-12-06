<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Shared\Notifications\QuietHours;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QuietHoursTest extends TestCase
{
    /** @return iterable<string, array{string, int}> Nairobi local time => seconds to wait */
    public static function times(): iterable
    {
        yield 'midday' => ['2026-12-06 12:00:00', 0];
        yield 'just before start' => ['2026-12-06 20:59:59', 0];
        yield 'start' => ['2026-12-06 21:00:00', 10 * 3600];
        yield 'late evening' => ['2026-12-06 23:30:00', 7 * 3600 + 1800];
        yield 'after midnight' => ['2026-12-07 03:00:00', 4 * 3600];
        yield 'one second before end' => ['2026-12-07 06:59:59', 1];
        yield 'end' => ['2026-12-07 07:00:00', 0];
    }

    #[DataProvider('times')]
    public function testDelay(string $nairobi, int $expected): void
    {
        $utc = (new DateTimeImmutable($nairobi, new DateTimeZone('Africa/Nairobi')))->setTimezone(new DateTimeZone('UTC'));

        self::assertSame($expected, (new QuietHours(21, 7))->delaySeconds($utc));
    }

    public function testDisabledWhenStartEqualsEnd(): void
    {
        self::assertSame(0, (new QuietHours(0, 0))->delaySeconds(new DateTimeImmutable('2026-12-06 22:00:00')));
    }
}
