<?php

declare(strict_types=1);

use App\Core\Container;
use App\Core\Router;

return static function (Router $r, Container $c): void {
    // Public pages and the map API (design §11).
    $r->get('/', 'controller.listings@home');
    $r->get('/map', 'controller.listings@map');
    // auth_optional: owners and moderators may preview a listing still waiting for review.
    $r->get('/l/{id:[0-9A-Za-z]{26}}', 'controller.listings@show', ['auth_optional']);
    $r->get('/l/{id:[0-9A-Za-z]{26}}/{slug:[a-z0-9-]+}', 'controller.listings@show', ['auth_optional']);
    $r->get('/api/listings', 'controller.listings@api', ['rate:map.api']);

    // Caretaker posting (design §11). Building ownership is enforced in the service.
    $r->get('/my/listings', 'controller.my_listings@index', ['auth']);
    $r->get('/my/listings/new', 'controller.my_listings@createForm', ['auth']);
    $r->post('/my/listings', 'controller.my_listings@store', ['auth', 'rate:listing.new']);
    $r->get('/my/listings/{id:[0-9A-Za-z]{26}}/edit', 'controller.my_listings@editForm', ['auth']);
    $r->post('/my/listings/{id:[0-9A-Za-z]{26}}', 'controller.my_listings@update', ['auth', 'rate:my.write']);

    // Caretaker home (design §17). Ownership is checked in the controller (404 for others' units).
    $r->get('/my', 'controller.my_home@index', ['auth']);
    $r->get('/my/leads', 'controller.my_home@leads', ['auth']);
    $r->get('/my/account', 'controller.my_home@account', ['auth']);
    $r->post('/my/account/sign-out-others', 'controller.my_home@signOutOthers', ['auth', 'rate:my.write']);
    $r->post('/my/account/reminders', 'controller.my_home@reminders', ['auth', 'rate:my.write']);
    $r->post('/my/listings/{id:[0-9A-Za-z]{26}}/confirm', 'controller.my_home@confirm', ['auth', 'rate:my.write']);
    $r->post('/my/listings/{id:[0-9A-Za-z]{26}}/taken', 'controller.my_home@taken', ['auth', 'rate:my.write']);
};
