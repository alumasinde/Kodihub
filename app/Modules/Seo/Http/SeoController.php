<?php

declare(strict_types=1);

namespace App\Modules\Seo\Http;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Modules\Listings\Listing;
use App\Modules\Listings\ListingFilter;
use App\Modules\Listings\ListingRepository;
use App\Modules\Seo\Area;
use App\Modules\Seo\AreaGuide;
use App\Modules\Seo\AreaGuideRepository;
use App\Modules\Seo\AreaRepository;
use App\Modules\Seo\GuideText;
use App\Modules\Seo\Landmark;
use App\Modules\Seo\LandmarkRepository;
use App\Modules\Seo\LandmarkService;
use App\Modules\Seo\Seo;
use App\Modules\Seo\SeoPage;
use App\Modules\Seo\SeoPageRepository;
use App\Modules\Seo\SeoPageResolver;
use App\Modules\Seo\SeoType;
use App\Modules\Seo\SeoVocabulary;
use App\Modules\Seo\Sitemap;
use App\Shared\Support\Clock;
use Twig\Environment;

/**
 * SEO routes (design §15):
 *   GET /{type}-{wording}-in-{area}   landing page; wrong wording/alias 301s, unknown 404s
 *   GET /areas/{slug}                 area guide (alias 301s to the canonical slug)
 *   GET /near/{slug}                  landmark page (S3)
 *   GET /robots.txt                   generated; Disallow: / off production
 *   GET /sitemap.xml                  the seo:refresh-built file
 *
 * The catch-all registers after every static route, so it can never shadow /map etc.
 */
final class SeoController
{
    private const PAGE_SIZE = 24;
    /** Query params a landing page may carry; anything else 301s to the clean URL. */
    private const ALLOWED_QUERY = ['page', 'max', 'direct', 'free_viewing', 'category'];

    public function __construct(
        private readonly Environment $view,
        private readonly SeoPageResolver $resolver,
        private readonly SeoVocabulary $vocabulary,
        private readonly AreaRepository $areas,
        private readonly SeoPageRepository $pages,
        private readonly ListingRepository $listings,
        private readonly Sitemap $sitemap,
        private readonly Clock $clock,
        private readonly string $appUrl,
        private readonly string $appEnv,
        private readonly string $sitemapFile,
        private readonly string $mapCenter,
        private readonly string $mapTileUrl,
        private readonly AreaGuideRepository $guides,
        private readonly LandmarkRepository $landmarks,
        private readonly LandmarkService $landmarkService,
        private readonly int $minLive = 3,
    ) {
    }

