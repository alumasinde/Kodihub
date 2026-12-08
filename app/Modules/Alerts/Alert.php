<?php

declare(strict_types=1);

namespace App\Modules\Alerts;

use App\Shared\Support\Geo\BoundingBox;
use DateTimeImmutable;

/** One "tell me when" alert. Its state comes from the timestamps (no status column). */
final class Alert
{
    public const PENDING = 'pending';
    public const ON = 'on';
    public const PAUSED = 'paused';
    public const ENDED = 'ended';

    public function __construct(
        public readonly int $id,
        public readonly int $subscriberId,
        public readonly BoundingBox $box,
        public readonly int $kindId,
        public readonly ?int $categoryId,
        public readonly ?int $maxMoveIn,
        public readonly string $label,
        public readonly ?int $areaId,
        public readonly ?int $landmarkId,
        public readonly ?string $sourcePath,
        public readonly DateTimeImmutable $createdAt,
        public readonly ?DateTimeImmutable $confirmedAt,
        public readonly ?DateTimeImmutable $expiresAt,
        public readonly ?DateTimeImmutable $pausedAt,
        public readonly ?DateTimeImmutable $endedAt,
    ) {
    }

    public function state(DateTimeImmutable $now): string
    {
        return match (true) {
            $this->endedAt !== null, $this->expiresAt !== null && $this->expiresAt <= $now => self::ENDED,
            $this->confirmedAt === null => self::PENDING,
            $this->pausedAt !== null => self::PAUSED,
            default => self::ON,
        };
    }
}
