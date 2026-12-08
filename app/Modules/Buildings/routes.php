<?php

declare(strict_types=1);

use App\Core\Container;
use App\Core\Router;

return static function (Router $r, Container $c): void {
    // Caretaker building pages (design §11). Ownership is enforced in the service.
    $r->get('/my/buildings', 'controller.buildings@index', ['auth']);
    $r->get('/my/buildings/new', 'controller.buildings@createForm', ['auth']);
    $r->post('/my/buildings', 'controller.buildings@create', ['auth', 'rate:my.write']);
    $r->get('/my/buildings/{id:[0-9A-Za-z]{26}}/edit', 'controller.buildings@editForm', ['auth']);
    $r->post('/my/buildings/{id:[0-9A-Za-z]{26}}', 'controller.buildings@update', ['auth', 'rate:my.write']);
};
