<?php

declare(strict_types=1);

namespace App\Modules\Seo;

/**
 * One Seo object per page (design §15): controllers set it, base.twig renders it in
 * <head>. The defaults are safe — noindex until a controller opts in — so forgetting
 * to set one can only hide a page, never leak a private one into the index.
 */
final class Seo
{
    /**
     * @param list<array{name: string, url: ?string}> $breadcrumbs Rendered as a trail and BreadcrumbList JSON-LD.
     * @param list<string> $jsonLd Pre-encoded JSON-LD blocks (use Seo::encodeLd).
     */
    public function __construct(
        public readonly string $title,
        public readonly string $description,
        public readonly string $canonical,
        public readonly string $robots = 'noindex',
        public readonly ?string $ogImage = null,
        public readonly array $breadcrumbs = [],
        public readonly array $jsonLd = [],
    ) {
    }

    public static function home(string $canonical, string $title, string $description): self
    {
        return new self($title, $description, $canonical, 'index, follow');
    }

    /** JSON-LD with every tag/amp escaped, so user text cannot close the script tag. */
    /** @param array<string, mixed> $data */
    public static function encodeLd(array $data): string
    {
        return json_encode(
            $data,
            JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    /** BreadcrumbList for every page that carries crumbs (design §15). */
    /** @param list<array{name: string, url: ?string}> $breadcrumbs */
    public static function breadcrumbLd(array $breadcrumbs, string $baseUrl): string
    {
        $items = [];
        foreach ($breadcrumbs as $i => $crumb) {
            $item = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $crumb['name']];
            if ($crumb['url'] !== null) {
                $item['item'] = $baseUrl . $crumb['url'];
            }
            $items[] = $item;
        }

        return self::encodeLd(['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $items]);
    }

    public function withLd(string $jsonLd): self
    {
        return new self($this->title, $this->description, $this->canonical, $this->robots, $this->ogImage, $this->breadcrumbs, [...$this->jsonLd, $jsonLd]);
    }

    public function noindex(): self
    {
        return new self($this->title, $this->description, $this->canonical, 'noindex, follow', $this->ogImage, $this->breadcrumbs, $this->jsonLd);
    }
}
