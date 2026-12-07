<?php

declare(strict_types=1);

namespace App\Modules\Seo;

use App\Modules\Listings\Listing;
use App\Modules\Listings\ListingRepository;
use App\Modules\Moderation\ContentFilter;
use App\Shared\Audit\AuditActor;
use App\Shared\Audit\AuditLogger;
use App\Shared\Lookups\LookupService;
use App\Shared\Lookups\LookupTable;
use App\Shared\Support\Clock;
use App\Shared\Support\Geo\Geo;
use App\Shared\Support\Geo\GeoPoint;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Landmark writes and counts (S3). Writes lock the row, check the form version
 * and audit inside the transaction; refresh() applies the seo_pages index gate.
 */
final class LandmarkService
{
    public function __construct(
        private readonly LandmarkRepository $landmarks,
        private readonly ListingRepository $listings,
        private readonly AreaRepository $areas,
        private readonly LookupService $lookups,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
        private readonly int $minLive = 3,
        private readonly int $dropAfterDays = 14,
    ) {
    }

    /**
     * Clean the posted form. "points" is "lat,lng" pairs separated by ";" (the map
     * editor writes it); anything malformed is an error, never silently dropped.
     *
     * @param array<string, mixed> $input
     * @return array{data: array{name: string, slug: string, type: string, radius: int, intro: ?string, meta: ?string, points: list<GeoPoint>}, errors: array<string, string>}
     */
    public function validate(array $input): array
    {
        $str = static fn (string $k): string => is_string($input[$k] ?? null) ? (string) $input[$k] : '';
        $errors = [];

        $name = GuideText::line($str('name')) ?? '';
        if ($name === '' || mb_strlen($name) > 80) {
            $errors['name'] = 'Give it a name of up to 80 characters.';
        } elseif (ContentFilter::hasContact($name)) {
            $errors['name'] = 'No phone numbers, emails or links.';
        }
        $slug = Slug::make($name);
        if ($slug === 'new') {
            $errors['name'] = 'That name is reserved, add a word to it.';
        } elseif ($name !== '' && !Slug::isValid($slug)) {
            $errors['name'] = 'The name needs letters or numbers.';
        }

        $type = $str('type');
        if ($this->lookups->find(LookupTable::LANDMARK_TYPES, $type) === null) {
            $errors['type'] = 'Pick a type.';
        }

        $radiusRaw = trim($str('radius'));
        $radius = ctype_digit($radiusRaw) ? (int) $radiusRaw : 0;
        if ($radius < Landmark::MIN_RADIUS || $radius > Landmark::MAX_RADIUS) {
            $errors['radius'] = 'Radius is ' . Landmark::MIN_RADIUS . ' to ' . Landmark::MAX_RADIUS . ' metres.';
        }

        $intro = GuideText::clean($str('intro'));
        $problem = GuideText::problem($intro);
        if ($problem !== null) {
            $errors['intro'] = $problem;
        }
        $meta = GuideText::line($str('meta_description'));
        $problem = GuideText::problem($meta, GuideText::MAX_META);
        if ($problem !== null) {
            $errors['meta_description'] = $problem;
        }

        $points = [];
        $raw = trim($str('points'));
        $pairs = $raw === '' ? [] : explode(';', $raw);
        if ($pairs === []) {
            $errors['points'] = 'Click the map to place at least one point.';
        } elseif (count($pairs) > Landmark::MAX_POINTS) {
            $errors['points'] = 'At most ' . Landmark::MAX_POINTS . ' points.';
        } else {
            foreach ($pairs as $pair) {
                try {
                    $p = GeoPoint::fromString($pair);
                } catch (InvalidArgumentException) {
                    $errors['points'] = 'A point is malformed, place the points again.';
                    break;
                }
                if (!Landmark::inBounds($p)) {
                    $errors['points'] = 'Every point must be in Nairobi or Kiambu.';
                    break;
                }
                $points[] = $p;
            }
        }

        return [
            'data' => ['name' => $name, 'slug' => $slug, 'type' => $type, 'radius' => $radius, 'intro' => $intro, 'meta' => $meta, 'points' => $points],
            'errors' => $errors,
        ];
    }

    /**
     * @param array{name: string, slug: string, type: string, radius: int, intro: ?string, meta: ?string, points: list<GeoPoint>} $data
     * @return int|'slug_taken' The new id.
     */
    public function create(array $data, int $by, AuditActor $actor): int|string
    {
        $now = $this->clock->now();

        return $this->landmarks->transaction(function () use ($data, $by, $actor, $now): int|string {
            if ($this->landmarks->slugTaken($data['slug'])) {
                return 'slug_taken';
            }
            $id = $this->landmarks->create(
                $data['slug'], $data['name'], $this->typeId($data['type']), $this->nearestArea($data['points']),
                $data['radius'], $data['intro'], $data['meta'], $data['points'], $by, $now,
            );
            $this->audit->record('landmark.created', 'landmark', (string) $id, [
                'slug' => $data['slug'], 'type' => $data['type'], 'radius_m' => $data['radius'], 'points' => count($data['points']),
            ], $actor);

            return $id;
        });
    }

