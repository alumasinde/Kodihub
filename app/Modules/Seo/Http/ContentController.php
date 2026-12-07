<?php

declare(strict_types=1);

namespace App\Modules\Seo\Http;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Security\Hasher;
use App\Modules\Accounts\User;
use App\Modules\Listings\Listing;
use App\Modules\Listings\ListingRepository;
use App\Modules\Seo\Area;
use App\Modules\Seo\AreaGuide;
use App\Modules\Seo\AreaGuideRepository;
use App\Modules\Seo\AreaGuideService;
use App\Modules\Seo\AreaRepository;
use App\Modules\Seo\Landmark;
use App\Modules\Seo\LandmarkRepository;
use App\Modules\Seo\LandmarkService;
use App\Shared\Audit\AuditActor;
use App\Shared\Support\Clock;
use App\Shared\Support\Geo\GeoPoint;
use Twig\Environment;

/**
 * Content back office (S3): area guide editor and landmark editor under /admin.
 * Every route carries perm:content.manage (editor + admin); writes also CSRF and
 * the admin.write rate policy. Bad input re-renders the form with the text kept.
 */
final class ContentController
{
    private const PER_PAGE = 50;
    private const STATES = ['none', 'draft', 'published', 'changed', 'needs'];

    public function __construct(
        private readonly Environment $view,
        private readonly AreaRepository $areas,
        private readonly AreaGuideRepository $guides,
        private readonly AreaGuideService $guideService,
        private readonly LandmarkRepository $landmarks,
        private readonly LandmarkService $landmarkService,
        private readonly ListingRepository $listings,
        private readonly Hasher $hasher,
        private readonly Clock $clock,
        private readonly string $mapCenter,
        private readonly string $mapTileUrl,
    ) {
    }

    // ---- Area guides ---------------------------------------------------------------------

    /** @param array<string, string> $vars */
    public function areas(Request $request, array $vars): Response
    {
        $q = mb_strtolower(trim((string) ($request->input('q', '') ?? '')));
        $state = (string) ($request->input('state', '') ?? '');
        $state = in_array($state, self::STATES, true) ? $state : '';
        $page = max(1, (int) ($request->input('page', '1') ?? '1'));

        $states = $this->guides->statesByArea();
        $live = $this->liveRolledUp();
        $rows = [];
        foreach ($this->areas->all() as $area) {
            if (!$area->isActive) {
                continue;
            }
            $guide = $states[$area->id] ?? ['state' => 'none', 'words' => 0];
            $n = $live[$area->id] ?? 0;
            if ($q !== '' && !str_contains(mb_strtolower($area->name . ' ' . ($area->parentName ?? '')), $q)) {
                continue;
            }
            if ($state === 'needs' ? !($guide['state'] === 'none' && $n > 0) : ($state !== '' && $guide['state'] !== $state)) {
                continue;
            }
            $rows[] = ['area' => $area, 'state' => $guide['state'], 'words' => $guide['words'], 'live' => $n];
        }
        // Areas with live stock first: they are the ones renters land on.
        usort($rows, static fn (array $a, array $b): int => [$b['live'], $a['area']->name] <=> [$a['live'], $b['area']->name]);
        $total = count($rows);

        return Response::html($this->view->render('pages/admin/areas.twig', [
            'nav_active' => 'content',
            'rows' => array_slice($rows, ($page - 1) * self::PER_PAGE, self::PER_PAGE),
            'total' => $total,
            'page' => $page,
            'has_more' => $page * self::PER_PAGE < $total,
            'filters' => array_filter(['q' => $q, 'state' => $state], static fn (string $v): bool => $v !== ''),
        ]));
    }

    /** @param array<string, string> $vars */
    public function areaForm(Request $request, array $vars): Response
    {
        $area = $this->area($vars);
        $draft = $this->guides->draft($area->id);

        return $this->renderGuideForm($request, $area, $draft->sections ?? [], $draft?->metaDescription, [], null);
    }

    /** @param array<string, string> $vars */
    public function areaSave(Request $request, array $vars): Response
    {
        $area = $this->area($vars);
        $user = $this->user($request);
        $clean = AreaGuideService::validate($request->body);
        $version = $this->version($request);
        if ($clean['errors'] !== []) {
            return $this->renderGuideForm($request, $area, $clean['sections'], $clean['meta'], $clean['errors'], null, 422, $version);
        }

        $outcome = $this->guideService->save(
            $area, $clean['sections'], $clean['meta'], $version,
            ($request->body['intent'] ?? '') === 'publish', $user->id, $this->actor($request, $user),
        );
        if ($outcome === AreaGuideService::CONFLICT) {
            return $this->renderGuideForm(
                $request, $area, $clean['sections'], $clean['meta'], [],
                'Someone else changed this guide while you were editing. Your text is below; copy what you need, reload, and save again.',
                409, $version,
            );
        }

        return Response::redirect('/admin/areas/' . $area->slug . '?done=' . $outcome);
    }

