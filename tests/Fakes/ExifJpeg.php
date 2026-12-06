<?php

declare(strict_types=1);

namespace App\Tests\Fakes;

/**
 * Builds JPEGs with a real EXIF block (GPS, capture time, orientation), because GD cannot
 * write EXIF. Little-endian TIFF: IFD0 -> Exif IFD (DateTimeOriginal) and GPS IFD.
 */
final class ExifJpeg
{
    /**
     * @param positive-int $width
     * @param positive-int $height
     * @param array{lat: float, lng: float}|null $gps
     * @param string|null $takenAt 'Y:m:d H:i:s', camera local time
     */
    public static function make(int $width = 400, int $height = 300, ?array $gps = null, ?string $takenAt = null, int $orientation = 1): string
    {
        $image = imagecreatetruecolor($width, $height);
        // A gradient with a block, so the perceptual hash has something to see.
        for ($x = 0; $x < $width; $x++) {
            imageline($image, $x, 0, $x, $height, (int) imagecolorallocate($image, max(0, min(255, intdiv(255 * $x, $width))), 120, 200));
        }
        imagefilledrectangle($image, intdiv($width, 4), intdiv($height, 4), intdiv($width, 2), intdiv($height, 2), (int) imagecolorallocate($image, 250, 250, 20));

        ob_start();
        imagejpeg($image, null, 90);
        $jpeg = (string) ob_get_clean();
        imagedestroy($image);

        $tiff = self::tiff($gps, $takenAt ?? '2026:12:01 10:30:00', $orientation);
        $app1 = "\xFF\xE1" . pack('n', 2 + 6 + strlen($tiff)) . "Exif\x00\x00" . $tiff;

        // Right after SOI (FFD8).
        return substr($jpeg, 0, 2) . $app1 . substr($jpeg, 2);
    }

    /** @param array{lat: float, lng: float}|null $gps */
    private static function tiff(?array $gps, string $takenAt, int $orientation): string
    {
        $entry = static fn (int $tag, int $type, int $count, string $value): string
            => pack('vvV', $tag, $type, $count) . str_pad($value, 4, "\x00");

        // Offsets from the TIFF header start.
        $ifd0 = 8;
        $ifd0Size = 2 + 3 * 12 + 4;          // 3 entries
        $exifIfd = $ifd0 + $ifd0Size;        // 50
        $exifSize = 2 + 12 + 4;              // 1 entry
        $dateAt = $exifIfd + $exifSize;      // 68
        $gpsIfd = $dateAt + 20;              // 88
        $gpsSize = 2 + 4 * 12 + 4;           // 4 entries
        $latAt = $gpsIfd + $gpsSize;         // 142
        $lngAt = $latAt + 24;                // 166

        $out = "II\x2A\x00" . pack('V', $ifd0);
        $out .= pack('v', 3)
            . $entry(0x0112, 3, 1, pack('v', $orientation))
            . $entry(0x8769, 4, 1, pack('V', $exifIfd))
            . $entry(0x8825, 4, 1, pack('V', $gpsIfd))
            . pack('V', 0);
        $out .= pack('v', 1) . $entry(0x9003, 2, 20, pack('V', $dateAt)) . pack('V', 0);
        $out .= str_pad(substr($takenAt, 0, 19), 19, ' ') . "\x00";

        $lat = $gps['lat'] ?? 0.0;
        $lng = $gps['lng'] ?? 0.0;
        $out .= pack('v', 4)
            . $entry(0x0001, 2, 2, ($lat < 0 ? 'S' : 'N') . "\x00")
            . $entry(0x0002, 5, 3, pack('V', $latAt))
            . $entry(0x0003, 2, 2, ($lng < 0 ? 'W' : 'E') . "\x00")
            . $entry(0x0004, 5, 3, pack('V', $lngAt))
            . pack('V', 0);
        $out .= self::dms(abs($lat)) . self::dms(abs($lng));

        return $out;
    }

    /** Degrees as three RATIONALs: d/1, m/1, s*100/100. */
    private static function dms(float $value): string
    {
        $d = (int) floor($value);
        $m = (int) floor(($value - $d) * 60);
        $s = (int) round((($value - $d) * 60 - $m) * 60 * 100);

        return pack('VVVVVV', $d, 1, $m, 1, $s, 100);
    }
}
