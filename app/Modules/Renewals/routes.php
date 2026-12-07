<?php

declare(strict_types=1);

use App\Core\Container;
use App\Core\Router;

return static function (Router $r, Container $c): void {
    // Renewal link from the day-6 SMS (design §10 flow B). GET is read-only.
    $r->get('/r/{token:[A-Za-z0-9_-]{43}}', 'controller.renewals@show', ['rate:renewal.view']);
    $r->post('/r/{token:[A-Za-z0-9_-]{43}}', 'controller.renewals@answer', ['rate:renewal.answer']);
};
