<?php

declare(strict_types=1);

namespace App\Modules\Seo;

use App\Shared\Support\Time;
use App\Shared\Support\Transactional;
use Closure;
use DateTimeImmutable;
use PDO;

/**
 * area_guides + area_guide_revisions (S3). Revisions are insert-only; the guide
 * row holds the draft and published pointers plus a version for edit conflicts.
 */
final class AreaGuideRepository
{
    use Transactional;

    private const REVISION = 'r.id, r.area_id, r.intro, r.getting_around, r.water_power, r.shops_schools,
        r.rent_notes, r.meta_description, r.word_count, r.created_at,
        TRIM(CONCAT(COALESCE(u.first_name, \'\'), \' \', COALESCE(u.last_name, \'\'))) AS author';

    /** @param PDO|Closure(): PDO $db */
    public function __construct(private PDO|Closure $db)
    {
    }

    /**
     * The guide row, or null when the area has never had one. FOR UPDATE when $lock.
     *
     * @return array{draft: int, published: ?int, published_at: ?DateTimeImmutable, version: int}|null
     */
    public function state(int $areaId, bool $lock = false): ?array
    {
        $stmt = $this->db()->prepare(
            'SELECT draft_revision_id, published_revision_id, published_at, version
             FROM area_guides WHERE area_id = :a' . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute(['a' => $areaId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'draft' => (int) $row['draft_revision_id'],
            'published' => $row['published_revision_id'] === null ? null : (int) $row['published_revision_id'],
            'published_at' => $row['published_at'] === null ? null : Time::fromDb((string) $row['published_at']),
            'version' => (int) $row['version'],
        ];
    }

    /** A revision of this area's guide (never another area's). */
    public function revision(int $areaId, int $revisionId): ?AreaGuide
    {
        $stmt = $this->db()->prepare(
            'SELECT ' . self::REVISION . ' FROM area_guide_revisions r LEFT JOIN users u ON u.id = r.created_by
             WHERE r.id = :id AND r.area_id = :a'
        );
        $stmt->execute(['id' => $revisionId, 'a' => $areaId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::hydrate($row) : null;
    }

    public function published(int $areaId): ?AreaGuide
    {
        return $this->pointed($areaId, 'published_revision_id');
    }

    public function draft(int $areaId): ?AreaGuide
    {
        return $this->pointed($areaId, 'draft_revision_id');
    }

    /** @return list<AreaGuide> Newest first. */
    public function revisions(int $areaId, int $limit = 20): array
    {
        $stmt = $this->db()->prepare(
            'SELECT ' . self::REVISION . ' FROM area_guide_revisions r LEFT JOIN users u ON u.id = r.created_by
             WHERE r.area_id = :a ORDER BY r.id DESC LIMIT ' . max(1, min($limit, 100))
        );
        $stmt->execute(['a' => $areaId]);

        return array_values(array_map(self::hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** @param array<string, ?string> $sections */
    public function insertRevision(int $areaId, array $sections, ?string $meta, int $words, int $by, DateTimeImmutable $now): int
    {
        $this->db()->prepare(
            'INSERT INTO area_guide_revisions
                (area_id, intro, getting_around, water_power, shops_schools, rent_notes, meta_description, word_count, created_at, created_by)
             VALUES (:a, :intro, :around, :water, :shops, :rent, :meta, :words, :now, :by)'
        )->execute([
            'a' => $areaId,
            'intro' => $sections['intro'] ?? null,
            'around' => $sections['getting_around'] ?? null,
            'water' => $sections['water_power'] ?? null,
            'shops' => $sections['shops_schools'] ?? null,
            'rent' => $sections['rent_notes'] ?? null,
            'meta' => $meta,
            'words' => $words,
            'now' => Time::toDb($now),
            'by' => $by,
        ]);

        return (int) $this->db()->lastInsertId();
    }

    public function create(int $areaId, int $revisionId, int $by, DateTimeImmutable $now): void
    {
        $this->db()->prepare(
            'INSERT INTO area_guides (area_id, draft_revision_id, version, created_at, created_by)
             VALUES (:a, :rev, 1, :now, :by)'
        )->execute(['a' => $areaId, 'rev' => $revisionId, 'now' => Time::toDb($now), 'by' => $by]);
    }

    public function pointDraft(int $areaId, int $revisionId, int $by, DateTimeImmutable $now): void
    {
        $this->db()->prepare(
            'UPDATE area_guides SET draft_revision_id = :rev, version = version + 1, updated_at = :now, updated_by = :by
             WHERE area_id = :a'
        )->execute(['rev' => $revisionId, 'now' => Time::toDb($now), 'by' => $by, 'a' => $areaId]);
    }

    public function publish(int $areaId, int $revisionId, int $by, DateTimeImmutable $now): void
    {
        $this->db()->prepare(
            'UPDATE area_guides SET published_revision_id = :rev, published_at = :now, published_by = :by,
                version = version + 1, updated_at = :now2, updated_by = :by2
             WHERE area_id = :a'
        )->execute(['rev' => $revisionId, 'now' => Time::toDb($now), 'by' => $by, 'now2' => Time::toDb($now), 'by2' => $by, 'a' => $areaId]);
    }

    public function unpublish(int $areaId, int $by, DateTimeImmutable $now): void
    {
        $this->db()->prepare(
            'UPDATE area_guides SET published_revision_id = NULL, published_at = NULL, published_by = NULL,
                version = version + 1, updated_at = :now, updated_by = :by
             WHERE area_id = :a'
        )->execute(['now' => Time::toDb($now), 'by' => $by, 'a' => $areaId]);
    }

    /**
     * Published guides: area id => word count + published_at, for the index gate,
     * the sitemap and the home page's "Browse by area".
     *
     * @return array<int, array{words: int, published_at: DateTimeImmutable}>
     */
    public function publishedSummaries(): array
    {
        $stmt = $this->db()->query(
            'SELECT g.area_id, r.word_count, g.published_at FROM area_guides g
             JOIN area_guide_revisions r ON r.id = g.published_revision_id'
        );
        $out = [];
        foreach ($stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['area_id']] = [
                'words' => (int) $row['word_count'],
                'published_at' => Time::fromDb((string) $row['published_at']),
            ];
        }

        return $out;
    }

    /**
     * Guide state per area for the admin list: 'none', 'draft' (never published),
     * 'published', or 'changed' (published, with a newer draft).
     *
     * @return array<int, array{state: string, words: int}>
     */
    public function statesByArea(): array
    {
        $stmt = $this->db()->query(
            'SELECT g.area_id, g.draft_revision_id, g.published_revision_id, d.word_count
             FROM area_guides g JOIN area_guide_revisions d ON d.id = g.draft_revision_id'
        );
        $out = [];
        foreach ($stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $published = $row['published_revision_id'];
            $state = $published === null ? 'draft'
                : ((int) $published === (int) $row['draft_revision_id'] ? 'published' : 'changed');
            $out[(int) $row['area_id']] = ['state' => $state, 'words' => (int) $row['word_count']];
        }

        return $out;
    }

    private function pointed(int $areaId, string $column): ?AreaGuide
    {
        // $column is one of two code-defined names, never input.
        assert(in_array($column, ['published_revision_id', 'draft_revision_id'], true));
        $stmt = $this->db()->prepare(
            'SELECT ' . self::REVISION . ' FROM area_guides g
             JOIN area_guide_revisions r ON r.id = g.' . $column . '
             LEFT JOIN users u ON u.id = r.created_by
             WHERE g.area_id = :a'
        );
        $stmt->execute(['a' => $areaId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::hydrate($row) : null;
    }

    /** @param array<string, mixed> $row */
    private static function hydrate(array $row): AreaGuide
    {
        $sections = [];
        foreach (array_keys(AreaGuide::SECTIONS) as $key) {
            $sections[$key] = $row[$key] === null ? null : (string) $row[$key];
        }
        $author = trim((string) ($row['author'] ?? ''));

        return new AreaGuide(
            (int) $row['id'],
            (int) $row['area_id'],
            $sections,
            $row['meta_description'] === null ? null : (string) $row['meta_description'],
            (int) $row['word_count'],
            Time::fromDb((string) $row['created_at']),
            $author === '' ? null : $author,
        );
    }

    private function db(): PDO
    {
        if ($this->db instanceof Closure) {
            $this->db = ($this->db)();
        }

        return $this->db;
    }
}