    /** @param array<string, string> $vars */
    public function areaUnpublish(Request $request, array $vars): Response
    {
        $area = $this->area($vars);
        $user = $this->user($request);
        $outcome = $this->guideService->unpublish($area, $this->version($request), $user->id, $this->actor($request, $user));

        return Response::redirect('/admin/areas/' . $area->slug . '?done=' . $outcome);
    }

    /** @param array<string, string> $vars */
    public function areaRestore(Request $request, array $vars): Response
    {
        $area = $this->area($vars);
        $user = $this->user($request);
        $rev = (string) ($request->body['revision'] ?? '');
        if (!ctype_digit($rev)) {
            throw HttpException::badRequest('Pick a revision.');
        }
        $outcome = $this->guideService->restore($area, (int) $rev, $this->version($request), $user->id, $this->actor($request, $user));

        return Response::redirect('/admin/areas/' . $area->slug . '?done=' . $outcome);
    }

    /**
     * @param array<string, ?string> $sections
     * @param array<string, string> $errors
     */
    private function renderGuideForm(Request $request, Area $area, array $sections, ?string $meta, array $errors, ?string $conflict, int $status = 200, ?int $version = null): Response
    {
        $state = $this->guides->state($area->id);
        $preview = new AreaGuide(0, $area->id, $sections + array_fill_keys(array_keys(AreaGuide::SECTIONS), null), $meta, 0, $this->clock->now());

        return Response::html($this->view->render('pages/admin/area-guide.twig', [
            'nav_active' => 'content',
            'area' => $area,
            'sections' => AreaGuide::SECTIONS,
            'values' => $sections,
            'meta' => $meta,
            'errors' => $errors,
            'conflict' => $conflict,
            'state' => $state,
            'version' => $version ?? ($state['version'] ?? 0),
            'published' => $state === null ? null : $this->guides->published($area->id),
            'preview' => $preview->rendered($area->name),
            'revisions' => $this->guides->revisions($area->id),
            'live' => $this->liveRolledUp()[$area->id] ?? 0,
            'min_words' => AreaGuide::MIN_WORDS,
            'done' => (string) ($request->input('done', '') ?? ''),
        ]), $status);
    }

    // ---- Landmarks -----------------------------------------------------------------------

    /** @param array<string, string> $vars */
    public function landmarks(Request $request, array $vars): Response
    {
        return Response::html($this->view->render('pages/admin/landmarks.twig', [
            'nav_active' => 'content',
            'rows' => $this->landmarks->all(true),
        ]));
    }

    /** @param array<string, string> $vars */
    public function landmarkNew(Request $request, array $vars): Response
    {
        return $this->renderLandmarkForm($request, null, [
            'name' => '', 'type' => 'mall', 'radius' => (string) Landmark::DEFAULT_RADIUS,
            'intro' => '', 'meta_description' => '', 'points' => '',
        ], []);
    }

    /** @param array<string, string> $vars */
    public function landmarkCreate(Request $request, array $vars): Response
    {
        $user = $this->user($request);
        $clean = $this->landmarkService->validate($request->body);
        if ($clean['errors'] !== []) {
            return $this->renderLandmarkForm($request, null, $this->posted($request), $clean['errors'], 422);
        }
        $id = $this->landmarkService->create($clean['data'], $user->id, $this->actor($request, $user));
        if ($id === 'slug_taken') {
            return $this->renderLandmarkForm($request, null, $this->posted($request), ['name' => 'Another landmark already uses that name.'], 422);
        }

        return Response::redirect('/admin/landmarks/' . $clean['data']['slug'] . '?done=created');
    }

    /** @param array<string, string> $vars */
    public function landmarkForm(Request $request, array $vars): Response
    {
        $landmark = $this->landmark($vars);

        return $this->renderLandmarkForm($request, $landmark, [
            'name' => $landmark->name,
            'type' => $landmark->typeCode,
            'radius' => (string) $landmark->radiusM,
            'intro' => $landmark->intro ?? '',
            'meta_description' => $landmark->metaDescription ?? '',
            'points' => self::pointsValue($landmark->points),
        ], []);
    }

