<?php

declare(strict_types=1);

namespace Pms\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Pms\Support\ImageShrink;

/**
 * The size loop that keeps gallery pictures small (75 KB, 3 megapixels,
 * thumbnails 250 px with 3 KB aimed at and 5 KB allowed).
 */
final class ImageShrinkTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    public function testALargeDetailedPhotoEndsBelowTheByteAndPixelLimit(): void
    {
        $image = ImageShrink::load($this->photo(4000, 3000));
        self::assertInstanceOf(\GdImage::class, $image);

        $result = ImageShrink::encode($image, 76800);

        self::assertLessThanOrEqual(76800, strlen($result['data']));
        self::assertLessThanOrEqual(3_000_000, $result['width'] * $result['height']);
        self::assertGreaterThanOrEqual(55, $result['quality'], 'The quality floor holds; the edges shrink instead');
        // Aspect ratio kept
        self::assertEqualsWithDelta(4 / 3, $result['width'] / $result['height'], 0.01);
        self::assertSame(ImageShrink::mimeType(), (string)(getimagesizefromstring($result['data'])['mime'] ?? ''));
    }

    public function testACalmPictureKeepsItsSize(): void
    {
        $file = $this->file('png');
        $gd = imagecreatetruecolor(800, 600);
        for ($x = 0; $x < 800; $x++) {
            imageline($gd, $x, 0, $x, 599, (int)imagecolorallocate($gd, (int)($x / 4), 120, 200 - (int)($x / 5)));
        }
        imagepng($gd, $file);

        $image = ImageShrink::load($file);
        self::assertInstanceOf(\GdImage::class, $image);
        $result = ImageShrink::encode($image, 76800);

        self::assertSame([800, 600], [$result['width'], $result['height']]);
    }

    public function testThumbnailsAimAtThreeAndNeverExceedFiveKilobytes(): void
    {
        $image = ImageShrink::load($this->photo(1600, 1200));
        self::assertInstanceOf(\GdImage::class, $image);

        $thumb = ImageShrink::encode($image, 5120, 3_000_000, 250, 10, 3072, 20);

        self::assertLessThanOrEqual(5120, strlen($thumb['data']));
        self::assertSame(250, max($thumb['width'], $thumb['height']));
    }

    public function testNonImagesAndOversizedPicturesAreRefused(): void
    {
        $text = $this->file('jpg');
        file_put_contents($text, '<?php echo 1;');
        self::assertIsString(ImageShrink::load($text));

        // Header of a PNG claiming 6000 x 6000 pixels: refused before decoding
        $huge = $this->file('png');
        $header = "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', 6000, 6000) . "\x08\x02\x00\x00\x00";
        file_put_contents($huge, $header . pack('N', crc32(substr($header, 12))) . str_repeat("\0", 64));
        $result = ImageShrink::load($huge);
        self::assertIsString($result);
        self::assertStringContainsString('Megapixel', $result);
    }

    public function testExifOrientationIsApplied(): void
    {
        if (!function_exists('exif_read_data')) {
            self::markTestSkipped('exif extension missing');
        }
        // 40 x 20 JPEG marked "rotate 90° clockwise" (orientation 6)
        $file = $this->file('jpg');
        $gd = imagecreatetruecolor(40, 20);
        ob_start();
        imagejpeg($gd);
        $jpeg = (string)ob_get_clean();
        $tiff = "MM\x00\x2a" . pack('N', 8) . pack('n', 1) . pack('nnNnn', 0x0112, 3, 1, 6, 0) . pack('N', 0);
        $app1 = "Exif\x00\x00" . $tiff;
        file_put_contents($file, "\xFF\xD8\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1 . substr($jpeg, 2));

        $image = ImageShrink::load($file);
        self::assertInstanceOf(\GdImage::class, $image);
        self::assertSame([20, 40], [imagesx($image), imagesy($image)]);
    }

    public function testAverageColor(): void
    {
        $gd = imagecreatetruecolor(10, 10);
        imagefill($gd, 0, 0, (int)imagecolorallocate($gd, 0x12, 0x34, 0x56));
        self::assertSame('#123456', ImageShrink::averageColor($gd));
    }

    /** A JPEG with fine noise on a gradient: compresses like a detailed photo. */
    private function photo(int $width, int $height): string
    {
        mt_srand(7);
        $small = imagecreatetruecolor(intdiv($width, 4), intdiv($height, 4));
        for ($y = 0; $y < imagesy($small); $y++) {
            for ($x = 0; $x < imagesx($small); $x++) {
                $n = mt_rand(0, 90);
                imagesetpixel($small, $x, $y, ($n + $x % 150) << 16 | ($n + $y % 120) << 8 | $n + 60);
            }
        }
        $gd = imagecreatetruecolor($width, $height);
        imagecopyresampled($gd, $small, 0, 0, 0, 0, $width, $height, imagesx($small), imagesy($small));

        $file = $this->file('jpg');
        imagejpeg($gd, $file, 90);
        return $file;
    }

    private function file(string $extension): string
    {
        $file = sys_get_temp_dir() . '/pms-shrink-' . bin2hex(random_bytes(4)) . '.' . $extension;
        $this->files[] = $file;
        return $file;
    }
}
