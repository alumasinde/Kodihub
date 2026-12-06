<?php

declare(strict_types=1);

namespace App\Modules\Buildings;

use App\Shared\Support\Geo\GeoPoint;

/**
 * A compound or plaza (design §5): location, water, security, fibre.
 * The caretaker owns it; the field team may also manage it (building.manage).
 */
final class Building
{
    /** @param list<int> $fibreProviderIds */
    public function __construct(
        public readonly int $id,
        public readonly string $publicId,
        public readonly string $name,
        public readonly GeoPoint $location,
        public readonly int $areaId,
        public readonly string $areaName,
        public readonly ?string $street,
        public readonly ?int $caretakerUserId,
        public readonly ?int $waterSourceId,
        public readonly ?int $waterDaysPerWeek,
        public readonly bool $hasGate,
        public readonly bool $hasGuard,
        public readonly bool $hasCctv,
        public readonly bool $hasParking,
        public readonly array $fibreProviderIds,
        public readonly ?string $updatedAt,
    ) {
    }

    /** Column values for the audit diff (no geometry — the job recomputes distances). */
    /** @return array<string, mixed> */
    public function auditState(): array
    {
        return [
            'name' => $this->name,
            'lat' => $this->location->lat,
            'lng' => $this->location->lng,
            'area_id' => $this->areaId,
            'street' => $this->street,
            'caretaker_user_id' => $this->caretakerUserId,
            'water_source_id' => $this->waterSourceId,
            'water_days_per_week' => $this->waterDaysPerWeek,
            'has_gate' => $this->hasGate,
            'has_guard' => $this->hasGuard,
            'has_cctv' => $this->hasCctv,
            'has_parking' => $this->hasParking,
            'fibre_provider_ids' => $this->fibreProviderIds,
        ];
    }
}
