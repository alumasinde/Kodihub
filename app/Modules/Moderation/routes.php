<?php

declare(strict_types=1);

use App\Core\Container;
use App\Core\Router;

return static function (Router $r, Container $c): void {
    // The probation queue (design §8 anti-fraud #1). Staff already passed login
    // code + TOTP; listing.moderate limits this to moderators and admins.
    $r->get('/moderation', 'controller.moderation@index', ['auth', 'perm:listing.moderate', 'rate:admin.write']);
    $r->post('/moderation/listings/{id:[0-9A-Za-z]{26}}/approve', 'controller.moderation@approve', ['auth', 'perm:listing.moderate', 'rate:admin.write']);
    $r->post('/moderation/listings/{id:[0-9A-Za-z]{26}}/reject', 'controller.moderation@reject', ['auth', 'perm:listing.moderate', 'rate:admin.write']);
};
