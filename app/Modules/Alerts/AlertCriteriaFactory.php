<?php

declare(strict_types=1);

namespace App\Modules\Alerts;

use App\Modules\Listings\ListingFilter;
use App\Modules\Seo\AreaRepository;
use App\Modules\Seo\Landmark;
use App\Modules\Seo\LandmarkRepository;
use App\Shared\Lookups\LookupService;
use App\Shared\Lookups\LookupTable;
use App\Shared\Support\Geo\BoundingBox;
use InvalidArgumentException;

/**
 * Turns the sign-up form into checked criteria (design §16). Where: an area slug (its circle),
 * a landmark slug (its reach) or a map box (capped like /api/listings and inside Nairobi and
 * Kiambu). What: a kind code is required (a category implies its kind). The label is built
 * here from lookup labels and place names only.
 */
final class AlertCriteriaFactory
{
    /** Over KSh 10m move-in is a typo, not a budget. */
    private const MAX_MOVE_IN = 10_000_000;

    public function __construct(
        private readonly LookupService $lookups,
        private readonly AreaRepository $areas,
        private readonly LandmarkRepository $landmarks,
    ) {
    }

    /**
     * @param array<string, mixed> $input
     * @throws InvalidArgumentException with a message fit to show the renter
     */
    public function fromInput(array $input): AlertCriteria
    {
        [$kindId, $categoryId, $what] = $this->what(self::str($input, 'kind'), self::str($input, 'category'));
        $maxMoveIn = null;
        $raw = str_replace([',', ' '], '', self::str($input, 'max_move_in'));
        if ($raw !== '') {
            if (!ctype_digit($raw) || (int) $raw < 1 || (int) $raw > self::MAX_MOVE_IN) {
                throw new InvalidArgumentException('Enter the most you can pay to move in, in shillings, or leave it empty.');
            }
            $maxMoveIn = (int) $raw;
        }

        $areaId = null;
        $landmarkId = null;
        $areaSlug = self::str($input, 'area');
        $landmarkSlug = self::str($input, 'landmark');
        if ($areaSlug !== '') {
            $area = $this->areas->findBySlug($areaSlug);
            if ($area === null || !$area->isActive || $area->centre === null || $area->radiusM === null) {
                throw new InvalidArgumentException('That area is not available for alerts.');
            }
            $box = BoundingBox::around($area->centre, (float) $area->radiusM);
            $areaId = $area->id;
            $where = 'in ' . $area->name;
        } elseif ($landmarkSlug !== '') {
            $landmark = $this->landmarks->findBySlug($landmarkSlug);
            $box = $landmark !== null && $landmark->isPublished() ? $landmark->box() : null;
            if ($landmark === null || $box === null) {
                throw new InvalidArgumentException('That place is not available for alerts.');
            }
            $landmarkId = $landmark->id;
            $where = 'near ' . $landmark->name;
        } else {
            try {
                $box = BoundingBox::fromQuery(self::str($input, 'bbox'));
            } catch (InvalidArgumentException) {
                throw new InvalidArgumentException('Choose an area, or open the map where you want to live.');
            }
            $where = 'in your map area';
        }
        $box = $box->limitedTo(ListingFilter::MAX_BOX_DEGREES);
        if (!Landmark::inBounds($box->center())) {
            throw new InvalidArgumentException('Alerts cover Nairobi and Kiambu only.');
        }

        $path = self::str($input, 'from');
        $path = preg_match('#^/[a-z0-9/_-]{0,199}$#', $path) === 1 ? $path : null;

        return new AlertCriteria($box, $kindId, $categoryId, $maxMoveIn, AlertCriteria::label($what, $where, $maxMoveIn), $areaId, $landmarkId, $path);
    }

    /** @return array{0: int, 1: int|null, 2: string} */
    private function what(string $kindCode, string $categoryCode): array
    {
        if ($categoryCode !== '') {
            $category = $this->lookups->find(LookupTable::PROPERTY_CATEGORIES, $categoryCode);
            $kindId = $category?->extra('kind_id');
            if ($category === null || !$category->isActive || !is_int($kindId)) {
                throw new InvalidArgumentException('Choose a type of place.');
            }

            return [$kindId, $category->id, $category->label];
        }
        $kind = $kindCode === '' ? null : $this->lookups->find(LookupTable::PROPERTY_KINDS, $kindCode);
        if ($kind === null || !$kind->isActive) {
            throw new InvalidArgumentException('Choose a type of place.');
        }

        return [$kind->id, null, $kind->label . 's'];
    }

    /** @param array<string, mixed> $input */
    private static function str(array $input, string $key): string
    {
        $v = $input[$key] ?? '';

        return is_string($v) ? mb_substr(trim($v), 0, 200) : '';
    }
}
