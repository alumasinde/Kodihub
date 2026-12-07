<?php

declare(strict_types=1);

namespace App\Modules\Seo;

use DateTimeImmutable;

/** One revision of an area guide (S3). Revisions are never updated. */
final class AreaGuide
{
    /** Section key => public heading; {area} is replaced with the area name. */
    public const SECTIONS = [
        'intro' => 'Living in {area}',
        'getting_around' => 'Getting around',
        'water_power' => 'Water and power',
        'shops_schools' => 'Shops and schools',
        'rent_notes' => 'What rent looks like',
    ];

    /** Published with this many words, a guide earns indexing on its own. */
    public const MIN_WORDS = 150;

    /** @param array<string, ?string> $sections */
    public function __construct(
        public readonly int $revisionId,
        public readonly int $areaId,
        public readonly array $sections,
        public readonly ?string $metaDescription,
        public readonly int $wordCount,
        public readonly DateTimeImmutable $createdAt,
        public readonly ?string $authorName = null,
    ) {
    }

    public function section(string $key): ?string
    {
        return $this->sections[$key] ?? null;
    }

    /** @return list<array{key: string, heading: string, html: string}> Non-empty sections, escaped. */
    public function rendered(string $areaName): array
    {
        $out = [];
        foreach (self::SECTIONS as $key => $heading) {
            $text = $this->sections[$key] ?? null;
            if ($text !== null && $text !== '') {
                $out[] = ['key' => $key, 'heading' => str_replace('{area}', $areaName, $heading), 'html' => GuideText::toHtml($text)];
            }
        }

        return $out;
    }

    /**
     * Same words in every section and the meta description.
     *
     * @param array<string, ?string> $sections
     */
    public function sameAs(array $sections, ?string $meta): bool
    {
        foreach (array_keys(self::SECTIONS) as $key) {
            if (($this->sections[$key] ?? null) !== ($sections[$key] ?? null)) {
                return false;
            }
        }

        return $this->metaDescription === $meta;
    }

    /**
     * @param array<string, ?string> $sections
     * @return list<string> Keys that differ.
     */
    public function changedSections(array $sections, ?string $meta): array
    {
        $changed = [];
        foreach (array_keys(self::SECTIONS) as $key) {
            if (($this->sections[$key] ?? null) !== ($sections[$key] ?? null)) {
                $changed[] = $key;
            }
        }
        if ($this->metaDescription !== $meta) {
            $changed[] = 'meta_description';
        }

        return $changed;
    }

    /** Index rule (S3): a published guide of MIN_WORDS, or enough live listings. */
    public static function indexable(?self $published, int $liveCount, int $minLive): bool
    {
        return ($published !== null && $published->wordCount >= self::MIN_WORDS) || $liveCount >= $minLive;
    }
}
