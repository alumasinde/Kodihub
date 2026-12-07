<?php

declare(strict_types=1);

/**
 * Dev-only: replaces the generated "DEMO PHOTO" mockups with real photos.
 * Each listing gets 3–4 photos drawn deterministically from var/tmp-photos/.
 * Run: php _seed_photos.php
 */

require __DIR__ . '/vendor/autoload.php';

use App\Shared\Support\PublicId;
use App\Shared\Support\SystemClock;

$envFile = __DIR__ . '/.env';
$env = [];
foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    if (str_contains($line, '=') && !str_starts_with(trim($line), '#')) {
        [$k, $v] = explode('=', $line, 2);
        $env[trim($k)] = trim($v, " \t\"'");
    }
}

$db = new PDO(
    sprintf('mysql:host=%s;port=%s;dbname=%s', $env['DB_HOST'], $env['DB_PORT'], $env['DB_NAME']),
    $env['DB_USER'],
    $env['DB_PASSWORD'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);

$pool = glob(__DIR__ . '/var/tmp-photos/*.webp');
if ($pool === false || count($pool) < 4) {
    fwrite(STDERR, "Need photos in var/tmp-photos/\n");
    exit(1);
}
sort($pool);

$driverId = (int) $db->query("SELECT id FROM storage_drivers WHERE code = 'local'")->fetchColumn();
$storageDir = __DIR__ . '/var/storage/photos';
$ids = new PublicId(new SystemClock());
$now = date('Y-m-d H:i:s');

// Drop every existing photo row + its files.
$keys = $db->query('SELECT storage_key FROM listing_photos')->fetchAll(PDO::FETCH_COLUMN);
foreach ($keys as $key) {
    $file = __DIR__ . '/var/storage/' . $key;
    @unlink($file);
    @unlink(preg_replace('/\.webp$/', '_thumb.webp', $file));
}
$db->exec('DELETE FROM listing_photos');

$listings = $db->query('SELECT id FROM listings WHERE deleted_at IS NULL ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
$insert = $db->prepare(
    'INSERT INTO listing_photos (listing_id, storage_driver_id, storage_key, mime, bytes, width, height, sort_order, created_at)
     VALUES (:listing, :driver, :key, "image/webp", :bytes, 960, 640, :sort, :now)'
);

$made = 0;
foreach ($listings as $i => $listingId) {
    $count = 3 + ($i % 2); // 3 or 4 photos per listing
    for ($s = 0; $s < $count; $s++) {
        $src = $pool[($i + $s) % count($pool)];
        $pid = $ids->generate();
        $key = "photos/$pid.webp";

        // Source bytes may be JPEG or WebP; normalize through GD to real WebP.
        $img = imagecreatefromstring((string) file_get_contents($src));
        imagewebp($img, "$storageDir/$pid.webp", 82);
        $thumb = imagescale($img, 320);
        imagewebp($thumb, "$storageDir/{$pid}_thumb.webp", 80);
        imagedestroy($img);
        imagedestroy($thumb);

        $insert->execute([
            'listing' => $listingId,
            'driver' => $driverId,
            'key' => $key,
            'bytes' => filesize("$storageDir/$pid.webp"),
            'sort' => $s,
            'now' => $now,
        ]);
        $made++;
    }
}

printf("Seeded %d real photos across %d listings.\n", $made, count($listings));
