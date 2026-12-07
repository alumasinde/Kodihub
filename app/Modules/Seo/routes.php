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
    $r->get('/near/{slug:[a-z0-9-]+}', 'controller.seo@landmark', ['rate:public.read']);

    // Content back office (S3): editor + admin carry content.manage; staff passed TOTP.
    $read = ['auth', 'perm:content.manage'];
    $write = ['auth', 'perm:content.manage', 'rate:admin.write'];
    $slug = '{slug:[a-z0-9-]{1,80}}';
    $r->get('/admin/areas', 'controller.content@areas', $read);
    $r->get('/admin/areas/' . $slug, 'controller.content@areaForm', $read);
    $r->post('/admin/areas/' . $slug, 'controller.content@areaSave', $write);
    $r->post('/admin/areas/' . $slug . '/unpublish', 'controller.content@areaUnpublish', $write);
    $r->post('/admin/areas/' . $slug . '/restore', 'controller.content@areaRestore', $write);
    $r->get('/admin/landmarks', 'controller.content@landmarks', $read);
    $r->get('/admin/landmarks/new', 'controller.content@landmarkNew', $read);
    $r->post('/admin/landmarks', 'controller.content@landmarkCreate', $write);
    $r->get('/admin/landmarks/' . $slug, 'controller.content@landmarkForm', $read);
    $r->post('/admin/landmarks/' . $slug, 'controller.content@landmarkUpdate', $write);
    $r->post('/admin/landmarks/' . $slug . '/publish', 'controller.content@landmarkPublish', $write);

    $r->get('/robots.txt', 'controller.seo@robotsTxt', ['rate:public.read']);
    $r->get('/sitemap.xml', 'controller.seo@sitemapXml', ['rate:public.read']);
    $r->get('/{page:[a-z0-9-]+}', 'controller.seo@landing', ['rate:public.read']);
};
