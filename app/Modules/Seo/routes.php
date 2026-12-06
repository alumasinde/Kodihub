<?php

declare(strict_types=1);

use App\Core\Container;
use App\Core\Router;

return static function (Router $r, Container $c): void {
    // Static public pages the header links to.
    $r->get('/about', 'controller.seo@about', ['rate:public.read']);
    $r->get('/contact', 'controller.seo@contact', ['rate:public.read']);
    $r->get('/list-your-property', 'controller.seo@listYourProperty', ['rate:public.read']);
    $r->get('/properties', 'controller.seo@properties', ['rate:public.read']);

    // SEO pages (design §15). The catch-all MUST stay last in this file: FastRoute
    // serves static routes first, but keeping it last makes the intent obvious.
    $r->get('/areas/{slug:[a-z0-9-]+}', 'controller.seo@areaGuide', ['rate:public.read']);
    $r->get('/robots.txt', 'controller.seo@robotsTxt', ['rate:public.read']);
    $r->get('/sitemap.xml', 'controller.seo@sitemapXml', ['rate:public.read']);
    $r->get('/{page:[a-z0-9-]+}', 'controller.seo@landing', ['rate:public.read']);
};
