<?php

declare(strict_types=1);

namespace App\Modules\Seo;

use App\Modules\Listings\Listing;
use App\Modules\Listings\ListingRepository;
use App\Shared\Support\Time;
use Closure;
use DateTimeImmutable;
use PDO;

/**
 * sitemap.xml (design §15): home, map, indexable area guides + landmarks, indexable landing pages and
 * live listings. Rebuilt by seo:refresh into var/cache; the controller serves it.
 */
final class Sitemap
{
    /** @param PDO|Closure(): PDO $db */
    public function __construct(
        private PDO|Closure $db,
        private readonly SeoVocabulary $vocabulary,
        private readonly AreaRepository $areas,
        private readonly SeoPageRepository $pages,
        private readonly AreaGuideRepository $guides,
        private readonly LandmarkRepository $landmarks,
        private readonly ListingRepository $listings,
        private readonly int $minLive = 3,
    ) {
    }

    /** Write the sitemap to $file. Returns the URL count. */
    public function build(string $baseUrl, DateTimeImmutable $now, string $file): int
    {
        $urls = [];
        $add = static function (string $path, ?string $lastmod = null) use (&$urls, $baseUrl): void {
            $urls[] = '  <url><loc>' . $baseUrl . $path . '</loc>'
                . ($lastmod !== null ? '<lastmod>' . $lastmod . '</lastmod>' : '')
                . '</url>';
        };

        $add('/', $now->format('Y-m-d'));
        $add('/map');

        // Area guides only when indexable (S3): a published guide of MIN_WORDS, or enough live stock.
        $published = $this->guides->publishedSummaries();
        $own = $this->listings->liveCountsByArea($now->modify('-' . Listing::LIVE_DAYS . ' days'));
        $children = $this->areas->activeChildMap();
        foreach ($this->areas->selectable() as $area) {
            $live = $own[$area->id] ?? 0;
            foreach ($children[$area->id] ?? [] as $child) {
                $live += $own[$child] ?? 0;
            }
            $guide = $published[$area->id] ?? null;
            if (($guide !== null && $guide['words'] >= AreaGuide::MIN_WORDS) || $live >= $this->minLive) {
                $add('/areas/' . $area->slug, $guide === null ? null : $guide['published_at']->format('Y-m-d'));
            }
        }

        foreach ($this->landmarks->all() as $landmark) {
            if ($landmark->indexable) {
                $add($landmark->url());
            }
        }

        $areaById = [];
        foreach ($this->areas->all() as $area) {
            $areaById[$area->id] = $area;
        }
        foreach ($this->pages->indexable(2000) as $page) {
            $area = $areaById[$page->areaId] ?? null;
            $type = $this->typeFor($page->typeKey);
            if ($area !== null && $type !== null) {
                $add($type->path($area));
            }
        }

        $cutoff = Time::toDb($now->modify('-' . Listing::LIVE_DAYS . ' days'));
        $stmt = $this->db()->prepare(
            "SELECT l.public_id, c.label AS category, a.name AS area, l.last_verified_at
             FROM listings l
             JOIN buildings b ON b.id = l.building_id AND b.deleted_at IS NULL
             JOIN areas a ON a.id = b.area_id
             JOIN " . \App\Shared\Lookups\LookupTable::PROPERTY_CATEGORIES . ' c ON c.id = l.category_id
             JOIN ' . \App\Shared\Lookups\LookupTable::LISTING_STATUSES . " s ON s.id = l.status_id
             WHERE s.code = 'active' AND l.deleted_at IS NULL
               AND l.last_verified_at IS NOT NULL AND l.last_verified_at >= :cutoff"
        );
        $stmt->execute(['cutoff' => $cutoff]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $slug = Slug::make($row['category'] . ' ' . $row['area']);
            $add('/l/' . $row['public_id'] . '/' . $slug, Time::fromDb((string) $row['last_verified_at'])->format('Y-m-d'));
        }

        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
            . "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n"
            . implode("\n", $urls) . "\n</urlset>\n";

        $dir = dirname($file);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents($file, $xml);

        return count($urls);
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

    private function db(): PDO
    {
        if ($this->db instanceof Closure) {
            $this->db = ($this->db)();
        }

        return $this->db;
    }
}
