<?php

declare(strict_types=1);

use App\Core\Env;

return [
    'driver' => Env::string('STORAGE_DRIVER', 'local'), // s3 | mysql | local
    'local' => [
        'path' => dirname(__DIR__) . '/var/storage',
    ],
    's3' => [
        'bucket' => Env::string('S3_BUCKET', ''),
        'region' => Env::string('S3_REGION', 'af-south-1'),
        'key' => Env::string('S3_KEY', ''),
        'secret' => Env::string('S3_SECRET', ''),
        'cdn_url' => Env::string('S3_CDN_URL', ''),
    ],
    'upload' => [
        'max_bytes' => 8 * 1024 * 1024,
        'mimes' => ['image/jpeg', 'image/png', 'image/webp'],
        'max_megapixels' => 40,
        'ttl' => 300,            // seconds a signed upload stays open
        'max_open' => 20,        // unattached photos per owner per day
        'max_side' => 1280,      // WebP output, longer side
        'thumb_side' => 320,
        'webp_quality' => 80,
        'unattached_days' => 2,  // uploads:prune removes processed photos never added to a listing
        // Until Accounts (M9): let a browser session upload without signing in. Never in production.
        'allow_anonymous' => Env::bool('UPLOADS_ALLOW_ANONYMOUS', false),
    ],
];
