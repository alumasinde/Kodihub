<?php

declare(strict_types=1);

namespace App\Shared\Notifications;

use App\Shared\Support\Time;
use DateTimeImmutable;

/** No non-critical messages between $start:00 and $end:00 Nairobi time. */
final class QuietHours
{
    public function __construct(
        private readonly int $start = 21,
        private readonly int $end = 7,
    ) {
    }

    /** Seconds to wait before sending; 0 outside quiet hours. */
    public function delaySeconds(DateTimeImmutable $now): int
    {
        if ($this->start === $this->end) {
            return 0;
        }

        $local = Time::local($now);
        $hour = (int) $local->format('G');
        $quiet = $this->start > $this->end
            ? ($hour >= $this->start || $hour < $this->end)
            : ($hour >= $this->start && $hour < $this->end);

        if (!$quiet) {
            return 0;
        }

        $resume = $local->setTime($this->end, 0);
        if ($resume <= $local) {
            $resume = $resume->modify('+1 day');
        }

        return $resume->getTimestamp() - $now->getTimestamp();
    }
}
