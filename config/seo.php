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
];
