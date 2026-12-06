<?php

declare(strict_types=1);

use App\Core\Container;
use App\Core\Router;

return static function (Router $r, Container $c): void {
    $r->get('/login', 'controller.login@form');
    $r->post('/login/code', 'controller.login@sendCode', ['rate:login.send']);
    $r->get('/login/verify', 'controller.login@verifyForm');
    $r->post('/login/verify', 'controller.login@verify', ['rate:login.verify']);
    $r->get('/login/totp', 'controller.login@totpForm');
    $r->post('/login/totp', 'controller.login@totp', ['rate:login.verify']);
    $r->post('/logout', 'controller.login@logout');
};