    /** @param array<string, string> $vars */
    public function landmarkUpdate(Request $request, array $vars): Response
    {
        $landmark = $this->landmark($vars);
        $user = $this->user($request);
        $clean = $this->landmarkService->validate($request->body);
        if ($clean['errors'] !== []) {
            return $this->renderLandmarkForm($request, $landmark, $this->posted($request), $clean['errors'], 422);
        }
        $outcome = $this->landmarkService->update($landmark->id, $clean['data'], $this->version($request), $user->id, $this->actor($request, $user));
        if ($outcome === 'conflict') {
            return $this->renderLandmarkForm($request, $landmark, $this->posted($request), [
                'form' => 'Someone else changed this landmark while you were editing. Reload and try again.',
            ], 409);
        }
        if ($outcome === 'slug_taken') {
            return $this->renderLandmarkForm($request, $landmark, $this->posted($request), ['name' => 'Another landmark already uses that name.'], 422);
        }
        $fresh = $this->landmarks->find($landmark->id);

        return Response::redirect('/admin/landmarks/' . ($fresh->slug ?? $landmark->slug) . '?done=' . $outcome);
    }

    /** @param array<string, string> $vars */
    public function landmarkPublish(Request $request, array $vars): Response
    {
        $landmark = $this->landmark($vars);
        $user = $this->user($request);
        $outcome = $this->landmarkService->setPublished(
            $landmark->id, ($request->body['publish'] ?? '') === '1', $this->version($request), $user->id, $this->actor($request, $user),
        );

        return Response::redirect('/admin/landmarks/' . $landmark->slug . '?done=' . $outcome);
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $errors
     */
    private function renderLandmarkForm(Request $request, ?Landmark $landmark, array $values, array $errors, int $status = 200): Response
    {
        $near = $landmark === null ? [] : $this->landmarkService->near($landmark, 500);

        return Response::html($this->view->render('pages/admin/landmark.twig', [
            'nav_active' => 'content',
            'landmark' => $landmark,
            'values' => $values,
            'errors' => $errors,
            'near_count' => count($near),
            'near' => array_slice($near, 0, 10),
            'radius_min' => Landmark::MIN_RADIUS,
            'radius_max' => Landmark::MAX_RADIUS,
            'max_points' => Landmark::MAX_POINTS,
            'map_center' => $landmark !== null && $landmark->points !== []
                ? $landmark->points[0]->lat . ',' . $landmark->points[0]->lng
                : $this->mapCenter,
            'tile_url' => $this->mapTileUrl,
            'done' => (string) ($request->input('done', '') ?? ''),
            'now' => $this->clock->now(),
        ]), $status);
    }

    // ---- Shared --------------------------------------------------------------------------

    /** Live listings per area with each town's estates rolled in. */
    /** @return array<int, int> */
    private function liveRolledUp(): array
    {
        $own = $this->listings->liveCountsByArea($this->clock->now()->modify('-' . Listing::LIVE_DAYS . ' days'));
        $out = $own;
        foreach ($this->areas->activeChildMap() as $parent => $children) {
            foreach ($children as $child) {
                $out[$parent] = ($out[$parent] ?? 0) + ($own[$child] ?? 0);
            }
        }

        return $out;
    }

    /** @param array<string, string> $vars */
    private function area(array $vars): Area
    {
        $area = $this->areas->findBySlug($vars['slug'] ?? '');
        if ($area === null || !$area->isActive) {
            throw HttpException::notFound();
        }

        return $area;
    }

    /** @param array<string, string> $vars */
    private function landmark(array $vars): Landmark
    {
        $landmark = $this->landmarks->findBySlug($vars['slug'] ?? '');
        if ($landmark === null) {
            throw HttpException::notFound();
        }

        return $landmark;
    }

    private function user(Request $request): User
    {
        $user = $request->attribute('user');
        assert($user instanceof User);

        return $user;
    }

    private function actor(Request $request, User $user): AuditActor
    {
        return AuditActor::fromRequest($request, $this->hasher, $user->id);
    }

    private function version(Request $request): int
    {
        $v = (string) ($request->body['version'] ?? '');

        return ctype_digit($v) ? (int) $v : -1;
    }

    /** The posted landmark fields as strings, for re-rendering the form. */
    /** @return array<string, string> */
    private function posted(Request $request): array
    {
        $out = [];
        foreach (['name', 'type', 'radius', 'intro', 'meta_description', 'points'] as $k) {
            $v = $request->body[$k] ?? '';
            $out[$k] = is_string($v) ? mb_substr($v, 0, 4000) : '';
        }

        return $out;
    }

    /** @param list<GeoPoint> $points */
    private static function pointsValue(array $points): string
    {
        return implode(';', array_map(static fn (GeoPoint $p): string => sprintf('%.6F,%.6F', $p->lat, $p->lng), $points));
    }
}
