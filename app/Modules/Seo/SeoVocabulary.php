<?php

declare(strict_types=1);

namespace App\Modules\Seo;

use App\Shared\Lookups\LookupService;
use App\Shared\Lookups\LookupTable;
use InvalidArgumentException;

/**
 * config/seo.php joined with the category and kind lookups. Slugs come only from here
 * and from areas.slug, never from user input. problems() lists every mismatch so a
 * new category cannot ship without a URL.
 */
final class SeoVocabulary
{
    /** @param array<string, mixed> $config The 'seo' config section. */
    public function __construct(
        private readonly array $config,
        private readonly LookupService $lookups,
    ) {
    }

    /** A single category, e.g. type('bedsitter'). */
    public function type(string $categoryCode): SeoType
    {
        $entry = $this->entry('types', $categoryCode);
        $category = $this->lookups->row(LookupTable::PROPERTY_CATEGORIES, $categoryCode);
        $kind = $this->lookups->code(LookupTable::PROPERTY_KINDS, (int) $category->extra('kind_id'));

        return $this->build($categoryCode, false, $kind, $entry);
    }

    /** A whole kind, e.g. group('house') for /houses-for-rent-in-…. */
    public function group(string $kindCode): SeoType
    {
        return $this->build($kindCode, true, $kindCode, $this->entry('groups', $kindCode));
    }

    /** @return list<SeoType> Active categories, then groups. */
    public function all(): array
    {
        $types = [];
        foreach ($this->lookups->rows(LookupTable::PROPERTY_CATEGORIES) as $row) {
            if (isset($this->section('types')[$row->code])) {
                $types[] = $this->type($row->code);
            }
        }
        foreach ($this->lookups->rows(LookupTable::PROPERTY_KINDS) as $row) {
            if (isset($this->section('groups')[$row->code])) {
                $types[] = $this->group($row->code);
            }
        }

        return $types;
    }

    /** @return list<string> Empty when config and lookups agree. */
    public function problems(): array
    {
        $problems = [];
        $types = $this->section('types');
        $groups = $this->section('groups');
        $wording = $this->section('wording');

        foreach ($this->lookups->rows(LookupTable::PROPERTY_CATEGORIES) as $row) {
            if (!isset($types[$row->code])) {
                $problems[] = "Category '{$row->code}' has no seo.types entry.";
            }
        }
        foreach ($this->lookups->rows(LookupTable::PROPERTY_KINDS) as $row) {
            if (!isset($wording[$row->code])) {
                $problems[] = "Kind '{$row->code}' has no seo.wording entry.";
            }
            if (!isset($groups[$row->code])) {
                $problems[] = "Kind '{$row->code}' has no seo.groups entry.";
            }
        }
        foreach (array_keys($types) as $code) {
            if ($this->lookups->find(LookupTable::PROPERTY_CATEGORIES, (string) $code) === null) {
                $problems[] = "seo.types '{$code}' is not a property category.";
            }
        }

        $seen = [];
        foreach (['types' => $types, 'groups' => $groups] as $section => $entries) {
            foreach ($entries as $code => $entry) {
                $slug = is_array($entry) ? ($entry['slug'] ?? null) : null;
                foreach (['slug', 'singular', 'plural'] as $field) {
                    if (!is_array($entry) || !is_string($entry[$field] ?? null) || $entry[$field] === '') {
                        $problems[] = "seo.{$section}.{$code} needs a '{$field}'.";
                    }
                }
                if (!is_string($slug)) {
                    continue;
                }
                if (!Slug::isValid($slug)) {
                    $problems[] = "seo.{$section}.{$code} slug '{$slug}' is not a valid slug.";
                }
                if (isset($seen[$slug])) {
                    $problems[] = "Slug '{$slug}' is used by both {$seen[$slug]} and seo.{$section}.{$code}.";
                }
                $seen[$slug] = "seo.{$section}.{$code}";
            }
        }

        $wordingSlugs = [];
        foreach ($wording as $kind => $entry) {
            $slug = is_array($entry) ? ($entry['slug'] ?? null) : null;
            if (!is_string($slug) || !Slug::isValid($slug) || !is_string($entry['text'] ?? null)) {
                $problems[] = "seo.wording.{$kind} needs a valid 'slug' and a 'text'.";
                continue;
            }
            $wordingSlugs[] = $slug;
            // "-for-rent-in-" must not appear inside a type slug, or URL parsing becomes ambiguous.
            foreach (array_keys($seen) as $typeSlug) {
                if (str_contains('-' . $typeSlug . '-', '-' . $slug . '-')) {
                    $problems[] = "Slug '{$typeSlug}' contains the wording '{$slug}'.";
                }
            }
        }
        if (count($wordingSlugs) !== count(array_unique($wordingSlugs))) {
            $problems[] = 'Two kinds share one seo.wording slug.';
        }

        return $problems;
    }

    /** @return array<string, string> */
    private function entry(string $section, string $code): array
    {
        $entry = $this->section($section)[$code] ?? null;
        if (!is_array($entry)) {
            throw new InvalidArgumentException("No seo.{$section} entry for '{$code}'.");
        }

        return array_map('strval', $entry);
    }

    /** @param array<string, string> $entry */
    private function build(string $code, bool $isGroup, string $kind, array $entry): SeoType
    {
        $wording = $this->section('wording')[$kind] ?? null;
        if (!is_array($wording)) {
            throw new InvalidArgumentException("No seo.wording entry for kind '{$kind}'.");
        }

        return new SeoType(
            $code,
            $isGroup,
            $kind,
            $entry['slug'],
            $entry['singular'],
            $entry['plural'],
            (string) $wording['slug'],
            (string) $wording['text'],
        );
    }

    /** @return array<array-key, mixed> */
    private function section(string $name): array
    {
        $section = $this->config[$name] ?? [];

        return is_array($section) ? $section : [];
    }
}
