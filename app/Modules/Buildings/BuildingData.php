<?php

declare(strict_types=1);

namespace App\Modules\Buildings;

use App\Core\Http\HttpException;
use App\Modules\Seo\AreaRepository;
use App\Shared\Lookups\LookupService;
use App\Shared\Lookups\LookupTable;
use App\Shared\Support\Geo\GeoPoint;

/**
 * Validated building form input. fromInput() refuses bad data with 422-style errors
 * before a query runs; the service only sees clean values.
 */
final class BuildingData
{
    /** @param list<int> $fibreProviderIds */
    private function __construct(
        public readonly string $name,
        public readonly GeoPoint $location,
        public readonly int $areaId,
        public readonly ?string $street,
        public readonly ?int $waterSourceId,
        public readonly ?int $waterDaysPerWeek,
        public readonly bool $hasGate,
        public readonly bool $hasGuard,
        public readonly bool $hasCctv,
        public readonly bool $hasParking,
        public readonly array $fibreProviderIds,
        /** The pin is outside the chosen area's circle: saved, but the caretaker is asked to check. */
        public readonly bool $pinOutsideArea,
    ) {
    }

    /**
     * @param array<string, mixed> $input Raw POST fields.
     * @throws HttpException badRequest on invalid input.
     */
    public static function fromInput(array $input, LookupService $lookups, AreaRepository $areas): self
    {
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120) {
            throw HttpException::badRequest('The building name is required (max 120 characters).');
        }

        $lat = self::number($input['lat'] ?? null);
        $lng = self::number($input['lng'] ?? null);
        if ($lat === null || $lng === null) {
            throw HttpException::badRequest('Pin the building on the map.');
        }
        try {
            $location = new GeoPoint($lat, $lng);
        } catch (\InvalidArgumentException) {
            throw HttpException::badRequest('The pinned location is out of range.');
        }

        // The form posts an area slug from the picker; free text is no longer accepted (design §15).
        $area = $areas->findBySlug(trim((string) ($input['area'] ?? '')));
        if ($area === null || !$area->isSelectable()) {
            throw HttpException::badRequest('Pick the area from the list.');
        }

        $street = trim((string) ($input['street'] ?? ''));
        $street = $street === '' ? null : mb_substr($street, 0, 120);

        $waterSourceId = null;
        $waterCode = trim((string) ($input['water_source'] ?? ''));
        if ($waterCode !== '') {
            $row = $lookups->find(LookupTable::WATER_SOURCES, $waterCode);
            if ($row === null) {
                throw HttpException::badRequest('Unknown water source.');
            }
            $waterSourceId = $row->id;
        }

        $waterDays = null;
        $daysRaw = trim((string) ($input['water_days_per_week'] ?? ''));
        if ($daysRaw !== '') {
            if (!ctype_digit($daysRaw) || (int) $daysRaw < 1 || (int) $daysRaw > 7) {
                throw HttpException::badRequest('Water days per week must be 1–7.');
            }
            $waterDays = (int) $daysRaw;
        }

        $fibreIds = [];
        $fibre = $input['fibre'] ?? [];
        if (is_array($fibre)) {
            foreach ($fibre as $code) {
                $row = $lookups->find(LookupTable::FIBRE_PROVIDERS, (string) $code);
                if ($row !== null) {
                    $fibreIds[] = $row->id;
                }
            }
            $fibreIds = array_values(array_unique($fibreIds));
        }

        return new self(
            $name,
            $location,
            $area->id,
            $street,
            $waterSourceId,
            $waterDays,
            self::flag($input, 'has_gate'),
            self::flag($input, 'has_guard'),
            self::flag($input, 'has_cctv'),
            self::flag($input, 'has_parking'),
            $fibreIds,
            $area->contains($location) === false,
        );
    }

    private static function number(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (is_string($value) && is_numeric(trim($value))) {
            return (float) trim($value);
        }

        return null;
    }

    /** @param array<string, mixed> $input */
    private static function flag(array $input, string $key): bool
    {
        return ($input[$key] ?? '') === '1';
    }
}
