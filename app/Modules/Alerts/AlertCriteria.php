<?php

declare(strict_types=1);

namespace App\Modules\Alerts;

use App\Shared\Support\Geo\BoundingBox;

/**
 * What a renter asked for, already checked: a capped box inside our region, a kind and
 * optional category as lookup ids, an optional move-in ceiling, and a label built from data
 * (lookup labels and area names, never typed text).
 */
final class AlertCriteria
{
    public function __construct(
        public readonly BoundingBox $box,
        public readonly int $kindId,
        public readonly ?int $categoryId,
        public readonly ?int $maxMoveIn,
        public readonly string $label,
        public readonly ?int $areaId,
        public readonly ?int $landmarkId,
        public readonly ?string $sourcePath,
    ) {
    }

    /**
     * "1 Bedroom in Ruaka under KSh 40,000 move-in", "Shops near Two Rivers Mall".
     * Plain ASCII so the SMS stays GSM-7 (one part is 160 characters).
     */
    public static function label(string $what, string $where, ?int $maxMoveIn): string
    {
        $label = $what . ' ' . $where . ($maxMoveIn === null ? '' : ' under KSh ' . number_format($maxMoveIn) . ' move-in');

        return mb_substr(trim((string) preg_replace('/\s+/', ' ', $label)), 0, 120);
    }
}
