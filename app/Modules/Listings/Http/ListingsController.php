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
use App\Modules\Listings\Listing;
use App\Modules\Listings\ListingFilter;
use App\Modules\Listings\ListingRepository;
use App\Modules\Listings\ListingService;
use App\Modules\Seo\AreaRepository;
use App\Modules\Seo\Seo;
use App\Modules\Seo\SeoPage;
use App\Modules\Seo\SeoPageRepository;
use App\Modules\Seo\SeoType;
use App\Modules\Seo\SeoVocabulary;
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
 *   GET /api/listings?…         htmx: cards fragment + pins in #pins-update[data-pins]; else JSON
 *   POST /l/{id}/reveal         caretaker phone as a fragment, rate-limited + logged
 *   POST /l/{id}/report         problem report (dispute threshold lands in M14)
 */
final class ListingsController
{
    /** Pins per map request; cards rendered in the list (the rest are on the map). */
    private const MAX_PINS = 300;
    private const MAX_CARDS = 60;

    public function __construct(
        private readonly Environment $view,
        private readonly ListingRepository $listings,
        private readonly BuildingRepository $buildings,
        private readonly SeoPageRepository $pages,
        private readonly AreaRepository $areas,
        private readonly SeoVocabulary $vocabulary,
        private readonly LookupService $lookups,
        private readonly Hasher $hasher,
        private readonly Clock $clock,
        private readonly string $mapCenter,
        private readonly string $mapTileUrl,
        private readonly string $appUrl,
        private readonly int $takenGraceDays,
    ) {
    }

