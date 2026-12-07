<?php

declare(strict_types=1);

namespace App\Modules\Seo;

use DateTimeImmutable;

/** A seo_pages row: the index-gate state for one type + area pair (design §15). */
final class SeoPage
{
    /** type_key prefixes: 'c:' for a single category, 'g:' for a whole-kind group. */
    public static function typeKey(SeoType $type): string
    {
        return ($type->isGroup ? 'g:' : 'c:') . $type->code;
    }

    public function __construct(
        public readonly int $id,
        public readonly string $typeKey,
        public readonly int $areaId,
        public readonly int $liveCount,
        public readonly ?int $minRent,
        public readonly ?int $maxRent,
        public readonly bool $indexable,
        public readonly ?DateTimeImmutable $indexedSince,
        public readonly ?DateTimeImmutable $zeroSince,
    ) {
    }
}
