<?php

declare(strict_types=1);

namespace App\Modules\Listings\Http;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Security\Hasher;
use App\Modules\Accounts\User;
use App\Modules\Buildings\BuildingRepository;
use App\Modules\Leads\LeadRepository;
use App\Modules\Listings\ListingData;
use App\Modules\Listings\ListingRepository;
use App\Modules\Listings\ListingService;
use App\Shared\Audit\AuditActor;
use App\Shared\Lookups\LookupService;
use App\Shared\Lookups\LookupTable;
use App\Shared\Support\Clock;
use App\Shared\Support\PublicId;
use Twig\Environment;

/**
 * Caretaker side (design §11):
 *   GET  /my/listings       their units across their buildings
 *   GET  /my/listings/new   the post-a-vacancy form
 *   POST /my/listings       create; goes active (field-verified actor) or pending_review
 */
final class MyListingsController
{
    public function __construct(
        private readonly Environment $view,
        private readonly ListingRepository $listings,
        private readonly BuildingRepository $buildings,
        private readonly ListingService $service,
        private readonly LookupService $lookups,
        private readonly Hasher $hasher,
        private readonly Clock $clock,
        private readonly LeadRepository $leads,
    ) {
    }

    /** @param array<string, string> $vars */
    public function index(Request $request, array $vars): Response
    {
        $user = $this->user($request);
        $listings = $this->listings->forCaretaker($user->id);
        $now = $this->clock->now();

        return Response::html($this->view->render('pages/my-listings.twig', [
            'nav_active' => 'my',
            'listings' => $listings,
            // Renters who asked for the number in the last 7 days (M15), per listing id.
            'renters' => $this->leads->rentersPerListing(array_map(static fn ($l): int => $l->id, $listings), $now->modify('-7 days')),
            'saved' => $request->input('saved', '') ?? '',
            'done' => in_array($request->input('done', ''), ['confirmed', 'taken', 'unchanged'], true) ? $request->input('done') : null,
            'now' => $now,
        ]));
    }

    /** @param array<string, string> $vars */
    public function createForm(Request $request, array $vars): Response
    {
        $user = $this->user($request);
        $buildings = $this->buildings->forCaretaker($user->id);

        return Response::html($this->view->render('pages/listing-form.twig', [
            'nav_active' => 'my',
            'buildings' => $buildings,
            'categories' => $this->lookups->rows(LookupTable::PROPERTY_CATEGORIES),
            'power_types' => $this->lookups->rows(LookupTable::POWER_TYPES),
            'chosen' => PublicId::normalize($request->input('building', '') ?? ''),
        ]));
    }

    /** @param array<string, string> $vars */
    public function store(Request $request, array $vars): Response
    {
        $user = $this->user($request);

        $buildingId = PublicId::normalize($request->input('building', '') ?? '');
        $building = $buildingId !== null ? $this->buildings->findByPublicId($buildingId) : null;
        if ($building === null) {
            throw HttpException::badRequest('Pick a building first.');
        }

        $data = ListingData::fromInput($request->body, $this->lookups);
        $listing = $this->service->create($user, $building, $data, AuditActor::fromRequest($request, $this->hasher, $user->id));

        // ?saved=… picks the toast tone; the toast renders in my-listings.twig.
        return Response::redirect('/my/listings?saved=' . $listing->statusCode);
    }

    private function user(Request $request): User
    {
        $user = $request->attribute('user');
        assert($user instanceof User); // 'auth' middleware guarantees it

        return $user;
    }
}