    /** @param array<string, string> $vars */
    public function home(Request $request, array $vars): Response
    {
        $now = $this->clock->now();
        $filter = new ListingFilter();
        $listings = $this->listings->live($filter, $now->modify('-' . Listing::LIVE_DAYS . ' days'), 6);

        $seo = new Seo(
            'KodiHub · Verified houses and shops for rent in Nairobi & Kiambu',
            'Verified vacancies confirmed in the last 7 days. Real move-in costs: rent, deposit and fees up front.',
            '/',
            'index, follow',
            breadcrumbs: [['name' => 'Home', 'url' => null]],
            jsonLd: [
                Seo::encodeLd([
                    '@context' => 'https://schema.org',
                    '@type' => 'Organization',
                    'name' => 'KodiHub',
                    'url' => $this->appUrl,
                ]),
                Seo::encodeLd([
                    '@context' => 'https://schema.org',
                    '@type' => 'WebSite',
                    'name' => 'KodiHub',
                    'url' => $this->appUrl . '/',
                ]),
            ],
        );

        return Response::html($this->view->render('pages/home.twig', [
            'nav_active' => 'home',
            'seo' => $seo,
            'listings' => $listings,
            'live_count' => $this->listings->liveCount($filter, $now->modify('-' . Listing::LIVE_DAYS . ' days')),
            'pins_json' => self::pinsJson($listings),
            'popular' => $this->popularSearches(),
            'browse_areas' => $this->browseAreas(),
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

        // /map is in the sitemap; filtered views canonicalise to the bare map page.
        $seo = new Seo(
            'Live map of verified rentals · KodiHub',
            'Every pin is a vacancy confirmed in the last 7 days. Filter by type, move-in cost and landlord-direct.',
            '/map',
            $request->query === [] ? 'index, follow' : 'noindex, follow',
        );

        return Response::html($this->view->render('pages/map.twig', [
            'nav_active' => 'map',
            'seo' => $seo,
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
        $building = $this->buildings->findById($listing->buildingId);

        // Unreviewed posts do not exist for the public: 404 before the slug redirect,
        // so a 301 cannot leak that the id is real. Owners and moderators get a preview.
        $preview = $listing->isUnderReview();
        if ($preview && !$this->canPreview($request->attribute('user'), $listing, $building)) {
            throw HttpException::notFound();
        }

        $canonical = ListingService::canonicalPath($listing);

        // Wrong or missing slug → canonical path (design §15); /l/{id} alone also redirects.
        if (($vars['slug'] ?? '') !== $listing->slug()) {
            return Response::redirect($canonical, 301);
        }

        $now = $this->clock->now();
        $live = $listing->isLive($now);
        $grace = $now->modify("-{$this->takenGraceDays} days");

        // §15: moderated/withdrawn listings 410 at once; taken or expired ones get a
        // grace window with "No longer available" + noindex before they too 410.
        // A preview is exempt from that window: it waits on moderation, not on renewals.
        if (in_array($listing->statusCode, ['archived', 'rejected'], true)
            || (!$preview && $listing->lastVerifiedAt !== null && $listing->lastVerifiedAt < $grace)) {
            throw HttpException::gone('This listing has been removed.');
        }

        $crumbs = [
            ['name' => 'Home', 'url' => '/'],
            ['name' => $listing->areaName, 'url' => '/areas/' . $listing->areaSlug],
            ['name' => $listing->categoryLabel . ' · ' . $listing->buildingName, 'url' => null],
        ];
        $seo = new Seo(
            $listing->categoryLabel . ' · ' . $listing->buildingName . ', ' . $listing->areaName . ' | KodiHub',
            'Verified ' . $listing->categoryLabel . ' in ' . $listing->areaName . ': KSh '
                . number_format($listing->rent) . '/month, move-in KSh ' . number_format($listing->moveInCost()) . '.',
            $canonical,
            $live ? 'index, follow' : ($preview ? 'noindex, nofollow' : 'noindex'),
            $listing->firstPhoto() !== null ? '/files/' . $listing->firstPhoto() : null,
            $crumbs,
            [
                Seo::breadcrumbLd($crumbs, $this->appUrl),
                $this->listingLd($listing, $live),
            ],
        );

        $response = Response::html($this->view->render('pages/listing.twig', [
            'nav_active' => 'properties',
            'seo' => $seo,
            'listing' => $listing,
            'building' => $building,
            'live' => $live,
            'amenities' => $this->amenities($listing, $building),
            'distances' => $this->buildingDistances($listing),
            'report_reasons' => $this->lookups->rows(LookupTable::REPORT_REASONS),
            'canonical' => $canonical,
            'preview' => $preview,
            'now' => $now,
        ]));

        // A preview is per-user: never let a shared cache hand it to someone else.
        return $preview ? $response->withHeader('Cache-Control', 'private, no-store') : $response;
    }

    /** The poster, the building's caretaker, or a moderator (listing.verify). */
    private function canPreview(mixed $user, Listing $listing, ?Building $building): bool
    {
        if (!$user instanceof User) {
            return false;
        }

        return $user->id === $listing->postedBy
            || ($building !== null && $user->id === $building->caretakerUserId)
            || $user->hasPermission('listing.verify');
    }

    /**
     * Compound + unit features for the amenities grid — only real stored fields.
     *
     * @return list<array{icon: string, label: string}>
     */
    private function amenities(Listing $listing, ?Building $building): array
    {
        $out = [];
        if ($building !== null) {
            if ($building->hasGate) {
                $out[] = ['icon' => 'fence', 'label' => 'Gated compound'];
            }
            if ($building->hasGuard) {
                $out[] = ['icon' => 'shield-check', 'label' => 'Security guard'];
            }
            if ($building->hasCctv) {
                $out[] = ['icon' => 'cctv', 'label' => 'CCTV'];
            }
            if ($building->hasParking) {
                $out[] = ['icon' => 'square-parking', 'label' => 'Parking'];
            }
            foreach ($building->fibreProviderIds as $fibreId) {
                $out[] = ['icon' => 'wifi', 'label' => $this->lookups->rowById(LookupTable::FIBRE_PROVIDERS, $fibreId)->label . ' fibre'];
            }
            if ($building->waterSourceId !== null) {
                $out[] = [
                    'icon' => 'droplets',
                    'label' => $this->lookups->rowById(LookupTable::WATER_SOURCES, $building->waterSourceId)->label
                        . ($building->waterDaysPerWeek !== null ? ' · ' . $building->waterDaysPerWeek . '× a week' : ''),
                ];
            }
        }
        if ($listing->powerTypeCode !== null) {
            $out[] = [
                'icon' => 'zap',
                'label' => $this->lookups->label(LookupTable::POWER_TYPES, $listing->powerTypeCode)
                    . ($listing->hasThreePhase ? ' (three-phase)' : ''),
            ];
        }
        if ($listing->hasFreeViewing()) {
            $out[] = ['icon' => 'eye', 'label' => 'Free viewing'];
        }
        if ($listing->isDirect()) {
            $out[] = ['icon' => 'handshake', 'label' => 'Direct deal, no agent fee'];
        }

        return $out;
    }

    /** Residence (house kinds) or Place + Offer JSON-LD (design §15). */
    private function listingLd(Listing $listing, bool $live): string
    {
        $residence = $listing->kindCode === 'house';
        $data = [
            '@context' => 'https://schema.org',
            '@type' => $residence ? 'Residence' : 'Place',
            'name' => $listing->categoryLabel . ' · ' . $listing->buildingName,
            'address' => [
                '@type' => 'PostalAddress',
                'addressLocality' => $listing->areaName,
                'addressCountry' => 'KE',
            ],
            'geo' => [
                '@type' => 'GeoCoordinates',
                'latitude' => $listing->location->lat,
                'longitude' => $listing->location->lng,
            ],
        ];
        $photos = array_map(fn (string $k): string => $this->appUrl . '/files/' . $k, $listing->photoKeys);
        if ($photos !== []) {
            $data['image'] = $photos;
        }
        $data['offers'] = [
            '@type' => 'Offer',
            'price' => $listing->rent,
            'priceCurrency' => 'KES',
            'availability' => $live ? 'https://schema.org/InStock' : 'https://schema.org/SoldOut',
            'url' => $this->appUrl . $listing->url(),
        ];

        return Seo::encodeLd($data);
    }

    /** @param array<string, string> $vars */
    public function api(Request $request, array $vars): Response
    {
        $now = $this->clock->now();
        $filter = ListingFilter::fromQuery($request->query);
        $listings = $this->listings->live($filter, $now->modify('-' . Listing::LIVE_DAYS . ' days'), self::MAX_PINS);
        $pins = self::pins($listings);

        if ($request->isHtmx()) {
            // Design §5: HTML fragment for the list. Pins ride in the body as a JSON block that
            // map.js reads after the swap: a header full of pins breaks proxy header limits.
            return Response::html($this->view->render('fragments/listing-cards.twig', [
                'listings' => array_slice($listings, 0, self::MAX_CARDS),
                'total' => count($listings),
                'capped' => count($listings) >= self::MAX_PINS,
                'pins' => $pins,
                'now' => $now,
            ]))->withHeader('Cache-Control', 'no-store')->withHeader('Vary', 'HX-Request');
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
        if ($listing->isUnderReview()) {
            throw HttpException::notFound(); // the public never saw it, so it cannot be reported
        }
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

    /** Pins JSON for the hidden #pins-data[data-pins] element (Twig escapes it into the attribute). */
    /** @param list<Listing> $listings */
    private static function pinsJson(array $listings): string
    {
        return json_encode(
            self::pins($listings),
            JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
        );
    }

    /** Popular searches (design §15): indexable landing pages, most stock first. */
    /** @return list<array{label: string, url: string, count: int, icon: string, area: string}> */
    private function popularSearches(): array
    {
        $out = [];
        foreach ($this->pages->indexable(8) as $page) {
            $area = $this->areas->findById($page->areaId);
            $type = $this->typeFor($page->typeKey);
            if ($area !== null && $type !== null) {
                $out[] = [
                    'label' => $type->heading($area),
                    'url' => $type->path($area),
                    'count' => $page->liveCount,
                    'icon' => $type->kind === 'shop' ? 'building-2' : 'home',
                    'area' => $area->name,
                ];
            }
        }

        return $out;
    }

    /**
     * Browse-by-area links: towns (hubs) grouped under their county, in directory order.
     *
     * @return array<string, list<array{name: string, slug: string}>>
     */
    private function browseAreas(): array
    {
        $out = [];
        foreach ($this->areas->selectable() as $area) {
            if ($area->level === 'town') {
                $out[$area->parentName ?? 'Other'][] = ['name' => $area->name, 'slug' => $area->slug];
            }
        }

        return $out;
    }

    private function typeFor(string $typeKey): ?SeoType
    {
        [$kind, $code] = explode(':', $typeKey, 2) + ['', ''];
        try {
            return $kind === 'g' ? $this->vocabulary->group($code) : $this->vocabulary->type($code);
        } catch (\InvalidArgumentException) {
            return null;
        }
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
            'title' => $l->categoryLabel . ' · ' . $l->buildingName,
            'area' => $l->areaName,
            'rent' => $l->rent,
            'moveIn' => $l->moveInCost(),
            'kind' => $l->kindCode,
            'url' => $l->url(),
            'photo' => $l->firstPhoto(),
        ], $listings);
    }
}
