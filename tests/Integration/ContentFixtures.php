<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Core\Http\FileSessionStore;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Http\Session;
use App\Core\Kernel;
use App\Modules\Accounts\AuthSessionRepository;
use App\Modules\Accounts\User;
use App\Modules\Seo\Area;
use App\Modules\Seo\AreaRepository;
use App\Shared\Lookups\LookupTable;
use App\Shared\Support\Geo\GeoPoint;
use App\Shared\Support\Geo\SpatialSql;
use App\Shared\Support\Time;

/**
 * S3 fixtures: a throwaway town (so dev guides on real areas are never touched),
 * signed-in staff browsers, and cleanup of guides and landmarks. Needs
 * ListingFixtures + SharedServices.
 */
trait ContentFixtures
{
    private ?Area $fxArea = null;
    /** @var list<int> */
    private array $fxLandmarkIds = [];
    /** @var list<string> */
    private array $fxSessions = [];
    private ?FileSessionStore $fxSessionStore = null;

    /** A town under Kiambu centred on the fixture buildings (-1.2009, 36.7820). */
    private function testArea(): Area
    {
        if ($this->fxArea !== null) {
            return $this->fxArea;
        }
        $db = $this->db();
        $slug = 'zz-s3-' . bin2hex(random_bytes(4));
        $db->prepare(
            "INSERT INTO areas (parent_id, area_level_id, slug, name, centre_lat, centre_lng, radius_m, created_at)
             VALUES ((SELECT x.id FROM areas x WHERE x.slug = 'kiambu'), :level, :slug, :name, -1.2009000, 36.7820000, 2000, :now)"
        )->execute([
            'level' => $this->lookups($db)->id(LookupTable::AREA_LEVELS, 'town'),
            'slug' => $slug,
            'name' => 'Zed ' . strtoupper(substr($slug, -4)),
            'now' => Time::toDb($this->clock->now()),
        ]);
        $area = (new AreaRepository($db))->findBySlug($slug);
        self::assertNotNull($area);

        return $this->fxArea = $area;
    }

    /** Move a fixture caretaker's building into the test area (and optionally elsewhere on the map). */
    private function moveBuilding(User $caretaker, ?GeoPoint $to = null): void
    {
        $buildingId = $this->fxBuildingByOwner[$caretaker->id] ?? null;
        self::assertNotNull($buildingId, 'caretaker has no fixture building yet');
        $db = $this->db();
        $db->prepare('UPDATE buildings SET area_id = ? WHERE id = ?')->execute([$this->testArea()->id, $buildingId]);
        if ($to !== null) {
            $spatial = SpatialSql::detect($db);
            $db->prepare('UPDATE buildings SET location = ' . $spatial->geometryFromText(':wkt') . ' WHERE id = :id')
                ->execute(['wkt' => $spatial->pointWkt($to), 'id' => $buildingId]);
        }
    }

    private function staff(string $role): User
    {
        $user = $this->caretaker();
        $this->users->setRoles($user->id, $role);
        $this->users->markPhoneVerified($user->id, $this->clock->now());
        $found = $this->users->find($user->id);
        self::assertNotNull($found);

        return $found;
    }

    /**
     * A signed-in browser: GET returns the response; POST pulls the CSRF token
     * from the last page it loaded unless the body carries its own _token.
     *
     * @return array{get: \Closure(string, array<string, string>=): Response, post: \Closure(string, array<string, string>): Response}
     */
    private function browserAs(?User $user): array
    {
        $kernel = new Kernel(dirname(__DIR__, 2));
        $kernel->boot();
        $cookies = [];
        if ($user !== null) {
            $store = $this->fxSessionStore ??= new FileSessionStore(dirname(__DIR__, 2) . '/var/sessions');
            $session = new Session($store, $store->newId(), [], 604800, false);
            $session->set('user_id', $user->id);
            $session->save();
            (new AuthSessionRepository($this->db()))->create(
                $session->id(), $user->id, 'test-ip', $kernel->container()->get('hasher')->keyed('ua|'), $this->clock->now()->modify('+7 days'), $this->clock->now(),
            );
            $this->fxSessions[] = $session->id();
            $cookies['KH_SID'] = $session->id();
        }
        $server = ['REMOTE_ADDR' => '10.77.' . random_int(0, 255) . '.' . random_int(1, 254)];
        $token = '';

        $get = static function (string $path, array $query = []) use ($kernel, &$cookies, $server, &$token): Response {
            $response = $kernel->handle(new Request('GET', $path, $query, [], [], $cookies, $server));
            if (preg_match('/name="_token" value="([^"]+)"/', $response->body(), $m) === 1) {
                $token = $m[1];
            }

            return $response;
        };
        $post = static function (string $path, array $body) use ($kernel, &$cookies, $server, &$token): Response {
            return $kernel->handle(new Request('POST', $path, [], $body + ['_token' => $token], ['HX-Request' => 'true'], $cookies, $server));
        };

        return ['get' => $get, 'post' => $post];
    }

    private function cleanContent(): void
    {
        $db = $this->db();
        foreach ($this->fxSessions as $id) {
            $db->prepare('DELETE FROM sessions WHERE id = ?')->execute([$id]);
            $this->fxSessionStore?->delete($id);
        }
        if ($this->fxLandmarkIds !== []) {
            $db->exec('DELETE FROM landmarks WHERE id IN (' . implode(',', array_map('intval', $this->fxLandmarkIds)) . ')');
        }
        if ($this->fxArea !== null) {
            $id = $this->fxArea->id;
            $db->prepare('UPDATE landmarks SET area_id = NULL WHERE area_id = ?')->execute([$id]);
            $db->prepare('DELETE FROM area_guides WHERE area_id = ?')->execute([$id]);
            $db->prepare('DELETE FROM area_guide_revisions WHERE area_id = ?')->execute([$id]);
        }
        $this->cleanFixtures();
        if ($this->fxArea !== null) {
            $db->prepare('DELETE FROM seo_pages WHERE area_id = ?')->execute([$this->fxArea->id]);
            $db->prepare('DELETE FROM areas WHERE id = ?')->execute([$this->fxArea->id]);
        }
    }
}
