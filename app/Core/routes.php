<?php

declare(strict_types=1);

use App\Core\Container;
use App\Core\Router;

// Core routes. Enabled modules add their own via app/Modules/{Module}/routes.php.
// Handlers are 'service.id@method'; services come from config/services.php.
return static function (Router $r, Container $c): void {
    $r->get('/health', 'controller.system@health');

    // Africa's Talking callbacks: IP allow-list + secret, no CSRF (skipped for /hooks/).
    $r->post('/hooks/sms/inbound', 'controller.sms_webhook@inbound', ['rate:hooks']);
    $r->post('/hooks/sms/delivery', 'controller.sms_webhook@delivery', ['rate:hooks']);

    // Photo uploads (design §7). Accounts (M9) adds the auth middleware to these routes.
    $r->post('/uploads/sign', 'controller.uploads@sign', ['rate:upload']);
    $r->post('/uploads/complete', 'controller.uploads@complete', ['rate:upload.step']);
    $r->post('/uploads/{id:[0-9A-Za-z]{26}}/file', 'controller.uploads@file', ['rate:upload.step']);
    $r->get('/uploads/{id:[0-9A-Za-z]{26}}', 'controller.uploads@show', ['rate:upload.step']);

    // Processed photos for the local and MySQL drivers.
    $r->get('/files/{key:.+}', 'controller.files@show');

    // Development aids; never registered in production.
    if ($c->get('config')->string('app.env') !== 'production') {
        $r->get('/dev/upload', 'controller.system@devUpload');
    }

    // Placeholder home. The Listings module takes over `/` in M11.
    $r->get('/', 'controller.system@home');
};
