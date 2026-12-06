<?php

declare(strict_types=1);

namespace App\Modules\Listings\Http;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Security\Hasher;
use App\Modules\Buildings\BuildingRepository;
use App\Modules\Listings\Listing;
use App\Modules\Listings\ListingFilter;
use App\Modules\Listings\ListingRepository;
use App\Modules\Listings\ListingService;
use App\Shared\Lookups\LookupService;
use App\Shared\Lookups\LookupTable;
use App\Shared\Support\Clock;
use App\Shared\Support\Geo\BoundingBox;
use App\Shared\Support\Geo\GeoPoint;
use App\Shared\Support\PublicId;
use Twig\Environment;

/**
 * The public side of listings (design §11).
 *   GET /                       content home with live listings + compact map
 *   GET /map                    full-screen map (list left, map right; sheet on mobile)
 *   GET /l/{id}[/{slug}]        listing page; wrong slug 301s to the canonical path
 *   GET /api/listings?…         htmx: cards fragment + pins in HX-Trigger; else JSON
 *   POST /l/{id}/reveal         caretaker phone as a fragment, rate-limited + logged
 *   POST /l/{id}/report         problem report (dispute threshold lands in M14)
 */
final class ListingsController
{
    public function __construct(
        private readonly Environment $view,
        private readonly ListingRepository $listings,
        private readonly BuildingRepository $buildings,
        private readonly LookupService $lookups,
        private readonly Hasher $hasher,
        private readonly Clock $clock,
        private readonly string $mapCenter,
        private readonly string $mapTileUrl,
    ) {
    }

    /** @param array<string, string> $vars */
    public function home(Request $request, array $vars): Response
    {
        $now = $this->clock->now();
        $filter = new ListingFilter();
        $listings = $this->listings->live($filter, $now->modify('-' . Listing::LIVE_DAYS . ' days'), 6);

        return Response::html($this->view->render('pages/home.twig', [
            'nav_active' => 'home',
            'listings' => $listings,
            'live_count' => $this->listings->liveCount($filter, $now->modify('-' . Listing::LIVE_DAYS . ' days')),
            'pins_json' => self::pinsJson($listings),
            'now' => $now,
        ]));
    }

    /** @param array<string, string> $vars */
    public function map(Request $request, array $vars): Response
    {
        $now = $this->clock->now();
        $filter = ListingFilter::fromQuery($request->query);
        $filter = new ListingFilter(
            $filter->box ?? BoundingBox::around(GeoPoint::fromString($this->mapCenter), 3000),
            $filter->kind, $filter->category, $filter->maxMoveIn, $filter->directOnly, $filter->freeViewingOnly,
        );
        $listings = $this->listings->live($filter, $now->modify('-' . Listing::LIVE_DAYS . ' days'));

        return Response::html($this->view->render('pages/map.twig', [
            'nav_active' => 'map',
            'listings' => $listings,
            'pins_json' => self::pinsJson($listings),
            'filter' => $filter,
            'categories' => $this->lookups->rows(LookupTable::PROPERTY_CATEGORIES),
            'map_center' => $this->mapCenter,
            'tile_url' => $this->mapTileUrl,
            'now' => $now,
        ]));
    }

    /** @param array<string, string> $vars */
    public function show(Request $request, array $vars): Response
    {
        $listing = $this->listing($vars);
        $canonical = ListingService::canonicalPath($listing);

        // Wrong or missing slug → canonical path (design §15); /l/{id} alone also redirects.
        if (($vars['slug'] ?? '') !== $listing->slug()) {
            return Response::redirect($canonical, 301);
        }

        $now = $this->clock->now();

        return Response::html($this->view->render('pages/listing.twig', [
            'nav_active' => 'properties',
            'listing' => $listing,
            'live' => $listing->isLive($now),
            'distances' => $this->buildingDistances($listing),
            'report_reasons' => $this->lookups->rows(LookupTable::REPORT_REASONS),
            'canonical' => $canonical,
            'now' => $now,
        ]));
    }

    /** @param array<string, string> $vars */
    public function api(Request $request, array $vars): Response
    {
        $now = $this->clock->now();
        $filter = ListingFilter::fromQuery($request->query);
        $listings = $this->listings->live($filter, $now->modify('-' . Listing::LIVE_DAYS . ' days'));
        $pins = self::pins($listings);

        if ($request->isHtmx()) {
            // Design §5: HTML fragment for the list; pins travel in HX-Trigger for map.js.
            $response = Response::html(
                $this->view->render('fragments/listing-cards.twig', ['listings' => $listings, 'now' => $now])
            );
            $response->withHeader('HX-Trigger', json_encode(['listings' => $pins], JSON_THROW_ON_ERROR));

            return $response;
        }

        return Response::json(['pins' => $pins, 'count' => count($listings)]);
    }

    /** @param array<string, string> $vars */
    public function reveal(Request $request, array $vars): Response
    {
        $listing = $this->listing($vars);
        if (!$listing->isLive($this->clock->now())) {
            throw HttpException::notFound();
        }

        $channel = ($request->input('channel') ?? 'call') === 'whatsapp' ? 'whatsapp' : 'call';
        $this->listings->recordLead(
            $listing->id,
            $channel,
            $this->hasher->visitor($request->clientIp(), $request->header('User-Agent') ?? ''),
            $this->clock->now(),
        );

        $phone = $this->listings->caretakerPhone($listing);

        return Response::html($this->view->render('fragments/phone.twig', [
            'phone' => $phone,
            'channel' => $channel,
        ]));
    }

    /** @param array<string, string> $vars */
    public function report(Request $request, array $vars): Response
    {
        $listing = $this->listing($vars);
        $reason = trim((string) ($request->input('reason') ?? ''));
        if ($this->lookups->find(LookupTable::REPORT_REASONS, $reason) === null) {
            throw HttpException::badRequest('Pick a reason.');
        }
        $this->listings->recordReport(
            $listing->id,
            $reason,
            $this->hasher->visitor($request->clientIp(), $request->header('User-Agent') ?? ''),
            $request->input('note'),
            $this->clock->now(),
        );

        return Response::html($this->view->render('fragments/report-thanks.twig'));
    }

    /** @param array<string, string> $vars */
    private function listing(array $vars): Listing
    {
        $publicId = PublicId::normalize($vars['id'] ?? '');
        if ($publicId === null) {
            throw HttpException::notFound();
        }
        $listing = $this->listings->findByPublicId($publicId);
        if ($listing === null) {
            throw HttpException::notFound();
        }

        return $listing;
    }

    /** @return list<array{place_type: string, place: string, distance_m: int}> */
    private function buildingDistances(Listing $listing): array
    {
        return $this->buildings->placeDistances($listing->buildingId);
    }

    /** Pins as hex-safe JSON for an inline <script type="application/json"> block. */
    /** @param list<Listing> $listings */
    private static function pinsJson(array $listings): string
    {
        return json_encode(
            self::pins($listings),
            JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
        );
    }

    /**
     * @param list<Listing> $listings
     * @return list<array<string, mixed>>
     */
    private static function pins(array $listings): array
    {
        return array_map(static fn (Listing $l): array => [
            'id' => $l->publicId,
            'lat' => $l->location->lat,
            'lng' => $l->location->lng,
            'title' => $l->categoryLabel . ' — ' . $l->buildingName,
            'area' => $l->areaName,
            'rent' => $l->rent,
            'moveIn' => $l->moveInCost(),
            'kind' => $l->kindCode,
            'url' => $l->url(),
            'photo' => $l->firstPhoto(),
        ], $listings);
    }
}
