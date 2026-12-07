<?php

declare(strict_types=1);

namespace App\Modules\Seo;

use App\Shared\Audit\AuditActor;
use App\Shared\Audit\AuditLogger;
use App\Shared\Support\Clock;

/**
 * Area guide writes (S3): validate, save a draft revision, publish, unpublish,
 * restore. Each runs in one transaction with the guide row locked and the audit
 * row written inside it; a stale form version is refused, never merged.
 */
final class AreaGuideService
{
    public const SAVED = 'saved';
    public const PUBLISHED = 'published';
    public const UNCHANGED = 'unchanged';
    public const CONFLICT = 'conflict';

    public function __construct(
        private readonly AreaGuideRepository $guides,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * Clean the posted form. Errors are keyed by field so the form can be shown
     * again with the editor's text intact.
     *
     * @param array<string, mixed> $input
     * @return array{sections: array<string, ?string>, meta: ?string, errors: array<string, string>}
     */
    public static function validate(array $input): array
    {
        $sections = [];
        $errors = [];
        foreach (array_keys(AreaGuide::SECTIONS) as $key) {
            $raw = $input[$key] ?? null;
            $sections[$key] = GuideText::clean(is_string($raw) ? $raw : null);
            $problem = GuideText::problem($sections[$key]);
            if ($problem !== null) {
                $errors[$key] = $problem;
            }
        }
        $rawMeta = $input['meta_description'] ?? null;
        $meta = GuideText::line(is_string($rawMeta) ? $rawMeta : null);
        $problem = GuideText::problem($meta, GuideText::MAX_META);
        if ($problem !== null) {
            $errors['meta_description'] = $problem;
        }

        return ['sections' => $sections, 'meta' => $meta, 'errors' => $errors];
    }

    /**
     * Save the form as the new draft; publish it too when $publish. $version is the
     * one the form was loaded with (0 = the area had no guide yet).
     *
     * @param array<string, ?string> $sections Already validated.
     * @return self::SAVED|self::PUBLISHED|self::UNCHANGED|self::CONFLICT
     */
    public function save(Area $area, array $sections, ?string $meta, int $version, bool $publish, int $by, AuditActor $actor): string
    {
        $now = $this->clock->now();

        return $this->guides->transaction(function () use ($area, $sections, $meta, $version, $publish, $by, $actor, $now): string {
            $state = $this->guides->state($area->id, true);
            if (($state['version'] ?? 0) !== $version) {
                return self::CONFLICT;
            }
            $draft = $state === null ? null : $this->guides->draft($area->id);
            $words = 0;
            foreach ($sections as $text) {
                $words += GuideText::words($text);
            }

            $revisionId = $draft?->revisionId;
            if ($draft === null || !$draft->sameAs($sections, $meta)) {
                $revisionId = $this->guides->insertRevision($area->id, $sections, $meta, $words, $by, $now);
                if ($state === null) {
                    $this->guides->create($area->id, $revisionId, $by, $now);
                } else {
                    $this->guides->pointDraft($area->id, $revisionId, $by, $now);
                }
                $this->audit->record('area_guide.saved', 'area', (string) $area->id, [
                    'slug' => $area->slug,
                    'revision' => $revisionId,
                    'changed' => $draft === null ? array_keys(array_filter($sections)) : $draft->changedSections($sections, $meta),
                    'word_count' => $words,
                ], $actor);
            }
            assert($revisionId !== null);

            if (!$publish) {
                return $revisionId === $draft?->revisionId ? self::UNCHANGED : self::SAVED;
            }
            if ($state !== null && $state['published'] === $revisionId) {
                return self::UNCHANGED;
            }
            $this->guides->publish($area->id, $revisionId, $by, $now);
            $this->audit->record('area_guide.published', 'area', (string) $area->id, [
                'slug' => $area->slug,
                'revision' => $revisionId,
                'word_count' => $words,
            ], $actor);

            return self::PUBLISHED;
        });
    }

    /** @return 'unpublished'|self::UNCHANGED|self::CONFLICT */
    public function unpublish(Area $area, int $version, int $by, AuditActor $actor): string
    {
        $now = $this->clock->now();

        return $this->guides->transaction(function () use ($area, $version, $by, $actor, $now): string {
            $state = $this->guides->state($area->id, true);
            if ($state === null || $state['published'] === null) {
                return self::UNCHANGED;
            }
            if ($state['version'] !== $version) {
                return self::CONFLICT;
            }
            $this->guides->unpublish($area->id, $by, $now);
            $this->audit->record('area_guide.unpublished', 'area', (string) $area->id, [
                'slug' => $area->slug,
                'revision' => $state['published'],
            ], $actor);

            return 'unpublished';
        });
    }

    /**
     * Copy an older revision into a new draft (history stays append-only).
     *
     * @return 'restored'|self::UNCHANGED|self::CONFLICT|'missing'
     */
    public function restore(Area $area, int $revisionId, int $version, int $by, AuditActor $actor): string
    {
        $now = $this->clock->now();

        return $this->guides->transaction(function () use ($area, $revisionId, $version, $by, $actor, $now): string {
            $state = $this->guides->state($area->id, true);
            $old = $this->guides->revision($area->id, $revisionId);
            if ($state === null || $old === null) {
                return 'missing';
            }
            if ($state['version'] !== $version) {
                return self::CONFLICT;
            }
            if ($state['draft'] === $revisionId) {
                return self::UNCHANGED;
            }
            $newId = $this->guides->insertRevision($area->id, $old->sections, $old->metaDescription, $old->wordCount, $by, $now);
            $this->guides->pointDraft($area->id, $newId, $by, $now);
            $this->audit->record('area_guide.restored', 'area', (string) $area->id, [
                'slug' => $area->slug,
                'from_revision' => $revisionId,
                'revision' => $newId,
            ], $actor);

            return 'restored';
        });
    }
}
