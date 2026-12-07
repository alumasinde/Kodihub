<?php

declare(strict_types=1);

namespace App\Modules\Seo;

use App\Shared\Support\Geo\BoundingBox;
use App\Shared\Support\Geo\Geo;
use App\Shared\Support\Geo\GeoPoint;
use DateTimeImmutable;

/**
 * A mall, road or campus people search "near" (S3, design §15). "Near" means within
 * radiusM of any of its points; a road is a trail of points along it.
 */
final class Landmark
{
    public const MAX_POINTS = 30;
    public const MIN_RADIUS = 100;
    public const MAX_RADIUS = 5000;
    public const DEFAULT_RADIUS = 1500;

    /** Nairobi + Kiambu with a margin (south, west, north, east): points outside are refused. */
    public const BOUNDS = [-1.45, 36.40, -0.70, 37.35];

    /** @param list<GeoPoint> $points */
    public function __construct(
        public readonly int $id,
        public readonly string $slug,
        public readonly string $name,
        public readonly string $typeCode,
        public readonly string $typeLabel,
        public readonly ?int $areaId,
        public readonly int $radiusM,
        public readonly ?string $intro,
        public readonly ?string $metaDescription,
        public readonly bool $slugLocked,
        public readonly int $liveCount,
        public readonly bool $indexable,
        public readonly ?DateTimeImmutable $indexedSince,
        public readonly ?DateTimeImmutable $zeroSince,
        public readonly ?DateTimeImmutable $publishedAt,
        public readonly int $version,
        public readonly array $points,
    ) {
    }

    public function isPublished(): bool
    {
        return $this->publishedAt !== null;
    }

    public function url(): string
    {
        return '/near/' . $this->slug;
    }

    public function heading(): string
    {
        return 'Houses and shops near ' . $this->name;
    }

    public function introHtml(): string
    {
        return GuideText::toHtml($this->intro);
    }

    /** The points widened by the radius: lets the spatial index cut the scan. */
    public function box(): ?BoundingBox
    {
        if ($this->points === []) {
            return null;
        }
        $boxes = array_map(fn (GeoPoint $p): BoundingBox => BoundingBox::around($p, $this->radiusM), $this->points);

        return new BoundingBox(
            min(array_map(static fn (BoundingBox $b): float => $b->south, $boxes)),
            min(array_map(static fn (BoundingBox $b): float => $b->west, $boxes)),
            max(array_map(static fn (BoundingBox $b): float => $b->north, $boxes)),
            max(array_map(static fn (BoundingBox $b): float => $b->east, $boxes)),
        );
    }

    /** Metres from $p to the nearest point of this landmark. */
    public function distanceTo(GeoPoint $p): float
    {
        $best = INF;
        foreach ($this->points as $point) {
            $best = min($best, Geo::distanceM($point, $p));
        }

        return $best;
    }

    public static function inBounds(GeoPoint $p): bool
    {
        [$south, $west, $north, $east] = self::BOUNDS;

        return $p->lat >= $south && $p->lat <= $north && $p->lng >= $west && $p->lng <= $east;
    }

    /** "450 m" / "1.2 km" for cards. */
    public static function distanceLabel(int $metres): string
    {
        return $metres < 1000 ? (int) (round($metres / 10) * 10) . ' m' : number_format($metres / 1000, 1) . ' km';
    }
}
