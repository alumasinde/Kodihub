<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Core\Http\HttpException;
use App\Modules\Accounts\User;
use App\Modules\Accounts\UserRepository;
use App\Modules\Buildings\Building;
use App\Modules\Buildings\BuildingData;
use App\Modules\Buildings\BuildingRepository;
use App\Modules\Buildings\BuildingService;
use App\Modules\Buildings\Jobs\ComputePlaceDistancesJob;
use App\Modules\Seo\AreaRepository;
use App\Shared\Audit\AuditActor;
use App\Shared\Lookups\LookupTable;
use App\Shared\Support\FrozenClock;
use App\Shared\Support\Geo\SpatialSql;
use App\Shared\Support\Phone;
use App\Shared\Support\PublicId;
use App\Shared\Support\Time;
use PDO;

/** Buildings: POINT round-trip, ownership 403, place-distance job — against the real schema. */
final class BuildingsDatabaseTest extends DatabaseTestCase
{
    use SharedServices;

    private FrozenClock $clock;
    private UserRepository $users;
    private BuildingRepository $buildings;
    private SpatialSql $spatial;

    /** @var list<string> Phones this run created — only these users get cleaned up. */
    private array $usedPhones = [];
    /** @var list<int> Building ids this run created. */
    private array $buildingIds = [];
    /** @var list<int> Place ids this run created. */
    private array $placeIds = [];

    protected function setUp(): void
    {
        $this->clock = new FrozenClock('2026-12-07 09:00:00');
        $db = $this->db();
        $this->spatial = SpatialSql::detect($db);
        $this->users = new UserRepository($db, $this->lookups($db));
        $this->buildings = new BuildingRepository($db, $this->spatial);
    }

    protected function tearDown(): void
    {
        if ($this->buildingIds !== []) {
            $ids = implode(',', $this->buildingIds);
            $this->db()->exec("DELETE FROM building_place_distances WHERE building_id IN ({$ids})");
            $this->db()->exec("DELETE FROM building_fibre_providers WHERE building_id IN ({$ids})");
            $this->db()->exec("DELETE FROM buildings WHERE id IN ({$ids})");
        }
        if ($this->placeIds !== []) {
            $this->db()->exec('DELETE FROM places WHERE id IN (' . implode(',', $this->placeIds) . ')');
        }
        foreach ($this->usedPhones as $phone) {
            $this->db()->prepare(
                'DELETE ur FROM user_roles ur JOIN users u ON u.id = ur.user_id WHERE u.phone_e164 = :p'
            )->execute(['p' => $phone]);
            $this->db()->prepare('DELETE FROM users WHERE phone_e164 = :p')->execute(['p' => $phone]);
        }
    }

    private function caretaker(): User
    {
        $phone = self::freshPhone();
        $this->usedPhones[] = $phone;
        $user = $this->users->create(
            (new PublicId($this->clock))->generate(),
            'Test',
            'Caretaker',
            Phone::parse($phone),
            null,
            $this->clock->now(),
        );
        $this->users->addRole($user->id, 'caretaker');

        return $this->users->findByPhone(Phone::parse($phone)) ?? $user;
    }

    /** @param array<string, mixed> $over */
    private function input(array $over = []): BuildingData
    {
        return BuildingData::fromInput($over + [
            'name' => 'Ruaka Heights',
            'lat' => '-1.2009',
            'lng' => '36.7820',
            'area' => 'ruaka',
            'street' => 'Limuru Rd',
            'water_source' => 'county',
            'water_days_per_week' => '3',
            'has_gate' => '1',
            'has_guard' => '1',
            'fibre' => ['safaricom', 'zuku'],
        ], $this->lookups($this->db()), new AreaRepository($this->db()));
    }

    private function service(): BuildingService
    {
        return new BuildingService(
            $this->buildings,
            $this->queue($this->db(), $this->clock),
            new PublicId($this->clock),
            $this->audit($this->db(), $this->clock),
            $this->clock,
        );
    }

    private function track(Building $b): Building
    {
        $this->buildingIds[] = $b->id;

        return $b;
    }

    public function testCaretakerSavesBuildingWithPointLocation(): void
    {
        $owner = $this->caretaker();
        $building = $this->track($this->service()->create($owner, $this->input(), new AuditActor($owner->id, null, 'test')));

        // POINT round-trips through the spatial column (both engines).
        $this->assertEqualsWithDelta(-1.2009, $building->location->lat, 0.00001);
        $this->assertEqualsWithDelta(36.7820, $building->location->lng, 0.00001);
        $this->assertSame($owner->id, $building->caretakerUserId);
        $this->assertTrue($building->hasGate);
        $this->assertTrue($building->hasGuard);
        $this->assertFalse($building->hasCctv);
        $this->assertCount(2, $building->fibreProviderIds);
        $this->assertSame('Ruaka', $building->areaName);

        // The distance job was queued for this building (design flow D).
        $job = $this->lastJob($this->db());
        $this->assertSame(BuildingService::DISTANCES_JOB, $job->name);
        $this->assertSame($building->id, $job->int('building_id'));

        // Audited.
        $count = $this->db()->prepare(
            "SELECT COUNT(*) FROM audit_logs WHERE action = 'building.created' AND entity_id = :id"
        );
        $count->execute(['id' => $building->publicId]);
        $this->assertSame(1, (int) $count->fetchColumn());
    }

