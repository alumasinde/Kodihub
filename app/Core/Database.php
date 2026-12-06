<?php

declare(strict_types=1);

namespace App\Core;

use PDO;

final class Database
{
    /** @param array<string, mixed> $config The 'database' config section. */
    public static function connect(array $config): PDO
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            (string) ($config['host'] ?? '127.0.0.1'),
            (int) ($config['port'] ?? 3306),
            (string) ($config['name'] ?? 'kodihub'),
        );

        return new PDO(
            $dsn,
            (string) ($config['user'] ?? 'app'),
            (string) ($config['password'] ?? ''),
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET SESSION sql_mode = 'STRICT_ALL_TABLES', time_zone = '+00:00'",
            ],
        );
    }
}
