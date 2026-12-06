<?php

declare(strict_types=1);

/*
 * SEO vocabulary (design §15). Keys are property_categories / property_kinds codes.
 * URL slugs here are permanent once pages are indexed: change one only with a 301.
 * SeoVocabulary checks this file against the lookup tables, so a new category without
 * an entry fails `php bin/console seo:check` (and its test) instead of rendering a bad URL.
 */
return [
    // One fixed wording per kind; the other wording 301s to it (decision #7).
    'wording' => [
        'house' => ['slug' => 'for-rent', 'text' => 'for rent'],
        'shop' => ['slug' => 'to-let', 'text' => 'to let'],
    ],

    // Single categories: /{slug}-{wording}-in-{area}.
    'types' => [
        'bedsitter' => ['slug' => 'bedsitters', 'singular' => 'Bedsitter', 'plural' => 'Bedsitters'],
        'studio' => ['slug' => 'studio-apartments', 'singular' => 'Studio apartment', 'plural' => 'Studio apartments'],
        '1br' => ['slug' => '1-bedroom-houses', 'singular' => '1 bedroom house', 'plural' => '1 bedroom houses'],
        '2br' => ['slug' => '2-bedroom-houses', 'singular' => '2 bedroom house', 'plural' => '2 bedroom houses'],
        '3br' => ['slug' => '3-bedroom-houses', 'singular' => '3 bedroom house', 'plural' => '3 bedroom houses'],
        'shop' => ['slug' => 'shops', 'singular' => 'Shop', 'plural' => 'Shops'],
        'stall' => ['slug' => 'stalls', 'singular' => 'Stall', 'plural' => 'Stalls'],
        'office' => ['slug' => 'offices', 'singular' => 'Office', 'plural' => 'Offices'],
        'godown' => ['slug' => 'godowns', 'singular' => 'Godown', 'plural' => 'Godowns'],
    ],

    // Groups cover every active category of one kind: /houses-for-rent-in-ruaka.
    'groups' => [
        'house' => ['slug' => 'houses', 'singular' => 'House', 'plural' => 'Houses'],
        'shop' => ['slug' => 'business-premises', 'singular' => 'Business premises', 'plural' => 'Business premises'],
    ],

    // Index gate (decision #8).
    'index' => [
        'min_live' => 3,
        'drop_after_days' => 14,
    ],

    // A taken listing stays up (noindex) this long, then returns 410.
    'taken_grace_days' => 30,

    // Area directory: database/data/areas.json -> `areas:geocode` -> `areas:seed`.
    'areas' => [
        'catalog' => dirname(__DIR__) . '/database/data/areas.json',
        'seed' => dirname(__DIR__) . '/database/seeds/020_areas.sql',
        // Circle used by the "pin outside the area" warning, by OpenStreetMap place type.
        'radius_by_place' => [
            'city' => 8000, 'town' => 4000, 'village' => 1500, 'suburb' => 1800, 'quarter' => 1200,
            'neighbourhood' => 900, 'residential' => 700, 'hamlet' => 600, 'isolated_dwelling' => 400,
            // Ward boundaries are big; 'approximate' = averaged bus stops / addresses; 'manual' = set by hand.
            'ward' => 2500, 'approximate' => 800, 'manual' => 1500,
        ],
        'radius_by_level' => ['town' => 3000, 'estate' => 1200],
        // Estates further than this from their parent area are rejected as wrong matches.
        'max_estate_km' => 20,
        // https://operations.osmfoundation.org/policies/nominatim/: <= 1 request/s, identify the app.
        'nominatim' => [
            'endpoint' => 'https://nominatim.openstreetmap.org/search',
            'user_agent' => 'KodiHub area directory import',
            'delay_ms' => 1100,
        ],
    ],
];
