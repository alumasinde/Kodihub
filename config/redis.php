<?php

declare(strict_types=1);

use App\Core\Env;

return [
    'host' => Env::string('REDIS_HOST', '127.0.0.1'),
    'port' => Env::int('REDIS_PORT', 6379),
];
