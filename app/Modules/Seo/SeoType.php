<?php

declare(strict_types=1);

namespace App\Modules\Seo;

/** One property type as search pages name it: a single category or a whole kind (group). */
final class SeoType
{
    public function __construct(
        public readonly string $code,
        public readonly bool $isGroup,
        public readonly string $kind,
        public readonly string $slug,
        public readonly string $singular,
        public readonly string $plural,
        public readonly string $wordingSlug,
        public readonly string $wordingText,
    ) {
    }

    /** "/bedsitters-for-rent-in-ruaka". */
    public function path(Area $area): string
    {
        return '/' . $this->slug . '-' . $this->wordingSlug . '-in-' . $area->slug;
    }

    /** "Bedsitters for rent in Ruaka". */
    public function heading(Area $area): string
    {
        return $this->plural . ' ' . $this->wordingText . ' in ' . $area->name;
    }
}
