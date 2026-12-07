<?php

declare(strict_types=1);

use App\Core\Container;
use App\Core\Router;

return static function (Router $r, Container $c): void {
    $r->get('/login', 'controller.login@form');
    $r->post('/login/code', 'controller.login@sendCode', ['rate:login.send']);
    $r->get('/login/password', 'controller.login@passwordForm');
    $r->post('/login/password', 'controller.login@password', ['rate:login.password']);
    $r->get('/login/verify', 'controller.login@verifyForm');
    $r->post('/login/verify', 'controller.login@verify', ['rate:login.verify']);
    $r->get('/login/totp', 'controller.login@totpForm');
    $r->post('/login/totp', 'controller.login@totp', ['rate:login.verify']);
    $r->post('/logout', 'controller.login@logout');

    // Staff: sign-in email + password (needs a fresh authenticator code to change).
    $r->get('/account/security', 'controller.security@form', ['auth']);
    $r->post('/account/security', 'controller.security@save', ['auth', 'rate:account.security']);
};
