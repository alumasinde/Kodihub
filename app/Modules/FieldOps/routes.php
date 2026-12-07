<?php

declare(strict_types=1);

use App\Core\Container;
use App\Core\Router;

return static function (Router $r, Container $c): void {
    // Field team (design §11). Staff already passed login code + TOTP; the
    // building.manage permission limits this to field agents and admins.
    $r->get('/field', 'controller.fieldops@index', ['auth', 'perm:building.manage']);
    $r->get('/field/onboard', 'controller.fieldops@onboardForm', ['auth', 'perm:building.manage']);
    $r->post('/field/onboard', 'controller.fieldops@onboard', ['auth', 'perm:building.manage', 'rate:listing.new']);
};
