<?php

declare(strict_types=1);

namespace App\Modules\Buildings;

use App\Core\Http\HttpException;
use App\Modules\Accounts\User;
use App\Shared\Audit\AuditActor;
use App\Shared\Audit\AuditLogger;
use App\Shared\Queue\Queue;
use App\Shared\Support\Clock;
use App\Shared\Support\PublicId;

/**
 * Building writes live here so every path (caretaker pages, FieldOps) enforces the
 * same rule: a caretaker edits only buildings they own; staff need building.manage
 * (design §8: "Ownership is checked in the service layer").
 */
final class BuildingService
{
    public const DISTANCES_JOB = 'buildings.place_distances';

    public function __construct(
        private readonly BuildingRepository $buildings,
        private readonly Queue $queue,
        private readonly PublicId $publicIds,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {
    }

    /** The caretaker becomes the owner; staff would assign a caretaker instead (FieldOps). */
    public function create(User $actor, BuildingData $data, AuditActor $auditActor): Building
    {
        $now = $this->clock->now();

        return $this->buildings->transaction(function () use ($data, $actor, $now, $auditActor): Building {
            $building = $this->buildings->create($this->publicIds->generate(), $data, $actor->id, $actor->id, $now);
            $this->buildings->setFibreProviders($building->id, $data->fibreProviderIds);
            $building = $this->buildings->findById($building->id);
            assert($building instanceof Building);
            $this->audit->record('building.created', 'building', $building->publicId, $building->auditState(), $auditActor);
            $this->queue->push(self::DISTANCES_JOB, ['building_id' => $building->id]);

            return $building;
        });
    }

    public function update(User $actor, Building $building, BuildingData $data, AuditActor $auditActor): Building
    {
        $this->assertCanManage($actor, $building);
        $now = $this->clock->now();

        return $this->buildings->transaction(function () use ($building, $data, $actor, $now, $auditActor): Building {
            $before = $building->auditState();
            $fresh = $this->buildings->update($building, $data, $actor->id, $now);
            $this->buildings->setFibreProviders($fresh->id, $data->fibreProviderIds);
            $fresh = $this->buildings->findByPublicId($fresh->publicId);
            assert($fresh instanceof Building);

            $diff = AuditLogger::diff($before, $fresh->auditState());
            if ($diff !== []) {
                $this->audit->record('building.updated', 'building', $fresh->publicId, $diff, $auditActor);
            }
            $this->queue->push(self::DISTANCES_JOB, ['building_id' => $fresh->id]);

            return $fresh;
        });
    }

    /** The rule the whole module lives by: own buildings, or staff with building.manage. */
    private function assertCanManage(User $actor, Building $building): void
    {
        if ($building->caretakerUserId === $actor->id || $actor->hasPermission('building.manage')) {
            return;
        }

        throw HttpException::forbidden('This building belongs to another caretaker.');
    }
}
