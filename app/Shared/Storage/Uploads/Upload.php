<?php

declare(strict_types=1);

namespace App\Shared\Storage\Uploads;

use DateTimeImmutable;

/** One upload_sessions row. */
final class Upload
{
    public function __construct(
        public readonly int $id,
        public readonly string $publicId,
        public readonly ?int $userId,
        public readonly ?string $sessionHash,
        public readonly string $incomingKey,
        public readonly string $driver,
        public readonly string $status,
        public readonly DateTimeImmutable $expiresAt,
        public readonly ?string $resultKey = null,
        public readonly ?string $thumbKey = null,
        public readonly ?int $width = null,
        public readonly ?int $height = null,
        public readonly ?int $bytes = null,
        public readonly ?string $phash = null,
        public readonly ?float $gpsLat = null,
        public readonly ?float $gpsLng = null,
        public readonly ?string $failedReason = null,
        public readonly ?int $declaredBytes = null,
        public readonly ?string $declaredMime = null,
    ) {
    }
}
