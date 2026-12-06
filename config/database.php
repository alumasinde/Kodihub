<?php

declare(strict_types=1);

use App\Core\Env;

return [
    'host' => Env::string('DB_HOST', '127.0.0.1'),
    'port' => Env::int('DB_PORT', 3306),
    'name' => Env::string('DB_NAME', 'kodihub'),
    'user' => Env::string('DB_USER', 'app'),
    'password' => Env::string('DB_PASSWORD', ''),
    // DDL rights; used only by `bin/console migrate`.
    'migrator' => [
        'user' => Env::string('DB_MIGRATOR_USER', 'migrator'),
        'password' => Env::string('DB_MIGRATOR_PASSWORD', ''),
    ],
];
