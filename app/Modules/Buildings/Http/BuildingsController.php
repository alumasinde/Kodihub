<?php

declare(strict_types=1);

namespace App\Modules\Buildings\Http;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Security\Hasher;
use App\Modules\Accounts\User;
use App\Modules\Buildings\Building;
use App\Modules\Buildings\BuildingData;
use App\Modules\Buildings\BuildingRepository;
use App\Modules\Buildings\BuildingService;
use App\Modules\Seo\AreaRepository;
use App\Shared\Audit\AuditActor;
use App\Shared\Lookups\LookupService;
use App\Shared\Support\PublicId;
use Twig\Environment;

/**
 * Caretaker building pages (design §11: GET /my/buildings).
 *   GET  /my/buildings                own buildings
 *   GET  /my/buildings/new            create form (map pin picker)
 *   POST /my/buildings                save it
 *   GET  /my/buildings/{id}/edit      edit form
 *   POST /my/buildings/{id}           update it — 403 when it isn't yours
 */
final class BuildingsController
{
    public function __construct(
        private readonly Environment $view,
        private readonly BuildingService $service,
        private readonly BuildingRepository $buildings,
        private readonly LookupService $lookups,
        private readonly AreaRepository $areas,
        private readonly Hasher $hasher,
        private readonly string $mapCenter,
        private readonly string $mapTileUrl,
    ) {
    }

    /** @param array<string, string> $vars */
    public function index(Request $request, array $vars): Response
    {
        $user = $this->user($request);
        $units = $this->buildings->unitCounts($user->id);
        $rows = array_map(
            fn (Building $b): array => [
                'building' => $b,
                'distances' => $this->buildings->placeDistances($b->id),
                'units' => $units[$b->id] ?? ['open' => 0, 'closed' => 0],
            ],
            $this->buildings->forCaretaker($user->id),
        );

        return $this->page('pages/my/buildings.twig', ['buildings' => $rows]);
    }

    /** @param array<string, string> $vars */
    public function createForm(Request $request, array $vars): Response
    {
        return $this->page('pages/my/building-form.twig', [
            'building' => null,
            'fibre_selected' => [],
            'area_groups' => $this->areas->pickerGroups(),
            'map_center' => $this->mapCenter,
            'tile_url' => $this->mapTileUrl,
        ]);
    }

    /** @param array<string, string> $vars */
    public function create(Request $request, array $vars): Response
    {
        $user = $this->user($request);
        $data = BuildingData::fromInput($request->body, $this->lookups, $this->areas);
        $building = $this->service->create($user, $data, AuditActor::fromRequest($request, $this->hasher, $user->id));

        return Response::redirect($this->savedUrl($building, $data));
    }

    /** @param array<string, string> $vars */
    public function editForm(Request $request, array $vars): Response
    {
        $building = $this->ownedBuilding($request, $vars);

        return $this->page('pages/my/building-form.twig', [
            'building' => $building,
            'fibre_selected' => $building->fibreProviderIds,
            'saved' => $request->input('saved') === '1',
            'pin_outside' => $request->input('pin') === 'outside',
            'area_groups' => $this->areas->pickerGroups(),
            'map_center' => $this->mapCenter,
            'tile_url' => $this->mapTileUrl,
        ]);
    }

    /** @param array<string, string> $vars */
    public function update(Request $request, array $vars): Response
    {
        $user = $this->user($request);
        $building = $this->ownedBuilding($request, $vars);
        $data = BuildingData::fromInput($request->body, $this->lookups, $this->areas);
        $this->service->update($user, $building, $data, AuditActor::fromRequest($request, $this->hasher, $user->id));

        return Response::redirect($this->savedUrl($building, $data));
    }

    private function savedUrl(Building $building, BuildingData $data): string
    {
        return '/my/buildings/' . $building->publicId . '/edit?saved=1' . ($data->pinOutsideArea ? '&pin=outside' : '');
    }

    /** Loads the building and enforces visibility: non-owners get 403, not 404. */
    /** @param array<string, string> $vars */
    private function ownedBuilding(Request $request, array $vars): Building
    {
        $publicId = PublicId::normalize($vars['id'] ?? '');
        if ($publicId === null) {
            throw HttpException::notFound();
        }
        $building = $this->buildings->findByPublicId($publicId);
        if ($building === null) {
            throw HttpException::notFound();
        }

        $user = $this->user($request);
        if ($building->caretakerUserId !== $user->id && !$user->hasPermission('building.manage')) {
            throw HttpException::forbidden('This building belongs to another caretaker.');
        }

        return $building;
    }

    /** @param array<string, mixed> $params */
    private function page(string $template, array $params = []): Response
    {
        return Response::html($this->view->render($template, $params + ['nav_active' => 'properties']));
    }

    private function user(Request $request): User
    {
        $user = $request->attribute('user');
        assert($user instanceof User);

        return $user;
    }
}
