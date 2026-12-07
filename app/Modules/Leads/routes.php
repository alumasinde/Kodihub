<?php

declare(strict_types=1);

use App\Core\Container;
use App\Core\Router;

return static function (Router $r, Container $c): void {
    // Phone reveal (design §8): CSRF + rate:reveal (per visitor and per IP).
    $r->post('/l/{id:[0-9A-Za-z]{26}}/reveal', 'controller.leads@reveal', ['rate:reveal']);
};
