<?php

declare(strict_types=1);

use App\Core\Env;

return [
    // file: one server (local). redis: shared by all servers, so one flush reaches them all (production).
    'cache' => Env::string('LOOKUP_CACHE', 'file'),
    'ttl' => Env::int('LOOKUP_CACHE_TTL', 3600),
    'file' => dirname(__DIR__) . '/var/cache/lookups.json',
];
