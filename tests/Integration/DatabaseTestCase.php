<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Core\Database;
use App\Core\Env;
use Dotenv\Dotenv;
use PDO;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Runs against the real database from .env (CI: the matrix MySQL/MariaDB) as the app user.
 * Expects `migrate` and `seed` to have run. Skips when no database is reachable.
 */
abstract class DatabaseTestCase extends TestCase
{
    private static ?PDO $db = null;

    protected function db(): PDO
    {
        return self::$db ??= $this->connect();
    }

    /** A separate connection, e.g. a second worker. */
    protected function connect(): PDO
    {
        Dotenv::createImmutable(dirname(__DIR__, 2))->safeLoad();

        try {
            $db = Database::connect([
                'host' => Env::string('DB_HOST', '127.0.0.1'),
                'port' => Env::int('DB_PORT', 3306),
                'name' => Env::string('DB_NAME', 'kodihub'),
                'user' => Env::string('DB_USER', 'app'),
                'password' => Env::string('DB_PASSWORD', ''),
            ]);
            $db->query('SELECT 1 FROM property_kinds LIMIT 1');
        } catch (Throwable $e) {
            self::markTestSkipped('No migrated database: ' . $e->getMessage());
        }

        return $db;
    }
}
