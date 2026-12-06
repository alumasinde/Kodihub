<?php

declare(strict_types=1);

use App\Core\Migration;
use App\Shared\Support\Geo\SpatialSql;

/**
 * Marks every POINT column as SRID 4326. Without it MySQL 8 ignores the SPATIAL INDEX
 * and map queries scan the whole table. MariaDB stores it as metadata.
 * MySQL refuses to change the SRID under a spatial index, so the index is rebuilt around it.
 */
return new class implements Migration {
    private const TABLES = ['buildings', 'places'];

    public function up(PDO $db): void
    {
        $this->alter($db, SpatialSql::detect($db)->columnSrid());
    }

    public function down(PDO $db): void
    {
        $this->alter($db, '');
    }

    private function alter(PDO $db, string $srid): void
    {
        $isMysql = SpatialSql::detect($db)->dialect() === SpatialSql::MYSQL;

        foreach (self::TABLES as $table) {
            if ($isMysql) {
                $db->exec("ALTER TABLE {$table} DROP INDEX sp_location");
            }
            // The SRID attribute must sit right after the type on MariaDB.
            $db->exec("ALTER TABLE {$table} MODIFY location POINT {$srid} NOT NULL");
            if ($isMysql) {
                $db->exec("ALTER TABLE {$table} ADD SPATIAL INDEX sp_location (location)");
            }
        }
    }
};
