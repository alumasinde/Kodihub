<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Shared\Storage\Image\ImageProcessor;
use App\Shared\Storage\Image\ImageRejected;
use App\Shared\Storage\Image\PerceptualHash;
use App\Tests\Fakes\ExifJpeg;
use PHPUnit\Framework\TestCase;

final class ImageProcessorTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $f) {
            @unlink($f);
        }
    }

    private function file(string $bytes): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'khtest');
        file_put_contents($path, $bytes);
        $this->files[] = $path;

        return $path;
    }

    /**
     * @param positive-int $w
     * @param positive-int $h
     */
    private static function png(int $w, int $h, bool $alpha = false): string
    {
        $im = imagecreatetruecolor($w, $h);
        if ($alpha) {
            imagealphablending($im, false);
            imagesavealpha($im, true);
            imagefill($im, 0, 0, (int) imagecolorallocatealpha($im, 0, 0, 0, 127));
        }
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }

    public function testJpegIsCleanedResizedAndItsExifRead(): void
    {
        $path = $this->file(ExifJpeg::make(2000, 1500, ['lat' => -1.2085, 'lng' => 36.788], '2026:12:01 10:30:00'));
        self::assertIsArray(@exif_read_data($path), 'fixture carries EXIF');

        $out = (new ImageProcessor())->process($path);

        self::assertSame([1280, 960], [$out->width, $out->height]);
        self::assertEqualsWithDelta(-1.2085, $out->exif->lat, 0.00001);
        self::assertEqualsWithDelta(36.788, $out->exif->lng, 0.00001);
        self::assertSame('2026-12-01 07:30:00', $out->exif->takenAt?->format('Y-m-d H:i:s'), 'Nairobi camera time stored as UTC');
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $out->phash);

        $webp = $this->file($out->webp);
        self::assertSame('image/webp', (new \finfo(FILEINFO_MIME_TYPE))->file($webp));
        self::assertFalse(@exif_read_data($webp), 'no EXIF survives');
        self::assertStringNotContainsString('Exif', $out->webp);
        self::assertStringNotContainsString('GPS', $out->webp);
        self::assertSame([320, 240], array_slice((array) getimagesize($this->file($out->thumb)), 0, 2));
    }

    public function testOrientationIsAppliedToPixels(): void
    {
        $out = (new ImageProcessor())->process($this->file(ExifJpeg::make(400, 300, null, null, 6)));

        self::assertSame([300, 400], [$out->width, $out->height]);
        self::assertNull($out->exif->lat, 'no GPS block values -> none kept');
    }

    public function testSmallImagesAreNotUpscaled(): void
    {
        $out = (new ImageProcessor())->process($this->file(self::png(200, 100, true)));

        self::assertSame([200, 100], [$out->width, $out->height]);
        self::assertNull($out->exif->takenAt);
    }

    public function testFakeImageIsRejected(): void
    {
        $this->expectException(ImageRejected::class);
        // Text dressed up as a photo (plain text: antivirus locks files holding web-shell code).
        (new ImageProcessor())->inspect($this->file(str_repeat('This is not a picture. ', 20)));
    }

    public function testDisallowedTypeIsRejected(): void
    {
        $im = imagecreatetruecolor(100, 100);
        ob_start();
        imagegif($im);
        $gif = (string) ob_get_clean();

        $this->expectExceptionMessage('Only JPEG, PNG and WebP');
        (new ImageProcessor())->inspect($this->file($gif));
    }

    public function testDecompressionBombIsRejectedFromTheHeaderAlone(): void
    {
        // A valid PNG header claiming 20000×20000 (400 MP) with almost no data.
        $ihdr = 'IHDR' . pack('NNCCCCC', 20000, 20000, 8, 2, 0, 0, 0);
        $png = "\x89PNG\r\n\x1a\n" . pack('N', 13) . $ihdr . pack('N', crc32($ihdr))
            . pack('N', 0) . 'IEND' . pack('N', crc32('IEND'));

        $this->expectExceptionMessage('over 40 megapixels');
        (new ImageProcessor())->inspect($this->file($png));
    }

    public function testDamagedImageIsRejectedNotFatal(): void
    {
        $jpeg = ExifJpeg::make(400, 300);
        $broken = substr($jpeg, 0, (int) (strlen($jpeg) * 0.4));

        $this->expectException(ImageRejected::class);
        (new ImageProcessor())->process($this->file($broken));
    }

    public function testOversizeFileIsRejected(): void
    {
        $this->expectExceptionMessage('larger than');
        (new ImageProcessor(maxBytes: 1000))->inspect($this->file(ExifJpeg::make(400, 300)));
    }

    public function testTrailingPayloadDoesNotSurviveReencoding(): void
    {
        $payload = '<?php echo "pwned"; ?>';
        $out = (new ImageProcessor())->process($this->file(ExifJpeg::make(400, 300) . $payload));

        self::assertStringNotContainsString('pwned', $out->webp);
    }

    public function testPerceptualHashMatchesResizedCopyAndDiffersOtherwise(): void
    {
        $processor = new ImageProcessor();
        $a = $processor->process($this->file(ExifJpeg::make(1600, 1200)))->phash;
        $b = $processor->process($this->file(ExifJpeg::make(800, 600)))->phash;

        $other = imagecreatetruecolor(800, 600);
        for ($y = 0; $y < 600; $y += 40) {
            imagefilledrectangle($other, 0, $y, 799, $y + 19, (int) imagecolorallocate($other, 255, 255, 255));
        }
        for ($x = 0; $x < 800; $x += 100) {
            imagefilledrectangle($other, $x, 0, $x + 49, 599, (int) imagecolorallocate($other, 0, 0, 0));
        }
        ob_start();
        imagejpeg($other);
        $c = $processor->process($this->file((string) ob_get_clean()))->phash;

        self::assertLessThanOrEqual(6, PerceptualHash::distance($a, $b));
        self::assertGreaterThan(10, PerceptualHash::distance($a, $c));
        self::assertSame(0, PerceptualHash::distance($a, $a));
    }
}