    /**
     * A published landmark keeps its slug (its URL is live); before that a rename
     * moves it.
     *
     * @param array{name: string, slug: string, type: string, radius: int, intro: ?string, meta: ?string, points: list<GeoPoint>} $data
     * @return 'saved'|'conflict'|'slug_taken'|'missing'
     */
    public function update(int $id, array $data, int $version, int $by, AuditActor $actor): string
    {
        $now = $this->clock->now();

        return $this->landmarks->transaction(function () use ($id, $data, $version, $by, $actor, $now): string {
            $old = $this->landmarks->find($id, true);
            if ($old === null) {
                return 'missing';
            }
            if ($old->version !== $version) {
                return 'conflict';
            }
            $slug = $old->slugLocked ? $old->slug : $data['slug'];
            if ($slug !== $old->slug && $this->landmarks->slugTaken($slug, $id)) {
                return 'slug_taken';
            }
            $this->landmarks->update(
                $id, $slug, $data['name'], $this->typeId($data['type']), $this->nearestArea($data['points']),
                $data['radius'], $data['intro'], $data['meta'], $data['points'], $by, $now,
            );
            $changed = [];
            foreach (['name' => $old->name, 'type' => $old->typeCode, 'radius' => $old->radiusM, 'intro' => $old->intro, 'meta' => $old->metaDescription] as $k => $v) {
                if ($v !== $data[$k]) {
                    $changed[] = $k;
                }
            }
            if (self::pointsKey($old->points) !== self::pointsKey($data['points'])) {
                $changed[] = 'points';
            }
            $this->audit->record('landmark.updated', 'landmark', (string) $id, [
                'slug' => $slug, 'changed' => $changed, 'radius_m' => $data['radius'], 'points' => count($data['points']),
            ], $actor);

            return 'saved';
        });
    }

    /** @return 'published'|'unpublished'|'unchanged'|'conflict'|'missing' */
    public function setPublished(int $id, bool $publish, int $version, int $by, AuditActor $actor): string
    {
        $now = $this->clock->now();

        $outcome = $this->landmarks->transaction(function () use ($id, $publish, $version, $by, $actor, $now): string {
            $old = $this->landmarks->find($id, true);
            if ($old === null) {
                return 'missing';
            }
            if ($old->isPublished() === $publish) {
                return 'unchanged';
            }
            if ($old->version !== $version) {
                return 'conflict';
            }
            $this->landmarks->setPublished($id, $publish, $by, $now);
            $this->audit->record($publish ? 'landmark.published' : 'landmark.unpublished', 'landmark', (string) $id, [
                'slug' => $old->slug,
            ], $actor);

            return $publish ? 'published' : 'unpublished';
        });
        if ($outcome === 'published') {
            $this->refreshOne($id, $now);
        }

        return $outcome;
    }

    /**
     * Live listings near the landmark, nearest first.
     *
     * @return list<array{listing: Listing, distance_m: int}>
     */
    public function near(Landmark $landmark, int $limit = 60): array
    {
        $box = $landmark->box();
        if ($box === null) {
            return [];
        }

        return $this->listings->liveNearLandmark(
            $landmark->id, $box, $landmark->radiusM, $this->clock->now()->modify('-' . Listing::LIVE_DAYS . ' days'), $limit,
        );
    }

    /** Recount every landmark and apply the index gate (seo:refresh). Returns rows written. */
    public function refresh(DateTimeImmutable $now): int
    {
        $n = 0;
        foreach ($this->landmarks->all(true) as $landmark) {
            $this->apply($landmark, $now);
            $n++;
        }

        return $n;
    }

    private function refreshOne(int $id, DateTimeImmutable $now): void
    {
        $landmark = $this->landmarks->find($id);
        if ($landmark !== null) {
            $this->apply($landmark, $now);
        }
    }

    private function apply(Landmark $landmark, DateTimeImmutable $now): void
    {
        $count = count($this->near($landmark, 500));
        $previous = $landmark->indexedSince === null && $landmark->zeroSince === null && !$landmark->indexable && $landmark->liveCount === 0
            ? null
            : [$landmark->indexable, $landmark->indexedSince, $landmark->zeroSince];
        [$indexable, $since, $zero] = SeoPageRepository::gateFor($previous, $count, $this->minLive, $this->dropAfterDays, $now);
        $this->landmarks->saveCount($landmark->id, $count, $indexable, $since, $zero, $now);
    }

    /** The selectable area whose centre is nearest the first point (breadcrumbs). */
    /** @param list<GeoPoint> $points */
    private function nearestArea(array $points): ?int
    {
        if ($points === []) {
            return null;
        }
        $best = null;
        $bestD = INF;
        foreach ($this->areas->selectable() as $area) {
            if ($area->centre === null) {
                continue;
            }
            $d = Geo::distanceM($area->centre, $points[0]);
            if ($d < $bestD) {
                $bestD = $d;
                $best = $area->id;
            }
        }

        return $best;
    }

    private function typeId(string $code): int
    {
        return $this->lookups->id(LookupTable::LANDMARK_TYPES, $code);
    }

    /** @param list<GeoPoint> $points */
    private static function pointsKey(array $points): string
    {
        return implode(';', array_map(static fn (GeoPoint $p): string => sprintf('%.6F,%.6F', $p->lat, $p->lng), $points));
    }
}
