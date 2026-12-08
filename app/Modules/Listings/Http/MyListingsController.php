<?php

declare(strict_types=1);

namespace App\Modules\Listings\Http;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Security\Hasher;
use App\Modules\Accounts\User;
use App\Modules\Buildings\Building;
use App\Modules\Buildings\BuildingRepository;
use App\Modules\Leads\LeadRepository;
use App\Modules\Listings\Listing;
use App\Modules\Listings\ListingData;
use App\Modules\Listings\ListingRepository;
use App\Modules\Listings\ListingService;
use App\Modules\Listings\MyDashboard;
use App\Shared\Audit\AuditActor;
use App\Shared\Lookups\LookupService;
use App\Shared\Lookups\LookupTable;
use App\Shared\Support\Clock;
use App\Shared\Support\PublicId;
use Twig\Environment;

/**
 * Caretaker side (design §11):
 *   GET  /my/listings            their units across their buildings
 *   GET  /my/listings/new        the post-a-vacancy form
 *   POST /my/listings            create; goes active (field-verified actor) or pending_review
 *   GET  /my/listings/{id}/edit  edit form — same fields minus the building
 *   POST /my/listings/{id}       update; probation edits and resubmits go back to review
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
        $all = $this->listings->forCaretaker($user->id);
        $now = $this->clock->now();
        // Renters who asked for the number in the last 7 days (M15), per listing id.
        $renters = $this->leads->rentersPerListing(array_map(static fn ($l): int => $l->id, $all), $now->modify('-7 days'));
        $dash = new MyDashboard($all, $renters, $now);

        // Units the caretaker should answer now get the big buttons; the rest stay quiet.
        $urgent = [];
        foreach (['confirm', 'off', 'disputed'] as $bucket) {
            foreach ($dash->buckets[$bucket] as $l) {
                $urgent[$l->id] = true;
            }
        }
        // Units waiting for an answer first; otherwise newest first, as loaded (usort is stable).
        usort($all, static fn ($a, $b): int => isset($urgent[$b->id]) <=> isset($urgent[$a->id]));
        $groups = [
            'all' => $all,
            'action' => array_values(array_filter($all, static fn ($l): bool => isset($urgent[$l->id]))),
            'live' => $dash->buckets['live'],
            'review' => $dash->buckets['review'],
            'closed' => array_merge($dash->buckets['taken'], $dash->buckets['rejected']),
        ];
        $show = $request->input('show', 'all') ?? 'all';
        if (!isset($groups[$show])) {
            $show = 'all';
        }

        return Response::html($this->view->render('pages/my-listings.twig', [
            'nav_active' => 'my',
            'listings' => $groups[$show],
            'total' => count($all),
            'counts' => array_map('count', $groups),
            'show' => $show,
            'urgent' => $urgent,
            'renters' => $renters,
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

    /** @param array<string, string> $vars */
    public function editForm(Request $request, array $vars): Response
    {
        [$user, $listing, $building] = $this->owned($request, $vars);

        return Response::html($this->view->render('pages/listing-form.twig', [
            'nav_active' => 'my',
            'listing' => $listing,
            'building' => $building,
            'photos' => $this->listings->photosForEdit($listing->id),
            'categories' => $this->lookups->rows(LookupTable::PROPERTY_CATEGORIES),
            'power_types' => $this->lookups->rows(LookupTable::POWER_TYPES),
            'saved' => $request->input('saved') === '1',
            // Warn before they save: a probation edit takes a live unit off the map.
            'will_review' => $listing->statusCode === 'active'
                && !$user->hasPermission('listing.verify')
                && $user->trustScore < ListingService::TRUSTED_SCORE,
        ]));
    }

    /** @param array<string, string> $vars */
    public function update(Request $request, array $vars): Response
    {
        [$user, $listing, $building] = $this->owned($request, $vars);

        $data = ListingData::fromInput($request->body, $this->lookups);
        $fresh = $this->service->update($user, $listing, $building, $data, AuditActor::fromRequest($request, $this->hasher, $user->id));

        // 'pending_review' gets the warn toast: resubmitted or pulled back into the queue.
        return Response::redirect('/my/listings?saved=' . $fresh->statusCode);
    }

    /**
     * Loads the listing + its building and enforces ownership — non-owners get 403,
     * staff with building.manage may edit in any building (same rule as posting).
     *
     * @param array<string, string> $vars
     * @return array{User, Listing, Building}
     */
    private function owned(Request $request, array $vars): array
    {
        $user = $this->user($request);
        $publicId = PublicId::normalize($vars['id'] ?? '');
        $listing = $publicId !== null ? $this->listings->findByPublicId($publicId) : null;
        if ($listing === null) {
            throw HttpException::notFound();
        }
        $building = $this->buildings->findById($listing->buildingId);
        if ($building === null) {
            throw HttpException::notFound();
        }
        if ($building->caretakerUserId !== $user->id && !$user->hasPermission('building.manage')) {
            throw HttpException::forbidden('This unit belongs to another caretaker.');
        }

        return [$user, $listing, $building];
    }

    private function user(Request $request): User
    {
        $user = $request->attribute('user');
        assert($user instanceof User); // 'auth' middleware guarantees it

        return $user;
    }
}
