<?php

declare(strict_types=1);

namespace App\Shared\Support\Geo;

use InvalidArgumentException;
use PDO;

/**
 * SQL fragments for SRID 4326 points that work the same on MySQL 8 and MariaDB.
 *
 * The two engines disagree on axis order: MySQL reads 4326 WKT as "lat lng" unless told
 * 'axis-order=long-lat', and MariaDB always reads "lng lat" and rejects that option.
 * Repositories build spatial SQL only through this class, so a pin is never flipped.
 * Values are always bound as parameters; only code-defined column names are inlined.
 */
final class SpatialSql
{
    public const MYSQL = 'mysql';
    public const MARIADB = 'mariadb';
    public const SRID = 4326;

    private function __construct(private readonly string $dialect)
    {
    }

    /** Reads the server version from the connection handshake: no extra query. */
    public static function detect(PDO $db): self
    {
        $version = $db->getAttribute(PDO::ATTR_SERVER_VERSION);

        return self::for(is_string($version) && stripos($version, 'mariadb') !== false ? self::MARIADB : self::MYSQL);
    }

    public static function for(string $dialect): self
    {
        if ($dialect !== self::MYSQL && $dialect !== self::MARIADB) {
            throw new InvalidArgumentException("Unknown SQL dialect '{$dialect}'.");
        }

        return new self($dialect);
    }

    public function dialect(): string
    {
        return $this->dialect;
    }

    /** WKT for a bound parameter, always "lng lat" (the geometryFromText() call fixes the engine side). */
    public function pointWkt(GeoPoint $p): string
    {
        return sprintf('POINT(%.7F %.7F)', $p->lng, $p->lat);
    }

    /** Closed polygon WKT for MBRContains/MBRIntersects. */
    public function boxWkt(BoundingBox $b): string
    {
        return sprintf(
            'POLYGON((%1$.7F %2$.7F, %3$.7F %2$.7F, %3$.7F %4$.7F, %1$.7F %4$.7F, %1$.7F %2$.7F))',
            $b->west,
            $b->south,
            $b->east,
            $b->north,
        );
    }

    /** Geometry from a bound WKT parameter, e.g. geometryFromText(':location'). */
    public function geometryFromText(string $placeholder): string
    {
        $this->assertPlaceholder($placeholder);

        return $this->dialect === self::MYSQL
            ? "ST_GeomFromText({$placeholder}, " . self::SRID . ", 'axis-order=long-lat')"
            : "ST_GeomFromText({$placeholder}, " . self::SRID . ')';
    }

    /** Latitude of a POINT column, e.g. in a SELECT list. */
    public function latitude(string $column): string
    {
        $this->assertColumn($column);

        return $this->dialect === self::MYSQL ? "ST_Latitude({$column})" : "ST_Y({$column})";
    }

    public function longitude(string $column): string
    {
        $this->assertColumn($column);

        return $this->dialect === self::MYSQL ? "ST_Longitude({$column})" : "ST_X({$column})";
    }

    /** "Inside this map box" condition that can use the SPATIAL INDEX on $column. */
    public function within(string $column, string $boxPlaceholder): string
    {
        $this->assertColumn($column);

        return "MBRContains({$this->geometryFromText($boxPlaceholder)}, {$column})";
    }

    /**
     * Index hint for the table alias carrying the spatial column in a joined
     * query. MariaDB's r-tree scan runs under an internal READ-UNCOMMITTED
     * transaction; combined with buffered rowid access (rowid filter, join
     * buffer) on the other tables it aborts the whole statement with error
     * 1207 "Update locks cannot be acquired during a READ UNCOMMITTED
     * transaction" (MDEV-26123, unfixed). On MariaDB the join must not pick
     * the spatial index — the eq_ref PK probe with the MBRContains filter is
     * the safe plan. MySQL 8 has no such quirk, so the hint stays off.
     */
    public function spatialIndexHint(): string
    {
        return $this->dialect === self::MARIADB ? ' IGNORE INDEX (sp_location)' : '';
    }

    /** Column attribute for migrations: MySQL needs SRID set to use the spatial index. */
    public function columnSrid(): string
    {
        return $this->dialect === self::MYSQL ? 'SRID ' . self::SRID : 'REF_SYSTEM_ID=' . self::SRID;
    }

    private function assertColumn(string $column): void
    {
        if (preg_match('/^[a-z_][a-z0-9_]*(\.[a-z_][a-z0-9_]*)?$/', $column) !== 1) {
            throw new InvalidArgumentException("Unsafe column name '{$column}'.");
        }
    }

    private function assertPlaceholder(string $placeholder): void
    {
        if (preg_match('/^(\?|:[a-z_][a-z0-9_]*)$/', $placeholder) !== 1) {
            throw new InvalidArgumentException("Unsafe placeholder '{$placeholder}'.");
        }
    }
}
