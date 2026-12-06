<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Shared\Support\FrozenClock;
use App\Shared\Support\PublicId;
use App\Shared\Support\SystemClock;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

final class PublicIdTest extends TestCase
{
    public function testFormat(): void
    {
        $id = (new PublicId(new SystemClock()))->generate();

        self::assertSame(PublicId::LENGTH, strlen($id));
        self::assertTrue(PublicId::isValid($id));
    }

    public function testUnique(): void
    {
        $ids = new PublicId(new SystemClock());
        $seen = [];
        for ($i = 0; $i < 5000; $i++) {
            $seen[$ids->generate()] = true;
        }

        self::assertCount(5000, $seen);
    }

    public function testTimePartMatchesUlidSpecVector(): void
    {
        // ULID spec: 1469918176385 ms encodes as 01ARYZ6S41.
        $clock = new FrozenClock(new DateTimeImmutable('@1469918176.385'));

        self::assertStringStartsWith('01ARYZ6S41', (new PublicId($clock))->generate());
    }

    public function testSameMillisecondStaysSorted(): void
    {
        $ids = new PublicId(new FrozenClock('2026-12-06 10:00:00.123'));

        $made = [];
        for ($i = 0; $i < 500; $i++) {
            $made[] = $ids->generate();
        }
        $sorted = $made;
        sort($sorted, SORT_STRING);

        self::assertSame($made, $sorted);
        self::assertCount(500, array_unique($made));
    }

    public function testLaterMillisecondSortsAfter(): void
    {
        $clock = new FrozenClock('2026-12-06 10:00:00.000');
        $ids = new PublicId($clock);

        $first = $ids->generate();
        $clock->advance('+1 millisecond');

        self::assertGreaterThan($first, $ids->generate());
    }

    public function testTimestampRoundTrip(): void
    {
        $at = new DateTimeImmutable('2026-12-06 10:15:30.250');
        $id = (new PublicId(new FrozenClock($at)))->generate();

        self::assertSame('2026-12-06 10:15:30.250', PublicId::timestamp($id)->format('Y-m-d H:i:s.v'));
    }

    public function testNormalize(): void
    {
        $id = (new PublicId(new SystemClock()))->generate();

        self::assertSame($id, PublicId::normalize(strtolower($id)));
        self::assertNull(PublicId::normalize(substr($id, 0, 25)));
        self::assertNull(PublicId::normalize($id . 'A'));
        self::assertNull(PublicId::normalize(''));
    }

    public function testRejectsBadCharactersAndOverflowingTime(): void
    {
        $base = '01ARYZ6S41TSV4RRFFQ69G5FAV';
        self::assertTrue(PublicId::isValid($base));

        foreach (['I', 'L', 'O', 'U', '-', ' '] as $bad) {
            self::assertFalse(PublicId::isValid(substr($base, 0, 25) . $bad), "accepted '{$bad}'");
        }
        // A first character above 7 would overflow 48 bits of time.
        self::assertFalse(PublicId::isValid('8' . substr($base, 1)));
        self::assertFalse(PublicId::isValid("01ARYZ6S41TSV4RRFFQ69G5FA'"));
    }

    public function testTimestampRejectsInvalid(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PublicId::timestamp('not-an-id');
    }

    public function testIncrementCarriesAndOverflows(): void
    {
        $increment = new ReflectionMethod(PublicId::class, 'increment');

        self::assertSame("\x00\x00\x00\x00\x00\x00\x00\x00\x01\x00", $increment->invoke(null, "\x00\x00\x00\x00\x00\x00\x00\x00\x00\xFF"));

        $this->expectException(RuntimeException::class);
        $increment->invoke(null, str_repeat("\xFF", 10));
    }
}
