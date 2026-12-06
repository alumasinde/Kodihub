<?php

declare(strict_types=1);

use App\Core\Http\Request;
use App\Core\Kernel;

// Built-in dev server: serve real files (assets), route everything else.
if (PHP_SAPI === 'cli-server') {
    $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    if (is_string($path) && $path !== '/' && is_file(__DIR__ . $path)) {
        return false;
    }
}

require dirname(__DIR__) . '/vendor/autoload.php';

$kernel = new Kernel(dirname(__DIR__));
$kernel->boot();
$kernel->handle(Request::fromGlobals())->send();
