<?php

declare(strict_types=1);

use App\Core\Container;
use App\Core\Router;

return static function (Router $r, Container $c): void {
    // Renter report (design §10 flow C): CSRF + 5/day per visitor, 1 per listing in the DB.
    $r->post('/l/{id:[0-9A-Za-z]{26}}/report', 'controller.reports@store', ['rate:report']);
};
