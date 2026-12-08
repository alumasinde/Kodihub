<?php

declare(strict_types=1);

namespace App\Shared\Lookups;

use InvalidArgumentException;

/**
 * The lookup tables, and the only table names LookupRepository will put in SQL.
 * Every table has id, code, label, sort_order, is_active; EXTRA lists any additional columns.
 */
final class LookupTable
{
    public const PROPERTY_KINDS = 'property_kinds';
    public const PROPERTY_CATEGORIES = 'property_categories';
    public const LISTING_STATUSES = 'listing_statuses';
    public const WATER_SOURCES = 'water_sources';
    public const POWER_TYPES = 'power_types';
    public const FIBRE_PROVIDERS = 'fibre_providers';
    public const PLACE_TYPES = 'place_types';
    public const LEAD_CHANNELS = 'lead_channels';
    public const NOTIFICATION_CHANNELS = 'notification_channels';
    public const NOTIFICATION_STATUSES = 'notification_statuses';
    public const RENEWAL_CHANNELS = 'renewal_channels';
    public const RENEWAL_ANSWERS = 'renewal_answers';
    public const REPORT_REASONS = 'report_reasons';
    public const STORAGE_DRIVERS = 'storage_drivers';
    public const UPLOAD_STATUSES = 'upload_statuses';
    public const ROLES = 'roles';
    public const PERMISSIONS = 'permissions';
    public const AREA_LEVELS = 'area_levels';
    public const LANDMARK_TYPES = 'landmark_types';
    public const PROVIDER_TEMPLATE_STATUSES = 'provider_template_statuses';

    public const ALL = [
        self::PROPERTY_KINDS,
        self::PROPERTY_CATEGORIES,
        self::LISTING_STATUSES,
        self::WATER_SOURCES,
        self::POWER_TYPES,
        self::FIBRE_PROVIDERS,
        self::PLACE_TYPES,
        self::LEAD_CHANNELS,
        self::NOTIFICATION_CHANNELS,
        self::NOTIFICATION_STATUSES,
        self::RENEWAL_CHANNELS,
        self::RENEWAL_ANSWERS,
        self::REPORT_REASONS,
        self::STORAGE_DRIVERS,
        self::UPLOAD_STATUSES,
        self::ROLES,
        self::PERMISSIONS,
        self::AREA_LEVELS,
        self::LANDMARK_TYPES,
        self::PROVIDER_TEMPLATE_STATUSES,
    ];

    /** Extra integer columns per table (parent links). */
    public const EXTRA = [
        self::PROPERTY_CATEGORIES => ['kind_id'],
    ];

    public static function assertKnown(string $table): void
    {
        if (!in_array($table, self::ALL, true)) {
            throw new InvalidArgumentException("'{$table}' is not a lookup table.");
        }
    }
}
