<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Shared\Support\FrozenClock;
use App\Shared\Support\SystemClock;
use App\Shared\Support\Time;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ClockTest extends TestCase
{
    public function testSystemClockIsUtc(): void
    {
        $now = (new SystemClock())->now();

        self::assertSame('UTC', $now->getTimezone()->getName());
        self::assertEqualsWithDelta(time(), $now->getTimestamp(), 2);
    }

    public function testFrozenClockStaysPutUntilAdvanced(): void
    {
        $clock = new FrozenClock('2026-12-06 09:00:00');

        self::assertSame('2026-12-06 09:00:00', Time::toDb($clock->now()));
        self::assertSame($clock->now(), $clock->now());

        $clock->advance('+7 days');
        self::assertSame('2026-12-13 09:00:00', Time::toDb($clock->now()));
    }

    public function testFrozenClockConvertsToUtc(): void
    {
        $clock = new FrozenClock(new DateTimeImmutable('2026-12-06 10:00:00', new DateTimeZone('Africa/Nairobi')));

        self::assertSame('UTC', $clock->now()->getTimezone()->getName());
        self::assertSame('2026-12-06 07:00:00', Time::toDb($clock->now()));
    }

    public function testBadModifierThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new FrozenClock())->advance('not a modifier');
    }

    public function testDbRoundTripIsUtc(): void
    {
        $at = Time::fromDb('2026-12-06 07:00:00');

        self::assertSame('UTC', $at->getTimezone()->getName());
        self::assertSame('2026-12-06 07:00:00', Time::toDb($at));
    }

    public function testFromDbIsStrict(): void
    {
        foreach (['2026-13-01 00:00:00', '2026-02-30 00:00:00', 'yesterday', '2026-12-06', ''] as $bad) {
            try {
                Time::fromDb($bad);
                self::fail("Accepted '{$bad}'");
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testLocalIsNairobi(): void
    {
        $local = Time::local(Time::fromDb('2026-12-06 18:30:00'));

        self::assertSame('21:30', $local->format('H:i'));
        self::assertSame('+03:00', $local->format('P'));
    }
}