    public function testAreaMustComeFromThePicker(): void
    {
        foreach (['Ruaka', 'kiambu', 'nowhere', "ruaka' OR 1=1 -- ", ''] as $bad) {
            try {
                $this->input(['area' => $bad]);
                $this->fail("Accepted area '{$bad}'");
            } catch (HttpException $e) {
                $this->assertSame(400, $e->status(), $bad);
                $this->assertStringContainsString('Pick the area', $e->getMessage());
            }
        }
    }

    public function testPinOutsideTheAreaIsSavedButFlagged(): void
    {
        $this->assertFalse($this->input()->pinOutsideArea);

        // A Ruaka pin filed under Rosslyn: allowed (centres are approximate), but flagged.
        $data = $this->input(['area' => 'rosslyn']);
        $this->assertTrue($data->pinOutsideArea);

        $owner = $this->caretaker();
        $building = $this->track($this->service()->create($owner, $data, new AuditActor($owner->id, null, 'test')));
        $this->assertSame('Rosslyn', $building->areaName);
    }

    public function testAnotherCaretakerCannotEdit(): void
    {
        $owner = $this->caretaker();
        $other = $this->caretaker();
        $building = $this->track($this->service()->create($owner, $this->input(), new AuditActor($owner->id, null, 'test')));

        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('another caretaker');
        try {
            $this->service()->update($other, $building, $this->input(['name' => 'Stolen']), new AuditActor($other->id, null, 'test'));
        } catch (HttpException $e) {
            $this->assertSame(403, $e->status());
            throw $e;
        }
    }

    public function testStaffWithBuildingManageCanEdit(): void
    {
        $owner = $this->caretaker();
        $agent = $this->caretaker();
        $this->users->addRole($agent->id, 'field_agent');
        $agent = $this->users->findByPhone($agent->phone) ?? $agent;

        $building = $this->track($this->service()->create($owner, $this->input(), new AuditActor($owner->id, null, 'test')));
        $fresh = $this->service()->update($agent, $building, $this->input(['name' => 'Field Edit']), new AuditActor($agent->id, null, 'test'));

        $this->assertSame('Field Edit', $fresh->name);
        $this->assertSame($owner->id, $fresh->caretakerUserId); // ownership unchanged
    }

    public function testUpdateChangesFieldsAndAuditsDiff(): void
    {
        $owner = $this->caretaker();
        $building = $this->track($this->service()->create($owner, $this->input(), new AuditActor($owner->id, null, 'test')));

        $fresh = $this->service()->update(
            $owner,
            $building,
            $this->input(['water_days_per_week' => '5', 'has_cctv' => '1', 'fibre' => ['faiba']]),
            new AuditActor($owner->id, null, 'test'),
        );

        $this->assertSame(5, $fresh->waterDaysPerWeek);
        $this->assertTrue($fresh->hasCctv);
        $this->assertCount(1, $fresh->fibreProviderIds);
        $this->assertNotNull($fresh->updatedAt);

        $stmt = $this->db()->prepare(
            "SELECT changes FROM audit_logs WHERE action = 'building.updated' AND entity_id = :id"
        );
        $stmt->execute(['id' => $building->publicId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $diff = json_decode((string) $row['changes'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('water_days_per_week', $diff);
        $this->assertArrayHasKey('has_cctv', $diff);
    }

    public function testPlaceDistancesJobFindsNearestOfEachType(): void
    {
        $owner = $this->caretaker();
        $building = $this->track($this->service()->create(
            $owner,
            $this->input(['lat' => '-1.2009', 'lng' => '36.7820']),
            new AuditActor($owner->id, null, 'test'),
        ));

        // Two stages: near one should win; one supermarket.
        $this->placeIds[] = $this->place('stage', 'Far Stage', -1.35, 36.75);
        $nearStage = $this->placeIds[] = $this->place('stage', 'Ruaka Stage', -1.2012, 36.7823);
        $market = $this->placeIds[] = $this->place('supermarket', 'Naivas Ruaka', -1.2025, 36.7830);

        (new ComputePlaceDistancesJob($this->buildings, $this->lookups($this->db())))
            ->handle($this->lastJob($this->db()));

        $distances = $this->buildings->placeDistances($building->id);
        $this->assertCount(2, $distances);
        $byType = array_column($distances, 'place', 'place_type');
        $this->assertSame('Ruaka Stage', $byType['Stage']);
        $this->assertSame('Naivas Ruaka', $byType['Supermarket']);
        // ~34m and ~204m — sanity band, not an exact figure.
        $this->assertLessThan(400, $distances[0]['distance_m']);
    }

    private function place(string $typeCode, string $name, float $lat, float $lng): int
    {
        $typeId = $this->lookups($this->db())->id(LookupTable::PLACE_TYPES, $typeCode);
        $this->db()->prepare(
            'INSERT INTO places (place_type_id, name, location, created_at)
             VALUES (:t, :n, ' . $this->spatial->geometryFromText(':p') . ', :now)'
        )->execute([
            't' => $typeId,
            'n' => $name,
            'p' => sprintf('POINT(%.7F %.7F)', $lng, $lat),
            'now' => Time::toDb($this->clock->now()),
        ]);

        return (int) $this->db()->lastInsertId();
    }
}
