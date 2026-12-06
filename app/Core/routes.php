<?php

declare(strict_types=1);

use App\Core\Container;
use App\Core\Router;

// Core routes. Enabled modules add their own via app/Modules/{Module}/routes.php.
// Handlers are 'service.id@method'; services come from config/services.php.
return static function (Router $r, Container $c): void {
    $r->get('/health', 'controller.system@health');

    // Placeholder home. The Listings module takes over `/` in M11.
    $r->get('/', 'controller.system@home');
};
