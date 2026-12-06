<?php

declare(strict_types=1);

namespace App\Modules\Seo;

use App\Shared\Support\Geo\Geo;
use App\Shared\Support\Geo\GeoPoint;

/** A county, town or estate (design §15). Buildings sit in towns and estates. */
final class Area
{
    public const SELECTABLE_LEVELS = ['town', 'estate'];

    public function __construct(
        public readonly int $id,
        public readonly ?int $parentId,
        public readonly string $level,
        public readonly string $slug,
        public readonly string $name,
        public readonly ?string $parentName,
        public readonly ?string $parentSlug,
        public readonly ?GeoPoint $centre,
        public readonly ?int $radiusM,
        public readonly ?string $guide,
        public readonly bool $isActive,
    ) {
    }

    public function isSelectable(): bool
    {
        return $this->isActive && in_array($this->level, self::SELECTABLE_LEVELS, true);
    }

    /** "Ruaka, Kiambu": the label people pick from. */
    public function label(): string
    {
        return $this->parentName === null ? $this->name : $this->name . ', ' . $this->parentName;
    }

    /** Whether a pin is inside the area's circle; null when the area has no centre yet. */
    public function contains(GeoPoint $point): ?bool
    {
        if ($this->centre === null || $this->radiusM === null) {
            return null;
        }

        return Geo::distanceM($this->centre, $point) <= $this->radiusM;
    }
}
