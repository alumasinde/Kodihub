<?php

declare(strict_types=1);

use App\Core\Env;

return [
    'name' => Env::string('APP_NAME', 'KodiHub'),
    'tagline' => Env::string('APP_TAGLINE', 'Verified vacancies. Real move-in costs.'),
    'color' => Env::string('APP_COLOR', '#ea580c'),
    'env' => Env::string('APP_ENV', 'production'),
    'debug' => Env::bool('APP_DEBUG', false),
    'url' => Env::string('APP_URL', 'https://kodihub.co.ke'),
    'key' => Env::string('APP_KEY', ''),
    'launch_area' => Env::string('LAUNCH_AREA', 'Ruaka - Two Rivers - Rosslyn'),
    'map' => [
        'center' => Env::string('MAP_CENTER', '-1.2085,36.7880'),
        'zoom' => Env::int('MAP_ZOOM', 14),
        // Public OSM tiles are for development only; set the MapTiler URL in production (see design decision 6).
        'tile_url' => Env::string('MAP_TILE_URL', 'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png'),
    ],
    'sms' => [
        'sender_id' => Env::string('SMS_SENDER_ID', 'KODIHUB'),
        'keyword' => Env::string('SMS_KEYWORD', 'KODI'),
    ],
    // Shown on /contact and in the header WhatsApp shortcut. Empty = hidden.
    'contact' => [
        'whatsapp' => Env::string('APP_WHATSAPP', ''),
        'email' => Env::string('APP_EMAIL', ''),
    ],
];