    /** @param array<string, string> $vars */
    public function landing(Request $request, array $vars): Response
    {
        $resolved = $this->resolver->resolve($vars['page'] ?? '');
        if ($resolved['status'] === 'not_found') {
            throw HttpException::notFound();
        }
        if ($resolved['status'] === 'redirect') {
            return Response::redirect($resolved['url'], 301);
        }
        /** @var SeoType $type */
        $type = $resolved['type'];
        /** @var Area $area */
        $area = $resolved['area'];
        $path = $type->path($area);

        // Query allow-list (design §15 abuse rule): unknown params 301 to the clean URL.
        $unknown = array_diff(array_keys($request->query), self::ALLOWED_QUERY);
        if ($unknown !== []) {
            return Response::redirect($path, 301);
        }

        $now = $this->clock->now();
        $page = $this->pageNumber($request);
        $scope = [$area->id, ...$this->areas->childIds($area->id)];
        $filter = new ListingFilter(
            box: null,
            kind: $type->isGroup ? $type->kind : null,
            // A group page can narrow by ?category=; unknown codes drop silently.
            category: $type->isGroup ? ($request->query['category'] ?? null) : $type->code,
            maxMoveIn: $this->positiveInt($request->query['max'] ?? null),
            directOnly: ($request->query['direct'] ?? '') === '1',
            freeViewingOnly: ($request->query['free_viewing'] ?? '') === '1',
            areaIds: $scope,
        );
        $all = $this->listings->live($filter, $now->modify('-' . Listing::LIVE_DAYS . ' days'), self::PAGE_SIZE * 4);
        $listings = array_slice($all, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);
        $hasMore = count($all) > $page * self::PAGE_SIZE;

        $seoPage = $this->pages->find(SeoPage::typeKey($type), $area->id);
        $indexable = $seoPage !== null && $seoPage->indexable && $page === 1 && $request->query === [];

        $crumbs = $this->crumbs($area, [['name' => $type->heading($area), 'url' => null]]);
        $seo = new Seo(
            $type->heading($area) . ' · ' . 'KodiHub',
            $this->description($type, $area, $seoPage),
            $page > 1 ? $path . '?page=' . $page : $path,
            $indexable ? 'index, follow' : 'noindex, follow',
            breadcrumbs: $crumbs,
        );
        $seo = $seo->withLd(Seo::breadcrumbLd($crumbs, $this->appUrl));
        if ($listings !== []) {
            $seo = $seo->withLd($this->itemListLd($listings, $type, $area));
        }

        return Response::html($this->view->render('pages/seo-landing.twig', [
            'nav_active' => 'properties',
            'seo' => $seo,
            'type' => $type,
            'area' => $area,
            'listings' => $listings,
            'page_info' => $seoPage,
            'page' => $page,
            'has_more' => $hasMore,
            'path' => $path,
            'pins_json' => json_encode(array_map(static fn (Listing $l): array => [
                'lat' => $l->location->lat, 'lng' => $l->location->lng, 'title' => $l->categoryLabel,
                'rent' => $l->rent, 'url' => $l->url(), 'photo' => $l->firstPhoto(),
            ], $listings), JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
            'related' => $this->related($type, $area),
            'nearby' => $this->nearby($area, $type),
            'guide_intro' => GuideText::toHtml($this->guides->published($area->id)?->section('intro')),
            'map_center' => $this->mapCenter,
            'tile_url' => $this->mapTileUrl,
            'now' => $now,
        ]));
    }

    /** @param array<string, string> $vars */
    public function areaGuide(Request $request, array $vars): Response
    {
        $resolved = $this->areas->resolveSlug($vars['slug'] ?? '');
        if ($resolved === null || !$resolved['area']->isActive) {
            throw HttpException::notFound();
        }
        /** @var Area $area */
        $area = $resolved['area'];
        if ($resolved['isAlias'] || $request->query !== []) {
            // Aliases and any query string fold into the one canonical URL.
            return Response::redirect('/areas/' . $area->slug, 301);
        }

        $now = $this->clock->now();
        $cutoff = $now->modify('-' . Listing::LIVE_DAYS . ' days');
        $scope = [$area->id, ...$this->areas->childIds($area->id)];
        $listings = $this->listings->live(new ListingFilter(areaIds: $scope), $cutoff, 12);
        $rents = $this->listings->liveRents($scope, $cutoff);
        $guide = $this->guides->published($area->id);
        $indexable = AreaGuide::indexable($guide, count($rents), $this->minLive);

        $crumbs = $this->crumbs($area, [['name' => $area->name, 'url' => null]]);
        $description = $guide->metaDescription
            ?? (count($rents) > 0
                ? count($rents) . ' verified listings in ' . $area->label() . ', KSh ' . number_format(min(array_column($rents, 'rent')))
                    . '–' . number_format(max(array_column($rents, 'rent'))) . ' a month.'
                : 'Verified houses and business premises in ' . $area->label() . '.');
        $seo = new Seo(
            'Houses and shops for rent in ' . $area->name . ' · KodiHub',
            $description,
            '/areas/' . $area->slug,
            $indexable ? 'index, follow' : 'noindex, follow',
            breadcrumbs: $crumbs,
        );
        $seo = $seo->withLd(Seo::breadcrumbLd($crumbs, $this->appUrl));
        if ($area->centre !== null) {
            $seo = $seo->withLd(Seo::encodeLd([
                '@context' => 'https://schema.org',
                '@type' => 'Place',
                'name' => $area->label(),
                'url' => $this->appUrl . '/areas/' . $area->slug,
                'geo' => ['@type' => 'GeoCoordinates', 'latitude' => $area->centre->lat, 'longitude' => $area->centre->lng],
            ]));
        }

        return Response::html($this->view->render('pages/area-guide.twig', [
            'nav_active' => 'properties',
            'seo' => $seo,
            'area' => $area,
            'guide' => $guide?->rendered($area->name) ?? [],
            'facts' => self::facts($rents, $this->minLive),
            'children' => $this->areas->children($area->id),
            'listings' => $listings,
            'live_total' => count($rents),
            'types' => $this->areaTypes($area),
            'landmarks' => $this->landmarksIn($area),
            'now' => $now,
        ]));
    }

    /** GET /near/{slug} — live listings within reach of a landmark (S3). */
    /** @param array<string, string> $vars */
    public function landmark(Request $request, array $vars): Response
    {
        $landmark = $this->landmarks->findBySlug($vars['slug'] ?? '');
        if ($landmark === null || !$landmark->isPublished()) {
            throw HttpException::notFound();
        }
        if ($request->query !== []) {
            return Response::redirect($landmark->url(), 301);
        }

        $now = $this->clock->now();
        $near = $this->landmarkService->near($landmark, 60);
        $area = $landmark->areaId === null ? null : $this->areas->findById($landmark->areaId);
        $crumbs = $area === null
            ? [['name' => 'Home', 'url' => '/'], ['name' => $landmark->name, 'url' => null]]
            : $this->crumbs($area, [['name' => $area->name, 'url' => '/areas/' . $area->slug], ['name' => $landmark->name, 'url' => null]]);
        $rents = array_map(static fn (array $n): int => $n['listing']->rent, $near);
        $seo = new Seo(
            $landmark->heading() . ' · KodiHub',
            $landmark->metaDescription ?? ($rents !== []
                ? count($near) . ' verified listings within ' . Landmark::distanceLabel($landmark->radiusM) . ' of ' . $landmark->name
                    . ', KSh ' . number_format(min($rents)) . '–' . number_format(max($rents)) . ' a month.'
                : 'Verified houses and shops for rent near ' . $landmark->name . '.'),
            $landmark->url(),
            $landmark->indexable ? 'index, follow' : 'noindex, follow',
            breadcrumbs: $crumbs,
        );
        $seo = $seo->withLd(Seo::breadcrumbLd($crumbs, $this->appUrl));

        $reach = [];
        foreach ($this->areas->selectable() as $a) {
            if ($a->centre !== null && $landmark->distanceTo($a->centre) <= $landmark->radiusM + ($a->radiusM ?? 1000)) {
                $reach[] = $a;
            }
        }

        return Response::html($this->view->render('pages/landmark.twig', [
            'nav_active' => 'properties',
            'seo' => $seo,
            'landmark' => $landmark,
            'near' => array_map(static fn (array $n): array => [
                'listing' => $n['listing'], 'distance' => Landmark::distanceLabel($n['distance_m']),
            ], $near),
            'rent_min' => $rents === [] ? null : min($rents),
            'rent_max' => $rents === [] ? null : max($rents),
            'reach' => array_slice($reach, 0, 12),
            'pins_json' => json_encode(array_map(static fn (array $n): array => [
                'lat' => $n['listing']->location->lat, 'lng' => $n['listing']->location->lng, 'title' => $n['listing']->categoryLabel,
                'rent' => $n['listing']->rent, 'url' => $n['listing']->url(), 'photo' => $n['listing']->firstPhoto(),
            ], $near), JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
            'shape_json' => json_encode(array_map(static fn ($p): array => [$p->lat, $p->lng], $landmark->points), JSON_THROW_ON_ERROR),
            'map_center' => $landmark->points[0]->lat . ',' . $landmark->points[0]->lng,
            'tile_url' => $this->mapTileUrl,
            'now' => $now,
        ]));
    }

    /**
     * Median rent per category and verified caretakers — shown only with enough
     * live stock that the numbers mean something.
     *
     * @param list<array{category: string, label: string, rent: int, caretaker: int}> $rents
     * @return array{caretakers: int, rows: list<array{label: string, count: int, median: int, min: int, max: int}>}|null
     */
    private static function facts(array $rents, int $minLive): ?array
    {
        if (count($rents) < $minLive) {
            return null;
        }
        $by = [];
        foreach ($rents as $r) {
            $by[$r['label']][] = $r['rent'];
        }
        $rows = [];
        foreach ($by as $label => $list) {
            sort($list);
            $n = count($list);
            $median = $n % 2 === 1 ? $list[intdiv($n, 2)] : intdiv($list[$n / 2 - 1] + $list[$n / 2], 2);
            $rows[] = ['label' => (string) $label, 'count' => $n, 'median' => $median, 'min' => $list[0], 'max' => $list[$n - 1]];
        }
        usort($rows, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return ['caretakers' => count(array_unique(array_column($rents, 'caretaker'))), 'rows' => $rows];
    }

    /** Published landmarks with a point inside the area's circle (or 3 km of its centre). */
    /** @return list<Landmark> */
    private function landmarksIn(Area $area): array
    {
        if ($area->centre === null) {
            return [];
        }
        $out = [];
        foreach ($this->landmarks->all() as $landmark) {
            if ($landmark->distanceTo($area->centre) <= ($area->radiusM ?? 3000)) {
                $out[] = $landmark;
            }
        }

        return $out;
    }

    /** @param array<string, string> $vars */
    public function robotsTxt(Request $request, array $vars): Response
    {
        if ($this->appEnv !== 'production') {
            return Response::text("User-agent: *\nDisallow: /\n");
        }

        return Response::text(
            "User-agent: *\n"
            . "Allow: /\$\n"
            . "Disallow: /account\n"
            . "Disallow: /admin\n"
            . "Disallow: /api\n"
            . "Disallow: /dev\n"
            . "Disallow: /l/*/reveal\n"
            . "Disallow: /l/*/report\n"
            . "Disallow: /*?*\n"
            . "\nSitemap: {$this->appUrl}/sitemap.xml\n"
        );
    }

    /** @param array<string, string> $vars */
    public function sitemapXml(Request $request, array $vars): Response
    {
        if (!is_file($this->sitemapFile)) {
            $this->sitemap->build($this->appUrl, $this->clock->now(), $this->sitemapFile);
        }

        return Response::text((string) file_get_contents($this->sitemapFile))
            ->withHeader('Content-Type', 'application/xml; charset=utf-8');
    }

    /** Home › Kiambu › Ruaka › … — crumbs climb county → parent → area. */
    /**
     * @param list<array{name: string, url: ?string}> $tail
     * @return list<array{name: string, url: ?string}>
     */
    private function crumbs(Area $area, array $tail): array
    {
        $crumbs = [['name' => 'Home', 'url' => '/']];
        if ($area->parentName !== null && $area->parentSlug !== null) {
            $parent = $this->areas->findBySlug($area->parentSlug);
            if ($parent !== null && $parent->parentName !== null && $parent->parentSlug !== null) {
                $crumbs[] = ['name' => $parent->parentName, 'url' => '/areas/' . $parent->parentSlug];
            }
            $crumbs[] = ['name' => $area->parentName, 'url' => '/areas/' . $area->parentSlug];
        } elseif ($area->parentName !== null) {
            $crumbs[] = ['name' => $area->parentName, 'url' => null];
        }

        return [...$crumbs, ...$tail];
    }

    private function description(SeoType $type, Area $area, ?SeoPage $page): string
    {
        $live = $page === null ? 0 : $page->liveCount;
        if ($page !== null && $live > 0 && $page->minRent !== null && $page->maxRent !== null) {
            return "{$live} verified {$type->plural} in {$area->name}, KSh "
                . number_format($page->minRent) . '–' . number_format($page->maxRent) . ' a month.';
        }

        return "Verified {$type->plural} {$type->wordingText} in {$area->name}, Kenya.";
    }

    /** ItemList JSON-LD for the landing page (design §15). */
    /** @param list<Listing> $listings */
    private function itemListLd(array $listings, SeoType $type, Area $area): string
    {
        $items = [];
        foreach ($listings as $i => $l) {
            $items[] = [
                '@type' => 'ListItem',
                'position' => $i + 1,
                'url' => $this->appUrl . $l->url(),
                'name' => $l->categoryLabel . ' · ' . $l->buildingName . ', ' . $l->areaName,
            ];
        }

        return Seo::encodeLd([
            '@context' => 'https://schema.org',
            '@type' => 'ItemList',
            'name' => $type->heading($area),
            'numberOfItems' => count($items),
            'itemListElement' => $items,
        ]);
    }

    /** Indexable neighbours: same type in other areas + other types in this area. */
    /** @return list<array{label: string, url: string}> */
    private function related(SeoType $type, Area $area): array
    {
        $out = [];
        foreach ($this->pages->indexable(60) as $page) {
            if ($page->areaId === $area->id && $page->typeKey === SeoPage::typeKey($type)) {
                continue;
            }
            $other = $this->areas->findById($page->areaId);
            $otherType = $this->typeFor($page->typeKey);
            if ($other === null || $otherType === null) {
                continue;
            }
            // Same type elsewhere, or a different type in this area — both are natural links.
            if ($page->typeKey === SeoPage::typeKey($type) || $page->areaId === $area->id) {
                $out[] = ['label' => $otherType->heading($other), 'url' => $otherType->path($other)];
            }
            if (count($out) >= 12) {
                break;
            }
        }

        return $out;
    }

    /** The same type in neighbouring areas — the empty state's way out. */
    /** @return list<array{label: string, url: string}> */
    private function nearby(Area $area, SeoType $type): array
    {
        $out = [];
        foreach ($this->areas->children($area->id) as $child) {
            $out[] = ['label' => $type->heading($child), 'url' => $type->path($child)];
        }
        if ($out === [] && $area->parentSlug !== null) {
            $parent = $this->areas->findBySlug($area->parentSlug);
            if ($parent !== null) {
                $out[] = ['label' => $type->heading($parent), 'url' => $type->path($parent)];
            }
        }

        return $out;
    }

    /** Indexable types in this area — every link from a page comes from data. */
    /** @return list<array{label: string, url: string, count: int, indexable: bool}> */
    private function areaTypes(Area $area): array
    {
        $rows = [];
        foreach ($this->pages->indexable(2000) as $page) {
            if ($page->areaId !== $area->id) {
                continue;
            }
            $type = $this->typeFor($page->typeKey);
            if ($type === null) {
                continue;
            }
            $rows[] = ['label' => $type->heading($area), 'url' => $type->path($area), 'count' => $page->liveCount, 'indexable' => true];
        }

        return $rows;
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

    private function pageNumber(Request $request): int
    {
        $v = (string) ($request->query['page'] ?? '');
        if ($v === '' || !ctype_digit($v)) {
            return 1;
        }

        return max(1, (int) $v);
    }

    private function positiveInt(mixed $value): ?int
    {
        $v = is_scalar($value) ? trim((string) $value) : '';
        if ($v === '' || !ctype_digit($v) || (int) $v <= 0) {
            return null;
        }

        return (int) $v;
    }

    /**
     * GET /about — static brand page; indexable like every public page.
     *
     * @param array<string, string> $vars
     */
    public function about(Request $request, array $vars): Response
    {
        return Response::html($this->view->render('pages/about.twig', [
            'seo' => new Seo(
                title: 'About KodiHub · verified rentals, transparent move-in costs',
                description: 'KodiHub lists homes and business premises that were confirmed vacant in the last 7 days, with the full move-in cost shown up front.',
                canonical: '/about',
                robots: 'index, follow',
                breadcrumbs: [['name' => 'Home', 'url' => '/'], ['name' => 'About', 'url' => null]],
            ),
        ]));
    }

    /**
     * GET /contact — how to reach us; contact details render only when configured.
     *
     * @param array<string, string> $vars
     */
    public function contact(Request $request, array $vars): Response
    {
        return Response::html($this->view->render('pages/contact.twig', [
            'seo' => new Seo(
                title: 'Contact KodiHub',
                description: 'For a listing, tap Call or WhatsApp on the listing page, you speak to the caretaker directly. For everything else, reach the KodiHub team.',
                canonical: '/contact',
                robots: 'index, follow',
                breadcrumbs: [['name' => 'Home', 'url' => '/'], ['name' => 'Contact', 'url' => null]],
            ),
        ]));
    }

    /**
     * GET /list-your-property — nav CTA entry point; auth middleware handles guests.
     *
     * @param array<string, string> $vars
     */
    public function listYourProperty(Request $request, array $vars): Response
    {
        return Response::redirect('/my/listings/new');
    }

    /**
     * GET /properties — legacy nav link, now lives under /map.
     *
     * @param array<string, string> $vars
     */
    public function properties(Request $request, array $vars): Response
    {
        return Response::redirect('/map');
    }
}
