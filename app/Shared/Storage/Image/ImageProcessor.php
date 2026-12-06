<?php

declare(strict_types=1);

namespace App\Shared\Storage\Image;

use GdImage;
use RuntimeException;

/**
 * Turns an untrusted upload into clean WebP files (design §7):
 * 1. Check size, the real type (from the bytes) and the dimensions from the header,
 *    before decoding: blocks decompression bombs and files that only look like images.
 * 2. Read GPS, capture time and orientation from EXIF.
 * 3. Decode with GD and re-encode to WebP (1280 px and a 320 px thumbnail). Only pixels
 *    survive: EXIF, comments and anything hidden after the image data are gone.
 * 4. Perceptual hash for duplicate detection.
 */
final class ImageProcessor
{
    private const TYPES = [
        IMAGETYPE_JPEG => 'image/jpeg',
        IMAGETYPE_PNG => 'image/png',
        IMAGETYPE_WEBP => 'image/webp',
    ];
    private const MIN_SIDE = 64;

    /** @param list<string> $allowedMimes */
    public function __construct(
        private readonly int $maxBytes = 8 * 1024 * 1024,
        private readonly array $allowedMimes = ['image/jpeg', 'image/png', 'image/webp'],
        private readonly int $maxMegapixels = 40,
        private readonly int $maxSide = 1280,
        private readonly int $thumbSide = 320,
        private readonly int $quality = 80,
        private readonly ExifReader $exif = new ExifReader(),
    ) {
    }

    /** Header-only check, cheap enough to run inside the upload request. */
    public function inspect(string $path): ImageInfo
    {
        $bytes = is_file($path) ? (int) filesize($path) : 0;
        if ($bytes === 0) {
            throw new ImageRejected('The file is empty.');
        }
        if ($bytes > $this->maxBytes) {
            throw new ImageRejected(sprintf('The file is larger than %d MB.', intdiv($this->maxBytes, 1048576)));
        }

        $sniffed = is_readable($path) ? (new \finfo(FILEINFO_MIME_TYPE))->file($path) : false;
        if (!is_string($sniffed) || !in_array($sniffed, $this->allowedMimes, true)) {
            throw new ImageRejected('Only JPEG, PNG and WebP photos are accepted.');
        }

        $size = @getimagesize($path);
        if ($size === false || !isset(self::TYPES[$size[2]]) || self::TYPES[$size[2]] !== $sniffed) {
            throw new ImageRejected('The file is not a readable photo.');
        }

        [$width, $height] = [(int) $size[0], (int) $size[1]];
        if ($width < self::MIN_SIDE || $height < self::MIN_SIDE) {
            throw new ImageRejected('The photo is too small.');
        }
        if ($width * $height > $this->maxMegapixels * 1_000_000) {
            throw new ImageRejected("The photo is over {$this->maxMegapixels} megapixels.");
        }

        return new ImageInfo($sniffed, $width, $height, $bytes);
    }

    public function process(string $path): ProcessedImage
    {
        $info = $this->inspect($path);
        $exif = $this->exif->read($path, $info->mime);

        $this->ensureMemory($info);
        $image = $this->decode($path, $info->mime);
        try {
            $image = self::orient($image, $exif->orientation);

            $full = self::fit($image, $this->maxSide);
            $thumb = self::fit($image, $this->thumbSide);
            $phash = PerceptualHash::dHash($image);

            $processed = new ProcessedImage(
                $this->encode($full),
                $this->encode($thumb),
                imagesx($full),
                imagesy($full),
                $phash,
                $exif,
            );

            if ($full !== $image) {
                imagedestroy($full);
            }
            if ($thumb !== $image) {
                imagedestroy($thumb);
            }

            return $processed;
        } finally {
            imagedestroy($image);
        }
    }

    private function decode(string $path, string $mime): GdImage
    {
        // GD reports corrupt data as warnings; turn them into a rejection, not a 500.
        // By default GD silently decodes a truncated JPEG as a half-grey photo; refuse those too.
        $ignoreJpegWarnings = ini_set('gd.jpeg_ignore_warning', '0');
        set_error_handler(static function (int $severity, string $message): never {
            throw new ImageRejected('The photo data is damaged.');
        });
        try {
            $image = match ($mime) {
                'image/jpeg' => imagecreatefromjpeg($path),
                'image/png' => imagecreatefrompng($path),
                'image/webp' => imagecreatefromwebp($path),
                default => false,
            };
        } finally {
            restore_error_handler();
            if ($ignoreJpegWarnings !== false) {
                ini_set('gd.jpeg_ignore_warning', $ignoreJpegWarnings);
            }
        }

        if (!$image instanceof GdImage) {
            throw new ImageRejected('The photo data is damaged.');
        }
        if (!imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }
        imagealphablending($image, false);
        imagesavealpha($image, true);

        return $image;
    }

    /** EXIF orientation 1–8 applied to the pixels, since the tag itself is stripped. */
    private static function orient(GdImage $image, int $orientation): GdImage
    {
        $rotate = static function (GdImage $img, int $angle): GdImage {
            $rotated = imagerotate($img, $angle, 0);
            if (!$rotated instanceof GdImage) {
                throw new RuntimeException('Rotation failed.');
            }
            imagedestroy($img);

            return $rotated;
        };

        switch ($orientation) {
            case 2: imageflip($image, IMG_FLIP_HORIZONTAL);
                break;
            case 3: $image = $rotate($image, 180);
                break;
            case 4: imageflip($image, IMG_FLIP_VERTICAL);
                break;
            case 5: $image = $rotate($image, -90);
                imageflip($image, IMG_FLIP_HORIZONTAL);
                break;
            case 6: $image = $rotate($image, -90);
                break;
            case 7: $image = $rotate($image, 90);
                imageflip($image, IMG_FLIP_HORIZONTAL);
                break;
            case 8: $image = $rotate($image, 90);
                break;
        }

        return $image;
    }

    /** Scales down so the longer side is at most $side; never scales up. */
    private static function fit(GdImage $image, int $side): GdImage
    {
        [$w, $h] = [imagesx($image), imagesy($image)];
        if (max($w, $h) <= $side) {
            return $image;
        }

        $scale = $side / max($w, $h);
        [$nw, $nh] = [max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale))];

        $out = imagecreatetruecolor($nw, $nh);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagecopyresampled($out, $image, 0, 0, 0, 0, $nw, $nh, $w, $h);

        return $out;
    }

    private function encode(GdImage $image): string
    {
        ob_start();
        $ok = imagewebp($image, null, $this->quality);
        $data = (string) ob_get_clean();
        if (!$ok || $data === '') {
            throw new RuntimeException('WebP encoding failed.');
        }

        return $data;
    }

    /** A 40 MP photo needs ~200 MB decoded. Raise the limit for this process if it is lower. */
    private function ensureMemory(ImageInfo $info): void
    {
        $needed = $info->width * $info->height * 5 + 64 * 1048576 + memory_get_usage();
        $limit = self::bytes((string) ini_get('memory_limit'));
        if ($limit !== -1 && $limit < $needed) {
            ini_set('memory_limit', (string) $needed);
        }
    }

    private static function bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return -1;
        }
        $unit = strtolower(substr($value, -1));
        $number = (int) $value;

        return match ($unit) {
            'g' => $number * 1073741824,
            'm' => $number * 1048576,
            'k' => $number * 1024,
            default => $number,
        };
    }
}
