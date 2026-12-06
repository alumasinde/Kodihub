<?php

declare(strict_types=1);

namespace App\Shared\Support;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use InvalidArgumentException;

/** A clock that only moves when told to. For tests and for replaying jobs. */
final class FrozenClock implements Clock
{
    private DateTimeImmutable $now;

    public function __construct(DateTimeImmutable|string $at = 'now')
    {
        $this->set($at);
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function set(DateTimeImmutable|string $at): void
    {
        $utc = new DateTimeZone('UTC');
        $this->now = is_string($at) ? new DateTimeImmutable($at, $utc) : $at->setTimezone($utc);
    }

    /** Moves time forward or back, e.g. advance('+7 days'). */
    public function advance(string $modifier): void
    {
        // PHP 8.2 warns and returns false; 8.3+ throws DateMalformedStringException.
        try {
            $moved = @$this->now->modify($modifier);
        } catch (Exception) {
            $moved = false;
        }
        if ($moved === false) {
            throw new InvalidArgumentException("Bad time modifier '{$modifier}'.");
        }
        $this->now = $moved;
    }
}
