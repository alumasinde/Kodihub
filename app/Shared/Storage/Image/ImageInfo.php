<?php

declare(strict_types=1);

namespace App\Shared\Storage\Image;

/** What the header says, checked before any pixel is decoded. */
final class ImageInfo
{
    public function __construct(
        public readonly string $mime,
        public readonly int $width,
        public readonly int $height,
        public readonly int $bytes,
    ) {
    }
}
