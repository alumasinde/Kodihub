<?php

declare(strict_types=1);

namespace App\Modules\Seo;

/**
 * Turns /{type}-{wording}-in-{area} into a type + area (design §15).
 * Every outcome is a Response decision: 'ok', 'redirect' (alias slug or wrong
 * wording), or 'not_found' (unknown type/area is a real 404, never a soft page).
 */
final class SeoPageResolver
{
    public function __construct(
        private readonly SeoVocabulary $vocabulary,
        private readonly AreaRepository $areas,
    ) {
    }

    /**
     * @return array{status: 'ok', type: SeoType, area: Area}
     *              | array{status: 'redirect', url: string}
     *              | array{status: 'not_found'}
     */
    public function resolve(string $page): array
    {
        if (preg_match('/^(.+?)-(for-rent|to-let)-in-(.+)$/', $page, $m) !== 1) {
            return ['status' => 'not_found'];
        }
        [, $typeSlug, $wording, $areaSlug] = $m;

        $type = $this->typeBySlug($typeSlug);
        $resolved = $this->areas->resolveSlug($areaSlug);
        if ($type === null || $resolved === null || !$resolved['area']->isActive) {
            return ['status' => 'not_found'];
        }
        $area = $resolved['area'];

        $canonical = $type->path($area);
        if ($resolved['isAlias'] || $wording !== $type->wordingSlug || '/' . $page !== $canonical) {
            return ['status' => 'redirect', 'url' => $canonical];
        }

        return ['status' => 'ok', 'type' => $type, 'area' => $area];
    }

    private function typeBySlug(string $slug): ?SeoType
    {
        foreach ($this->vocabulary->all() as $type) {
            if ($type->slug === $slug) {
                return $type;
            }
        }

        return null;
    }
}
