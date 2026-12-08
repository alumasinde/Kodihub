<?php

declare(strict_types=1);

use App\Core\Container;
use App\Core\Router;

return static function (Router $r, Container $c): void {
    // "Tell me when" (design §16). The form is prefilled from the page that links to it.
    $r->get('/alerts/new', 'controller.alerts@form', ['rate:public.read']);
    $r->post('/alerts', 'controller.alerts@subscribe', ['rate:alert.signup']);
    // The manage page: the token in the URL is the credential (no login).
    $r->get('/a/{token:[A-Za-z0-9_-]{43}}', 'controller.alerts@manage', ['rate:alert.manage']);
    $r->post('/a/{token:[A-Za-z0-9_-]{43}}/{alert:[0-9]{1,18}}/{action:pause|resume|extend|stop}', 'controller.alerts@change', ['rate:alert.manage']);
};
