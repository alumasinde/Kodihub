<?php

declare(strict_types=1);

namespace App\Shared\Storage\Image;

use DateTimeImmutable;

/** The few EXIF facts we keep. Everything else in EXIF is discarded with the original file. */
final class ExifData
{
    public function __construct(
        public readonly ?float $lat = null,
        public readonly ?float $lng = null,
        public readonly ?DateTimeImmutable $takenAt = null,
        public readonly int $orientation = 1,
    ) {
    }
}
