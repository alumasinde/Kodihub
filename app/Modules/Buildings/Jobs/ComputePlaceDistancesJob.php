<?php

declare(strict_types=1);

namespace App\Modules\Buildings\Jobs;

use App\Modules\Buildings\BuildingRepository;
use App\Shared\Lookups\LookupService;
use App\Shared\Lookups\LookupTable;
use App\Shared\Queue\Job;
use App\Shared\Queue\JobHandler;

/**
 * Design flow D: when a building is saved, work out the nearest place of each type
 * and store it in building_place_distances, so listing pages can say
 * "40 m to Ruaka stage · 120 m to Naivas" without a live geo query.
 * Re-runnable: stale rows for places that lost their "nearest" status are pruned.
 */
final class ComputePlaceDistancesJob implements JobHandler
{
    public function __construct(
        private readonly BuildingRepository $buildings,
        private readonly LookupService $lookups,
    ) {
    }

    public function handle(Job $job): void
    {
        $buildingId = $job->int('building_id');
        $building = $this->buildings->findById($buildingId);
        if ($building === null) {
            return; // Deleted since queueing: nothing to do.
        }

        $keep = [];
        foreach ($this->lookups->rows(LookupTable::PLACE_TYPES) as $type) {
            $nearest = $this->buildings->nearestPlace($building->location, $type->id);
            if ($nearest !== null) {
                $this->buildings->savePlaceDistance($buildingId, $type->id, $nearest['id'], $nearest['distance_m']);
                $keep[] = $nearest['id'];
            }
        }
        $this->buildings->pruneStalePlaceDistances($buildingId, $keep);
    }
}
