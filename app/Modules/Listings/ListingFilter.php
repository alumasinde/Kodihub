<?php

declare(strict_types=1);

namespace App\Modules\Listings;

use App\Shared\Support\Geo\BoundingBox;

/**
 * The /api/listings query: viewport plus chips (design §11).
 * Everything optional except the box; unknown codes are dropped, not errors.
 */
final class ListingFilter
{
    /**
     * @param list<int>|null $areaIds Scope to these areas (SEO landing pages include a town's estates).
     */
    public function __construct(
        public readonly ?BoundingBox $box = null,
        public readonly ?string $kind = null,
        public readonly ?string $category = null,
        public readonly ?int $maxMoveIn = null,
        public readonly bool $directOnly = false,
        public readonly bool $freeViewingOnly = false,
        public readonly ?array $areaIds = null,
    ) {
    }

    /** Widest viewport one request may cover (≈ 110 km): Nairobi + Kiambu fit comfortably. */
    public const MAX_BOX_DEGREES = 1.0;

    /**
     * Kind codes plus the URL words people and SEO links use (`/map?kind=houses`,
     * the seo.groups slugs). Anything else is dropped rather than matching nothing.
     */
    private const KIND_ALIASES = [
        'house' => 'house', 'houses' => 'house', 'homes' => 'house',
        'shop' => 'shop', 'shops' => 'shop', 'business' => 'shop', 'business_premises' => 'shop',
    ];

    /** @param array<string, mixed> $query */
    public static function fromQuery(array $query): self
    {
        $box = null;
        $bbox = isset($query['bbox']) && is_string($query['bbox']) ? $query['bbox'] : '';
        if ($bbox !== '') {
            try {
                // A zoomed-out world view would scan every listing; keep one request to a region.
                $box = BoundingBox::fromQuery($bbox)->limitedTo(self::MAX_BOX_DEGREES);
            } catch (\InvalidArgumentException) {
                $box = null;
            }
        }

        $kind = self::code(is_string($query['kind'] ?? null) ? str_replace('-', '_', $query['kind']) : null);

        return new self(
            $box,
            $kind === null ? null : (self::KIND_ALIASES[$kind] ?? null),
            self::code($query['category'] ?? null),
            self::positiveInt($query['max_move_in'] ?? null),
            ($query['direct'] ?? '') === '1',
            ($query['free_viewing'] ?? '') === '1',
        );
    }

    /** Query-string form the map puts back on the URL. */
    /** @return array<string, string> */
    public function toQuery(): array
    {
        $out = [];
        if ($this->kind !== null) {
            $out['kind'] = $this->kind;
        }
        if ($this->category !== null) {
            $out['category'] = $this->category;
        }
        if ($this->maxMoveIn !== null) {
            $out['max_move_in'] = (string) $this->maxMoveIn;
        }
        if ($this->directOnly) {
            $out['direct'] = '1';
        }
        if ($this->freeViewingOnly) {
            $out['free_viewing'] = '1';
        }

        return $out;
    }

    private static function code(mixed $value): ?string
    {
        $v = is_string($value) ? trim($value) : '';

        return $v !== '' && preg_match('/^[a-z0-9_]{1,40}$/', $v) === 1 ? $v : null;
    }

    private static function positiveInt(mixed $value): ?int
    {
        $v = is_scalar($value) ? trim((string) $value) : '';
        if ($v === '' || !ctype_digit($v)) {
            return null;
        }
        $n = (int) $v;

        return $n > 0 ? $n : null;
    }
}
