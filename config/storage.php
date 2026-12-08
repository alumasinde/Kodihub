<?php

declare(strict_types=1);

use App\Core\Env;

return [
    'driver' => Env::string('STORAGE_DRIVER', 'local'), // r2 | mysql | local
    'local' => [
        'path' => dirname(__DIR__) . '/var/storage',
    ],
    // Cloudflare R2 (design §7): processed photos in `bucket` (public via public_url),
    // unchecked uploads in `incoming_bucket` (private, lifecycle-deleted after a day).
    'r2' => [
        'account_id' => Env::string('R2_ACCOUNT_ID', ''),
        'access_key_id' => Env::string('R2_ACCESS_KEY_ID', ''),
        'secret_access_key' => Env::string('R2_SECRET_ACCESS_KEY', ''),
        'bucket' => Env::string('R2_BUCKET', ''),
        'incoming_bucket' => Env::string('R2_INCOMING_BUCKET', ''),
        'public_url' => Env::string('R2_PUBLIC_URL', ''),
        'timeout' => 60, // seconds for one object request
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
    ],
];
