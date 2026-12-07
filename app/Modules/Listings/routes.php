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
    $r->post('/l/{id:[0-9A-Za-z]{26}}/reveal', 'controller.listings@reveal', ['rate:reveal']);
    $r->post('/l/{id:[0-9A-Za-z]{26}}/report', 'controller.listings@report', ['rate:report']);
    $r->get('/api/listings', 'controller.listings@api', ['rate:map.api']);

    // Caretaker posting (design §11). Building ownership is enforced in the service.
    $r->get('/my/listings', 'controller.my_listings@index', ['auth']);
    $r->get('/my/listings/new', 'controller.my_listings@createForm', ['auth']);
    $r->post('/my/listings', 'controller.my_listings@store', ['auth', 'rate:listing.new']);
};
