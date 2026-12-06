<?php

declare(strict_types=1);

namespace App\Shared\Support;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

/** Converts between PHP dates, DATETIME columns (UTC) and Nairobi local time. */
final class Time
{
    public const DB_FORMAT = 'Y-m-d H:i:s';
    public const LOCAL_ZONE = 'Africa/Nairobi';

    /** For DATETIME columns: always stored in UTC. */
    public static function toDb(DateTimeInterface $at): string
    {
        return DateTimeImmutable::createFromInterface($at)
            ->setTimezone(new DateTimeZone('UTC'))
            ->format(self::DB_FORMAT);
    }

    /** Reads a DATETIME column value as UTC. */
    public static function fromDb(string $value): DateTimeImmutable
    {
        $at = DateTimeImmutable::createFromFormat('!' . self::DB_FORMAT, $value, new DateTimeZone('UTC'));
        if ($at === false || $at->format(self::DB_FORMAT) !== $value) {
            throw new InvalidArgumentException("Not a DATETIME value: '{$value}'.");
        }

        return $at;
    }

    /** For display and quiet hours (21:00–07:00 Nairobi). */
    public static function local(DateTimeInterface $at): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($at)->setTimezone(new DateTimeZone(self::LOCAL_ZONE));
    }
}
