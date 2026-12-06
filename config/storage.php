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
    ],
];
