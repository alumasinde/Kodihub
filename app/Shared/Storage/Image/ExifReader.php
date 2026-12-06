<?php

declare(strict_types=1);

namespace App\Shared\Storage\Image;

use App\Shared\Support\Time;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Reads GPS (for the Field verified badge), capture time and orientation from a JPEG.
 * EXIF is untrusted input: every value is type- and range-checked, and anything odd is dropped.
 */
final class ExifReader
{
    public function read(string $path, string $mime): ExifData
    {
        if ($mime !== 'image/jpeg' || !function_exists('exif_read_data')) {
            return new ExifData();
        }

        $exif = @exif_read_data($path);
        if (!is_array($exif)) {
            return new ExifData();
        }

        [$lat, $lng] = $this->gps($exif);
        $orientation = is_int($exif['Orientation'] ?? null) && $exif['Orientation'] >= 1 && $exif['Orientation'] <= 8
            ? $exif['Orientation'] : 1;

        return new ExifData($lat, $lng, $this->takenAt($exif['DateTimeOriginal'] ?? null), $orientation);
    }

    /**
     * @param array<mixed> $exif
     * @return array{0: float|null, 1: float|null}
     */
    private function gps(array $exif): array
    {
        $lat = self::degrees($exif['GPSLatitude'] ?? null, $exif['GPSLatitudeRef'] ?? null, 'S');
        $lng = self::degrees($exif['GPSLongitude'] ?? null, $exif['GPSLongitudeRef'] ?? null, 'W');

        if ($lat === null || $lng === null || abs($lat) > 90 || abs($lng) > 180 || ($lat === 0.0 && $lng === 0.0)) {
            return [null, null];
        }

        return [round($lat, 7), round($lng, 7)];
    }

    /** ['1/1', '12/1', '3060/100'] + 'S' -> -1.2085 */
    private static function degrees(mixed $parts, mixed $ref, string $negative): ?float
    {
        if (!is_array($parts) || count($parts) !== 3 || !is_string($ref)) {
            return null;
        }

        $values = [];
        foreach (array_values($parts) as $part) {
            $value = self::rational($part);
            if ($value === null || $value < 0) {
                return null;
            }
            $values[] = $value;
        }
        if ($values[1] >= 60 || $values[2] >= 60) {
            return null;
        }

        $degrees = $values[0] + $values[1] / 60 + $values[2] / 3600;

        return strtoupper(trim($ref)) === $negative ? -$degrees : $degrees;
    }

    private static function rational(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (!is_string($value) || preg_match('#^(\d{1,10})/(\d{1,10})$#', $value, $m) !== 1 || (int) $m[2] === 0) {
            return null;
        }

        return (int) $m[1] / (int) $m[2];
    }

    /** Camera clocks carry no zone; phones here are on Nairobi time. Implausible dates are dropped. */
    private function takenAt(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value)) {
            return null;
        }

        $at = DateTimeImmutable::createFromFormat('!Y:m:d H:i:s', trim($value), new DateTimeZone(Time::LOCAL_ZONE));
        if ($at === false || $at->format('Y') < '2000' || $at > new DateTimeImmutable('+1 day')) {
            return null;
        }

        return $at->setTimezone(new DateTimeZone('UTC'));
    }
}
