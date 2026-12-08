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
    $r->post('/login/resend', 'controller.login@resend', ['rate:login.send']);
    $r->get('/login/totp', 'controller.login@totpForm');
    $r->post('/login/totp', 'controller.login@totp', ['rate:login.verify']);
    // Office staff: the one-time link `staff:create` / `staff:reset` prints. Nothing here creates an account.
    $r->get('/staff/setup/{token:[A-Za-z0-9_-]{43}}', 'controller.login@setupForm', ['rate:login.setup']);
    $r->post('/staff/setup/{token:[A-Za-z0-9_-]{43}}', 'controller.login@setup', ['rate:login.setup']);
    $r->post('/logout', 'controller.login@logout');

    // Office staff: change sign-in email + password (needs a fresh authenticator code).
    $r->get('/account/security', 'controller.security@form', ['auth']);
    $r->post('/account/security', 'controller.security@save', ['auth', 'rate:account.security']);
};
