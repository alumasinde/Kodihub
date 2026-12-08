<?php

declare(strict_types=1);

namespace App\Modules\Listings;

use App\Core\Http\HttpException;
use App\Modules\Moderation\ContentFilter;
use App\Shared\Lookups\LookupService;
use App\Shared\Lookups\LookupTable;
use App\Shared\Support\PublicId;

/** Validated listing form input; the service only sees clean values. */
final class ListingData
{
    /**
     * @param list<string> $photoIds       Upload-session public ids, already uploaded and processed.
     * @param list<int>    $removePhotoIds listing_photos ids to drop (edit form only).
     */
    private function __construct(
        public readonly string $categoryCode,
        public readonly ?string $floor,
        public readonly int $rent,
        public readonly int $depositMonths,
        public readonly int $waterDeposit,
        public readonly int $powerDeposit,
        public readonly int $agentFee,
        public readonly int $viewingFee,
        public readonly ?int $powerTypeId,
        public readonly bool $hasThreePhase,
        public readonly ?float $frontageM,
        public readonly ?string $description,
        public readonly array $photoIds,
        public readonly array $removePhotoIds,
    ) {
    }

    /**
     * @param array<string, mixed> $input Raw POST fields.
     * @throws HttpException badRequest on invalid input.
     */
    public static function fromInput(array $input, LookupService $lookups): self
    {
        $category = trim((string) ($input['category'] ?? ''));
        if ($lookups->find(LookupTable::PROPERTY_CATEGORIES, $category) === null) {
            throw HttpException::badRequest('Pick the property type from the list.');
        }

        $floor = trim((string) ($input['floor'] ?? ''));
        $floor = $floor === '' ? null : mb_substr($floor, 0, 20);

        $rent = self::money($input['rent'] ?? null, 'Monthly rent');
        if ($rent < 1000 || $rent > 5000000) {
            throw HttpException::badRequest('The rent looks wrong (KSh 1,000–5,000,000).');
        }

        $depositMonths = self::whole($input['deposit_months'] ?? null, 'Deposit months', 0, 6) ?? 1;
        $waterDeposit = self::money($input['water_deposit'] ?? null, 'Water deposit', true);
        $powerDeposit = self::money($input['power_deposit'] ?? null, 'Power deposit', true);
        $agentFee = self::money($input['agent_fee'] ?? null, 'Agent fee', true);
        $viewingFee = self::money($input['viewing_fee'] ?? null, 'Viewing fee', true);

        $powerTypeId = null;
        $powerCode = trim((string) ($input['power_type'] ?? ''));
        if ($powerCode !== '') {
            $row = $lookups->find(LookupTable::POWER_TYPES, $powerCode);
            if ($row === null) {
                throw HttpException::badRequest('Unknown power type.');
            }
            $powerTypeId = $row->id;
        }

        $frontage = null;
        $frontageRaw = trim((string) ($input['frontage_m'] ?? ''));
        if ($frontageRaw !== '') {
            if (!is_numeric($frontageRaw) || (float) $frontageRaw <= 0 || (float) $frontageRaw > 200) {
                throw HttpException::badRequest('Frontage must be 1–200 m.');
            }
            $frontage = (float) $frontageRaw;
        }

        $description = trim((string) ($input['description'] ?? ''));
        $description = $description === '' ? null : mb_substr($description, 0, 2000);
        // Anti-fraud #3 (M16): no contact details or scam wording in descriptions.
        if ($description !== null && ($rejection = ContentFilter::check($description)) !== null) {
            throw HttpException::badRequest($rejection);
        }

        $photoIds = [];
        $photos = $input['photos'] ?? [];
        if (is_array($photos)) {
            foreach (array_slice($photos, 0, 12) as $id) {
                $id = PublicId::normalize((string) $id);
                if ($id !== null) {
                    $photoIds[] = $id;
                }
            }
        }

        $removePhotoIds = [];
        $remove = $input['remove_photos'] ?? [];
        if (is_array($remove)) {
            foreach ($remove as $id) {
                if (is_scalar($id) && ctype_digit((string) $id)) {
                    $removePhotoIds[] = (int) $id;
                }
            }
        }

        return new self(
            $category,
            $floor,
            $rent,
            $depositMonths,
            $waterDeposit,
            $powerDeposit,
            $agentFee,
            $viewingFee,
            $powerTypeId,
            ($input['has_three_phase'] ?? '') === '1',
            $frontage,
            $description,
            $photoIds,
            $removePhotoIds,
        );
    }

    private static function money(mixed $value, string $field, bool $optional = false): int
    {
        $v = is_scalar($value) ? trim((string) $value) : '';
        if ($v === '') {
            if ($optional) {
                return 0;
            }
            throw HttpException::badRequest("{$field} is required.");
        }
        if (!ctype_digit($v) || (int) $v < 0 || (int) $v > 10000000) {
            throw HttpException::badRequest("{$field} must be a whole number of shillings.");
        }

        return (int) $v;
    }

    private static function whole(mixed $value, string $field, int $min, int $max): ?int
    {
        $v = is_scalar($value) ? trim((string) $value) : '';
        if ($v === '') {
            return null;
        }
        if (!ctype_digit($v) || (int) $v < $min || (int) $v > $max) {
            throw HttpException::badRequest("{$field} must be {$min}–{$max}.");
        }

        return (int) $v;
    }
}
