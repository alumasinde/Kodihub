<?php

declare(strict_types=1);

namespace App\Shared\Storage\Image;

use DateTimeImmutable;

/** Clean WebP bytes (no metadata) plus what was learned from the original. */
final class ProcessedImage
{
    public function __construct(
        public readonly string $webp,
        public readonly string $thumb,
        public readonly int $width,
        public readonly int $height,
        public readonly string $phash,
        public readonly ExifData $exif,
    ) {
    }

    public function mime(): string
    {
        return 'image/webp';
    }
}
