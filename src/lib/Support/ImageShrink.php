<?php

namespace Pms\Support;

/**
 * Turns an uploaded picture into a small file: WebP (JPEG where GD lacks
 * WebP) below a byte limit, at most a given pixel count.
 *
 * Every picture is decoded and encoded anew, so nothing from an upload
 * reaches the browser unchanged (no embedded scripts, no EXIF/GPS data).
 *
 * The size loop: scale down to the pixel limit, search the best quality
 * that stays below the byte limit (but not below a quality floor), and if
 * even the floor is too large, shrink the edges by 15 % and search again.
 * Detailed photos therefore end up smaller than the pixel limit, calm ones
 * keep their size. The same loop runs in the browser before an upload
 * (modules/galerie/public/galerie-upload.js), so the server usually needs
 * a single encode.
 */
final class ImageShrink
{
    /** Pictures with more pixels are refused before decoding (memory). */
    public const MAX_SOURCE_PIXELS = 25_000_000;

    private const QUALITY_MAX = 85;
    private const STEP = 0.85;
    private const MIN_EDGE = 48;

    /** File extension of what encode() produces. */
    public static function extension(): string
    {
        return self::webpSupported() ? 'webp' : 'jpg';
    }

    /** Content type of what encode() produces. */
    public static function mimeType(): string
    {
        return self::webpSupported() ? 'image/webp' : 'image/jpeg';
    }

    public static function webpSupported(): bool
    {
        return function_exists('imagewebp') && (bool)(gd_info()['WebP Support'] ?? false);
    }

    /**
     * Decodes a picture file, upright according to its EXIF orientation.
     *
     * @return \GdImage|string The image, or a message for the user
     */
    public static function load(string $path): \GdImage|string
    {
        $info = @getimagesize($path);
        if ($info === false || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) {
            return 'Die Datei ist kein Bild im Format JPEG, PNG, GIF oder WebP.';
        }
        if ($info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > self::MAX_SOURCE_PIXELS) {
            return 'Das Bild ist zu groß (höchstens ' . (int)(self::MAX_SOURCE_PIXELS / 1_000_000) . ' Megapixel).';
        }

        // A 25-megapixel picture needs about 100 MB once decoded
        $limit = self::bytes((string)ini_get('memory_limit'));
        if ($limit > 0 && $limit < 384 * 1024 * 1024) {
            @ini_set('memory_limit', '384M');
        }

        $data = @file_get_contents($path);
        $image = $data === false ? false : @imagecreatefromstring($data);
        if ($image === false) {
            return 'Das Bild ließ sich nicht lesen.';
        }

        if ($info[2] === IMAGETYPE_JPEG) {
            $image = self::upright($image, $path);
        }

        return self::flatten($image);
    }

    /**
     * Encodes an image below the given limits.
     *
     * $targetBytes/$targetMinQuality: first look for the best quality
     * within $targetBytes that is not below $targetMinQuality; only if that
     * fails, use $maxBytes with $minQuality (thumbnails: aim at 3 KB, allow
     * 5 KB for detailed pictures).
     *
     * @return array{data: string, width: int, height: int, quality: int}
     * @throws \RuntimeException when GD produces no image data
     */
    public static function encode(
        \GdImage $source,
        int $maxBytes,
        int $maxPixels = 3_000_000,
        int $maxEdge = 0,
        int $minQuality = 55,
        int $targetBytes = 0,
        int $targetMinQuality = 0
    ): array {
        $width = imagesx($source);
        $height = imagesy($source);

        $scale = min(1.0, sqrt($maxPixels / max(1, $width * $height)));
        if ($maxEdge > 0) {
            $scale = min($scale, $maxEdge / max($width, $height));
        }

        while (true) {
            $w = max(1, (int)round($width * $scale));
            $h = max(1, (int)round($height * $scale));
            $image = $scale < 1.0 ? self::resize($source, $w, $h) : $source;

            $found = null;
            $floorBytes = 0;
            if ($targetBytes > 0) {
                $found = self::bestQuality($image, $targetBytes, $targetMinQuality, $floorBytes);
            }
            $found ??= self::bestQuality($image, $maxBytes, $minQuality, $floorBytes);

            $tooSmall = min($w, $h) * self::STEP < self::MIN_EDGE;
            if ($found === null && $tooSmall) {
                $found = [1, self::encodeAt($image, 1)];
            }
            if ($found !== null) {
                return ['data' => $found[1], 'width' => $w, 'height' => $h, 'quality' => $found[0]];
            }

            // The file size grows roughly with the pixel count: jump close to
            // the fitting size instead of creeping there in 15 % steps
            $estimate = sqrt($maxBytes / max(1, $floorBytes)) * 0.97;
            $scale *= min(self::STEP, max(0.3, $estimate));
        }
    }

    /** Average colour as #rrggbb, shown while a thumbnail loads. */
    public static function averageColor(\GdImage $image): string
    {
        $pixel = self::canvas(1, 1);
        imagecopyresampled($pixel, $image, 0, 0, 0, 0, 1, 1, imagesx($image), imagesy($image));
        $rgb = imagecolorat($pixel, 0, 0);

        return sprintf('#%02x%02x%02x', ($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF);
    }

    /**
     * @param int $floorBytes Receives the size at the quality floor when nothing fits
     * @return array{0: int, 1: string}|null Highest quality within the limit
     */
    private static function bestQuality(\GdImage $image, int $maxBytes, int $minQuality, int &$floorBytes): ?array
    {
        $low = max(1, $minQuality);
        $high = self::QUALITY_MAX;

        // Most pictures from the browser already fit: one encode suffices
        $data = self::encodeAt($image, $high);
        if (strlen($data) <= $maxBytes) {
            return [$high, $data];
        }
        $topSize = strlen($data);

        // A picture the browser already shrank barely gets smaller when
        // encoded again (q55 to q77 differ by a few percent), but a little
        // below the top usually fits: one more encode instead of a search
        $second = $high - 7;
        if ($second > $low) {
            $data = self::encodeAt($image, $second);
            if (strlen($data) <= $maxBytes) {
                return [$second, $data];
            }
            $high = $second;
            $topSize = strlen($data);
        }

        // Too large even at the floor: no point searching in between
        $data = self::encodeAt($image, $low);
        if (strlen($data) > $maxBytes) {
            $floorBytes = strlen($data);
            return null;
        }

        // Between the floor (fits) and the top (too large): the file size
        // grows about exponentially with the quality, so interpolating on
        // its logarithm lands close in one or two steps instead of five
        $best = [$low, $data];
        $lowSize = strlen($data);
        $highSize = $topSize;
        for ($step = 0; $step < 4 && $high - $low > 2; $step++) {
            $ratio = (log($maxBytes) - log(max(1, $lowSize))) / max(1e-9, log($highSize) - log(max(1, $lowSize)));
            $quality = max($low + 1, min($high - 1, (int)floor($low + ($high - $low) * $ratio)));
            $data = self::encodeAt($image, $quality);
            if (strlen($data) <= $maxBytes) {
                $best = [$quality, $data];
                $low = $quality;
                $lowSize = strlen($data);
            } else {
                $high = $quality;
                $highSize = strlen($data);
            }
        }

        return $best;
    }

    private static function encodeAt(\GdImage $image, int $quality): string
    {
        ob_start();
        $ok = self::webpSupported() ? imagewebp($image, null, $quality) : imagejpeg($image, null, $quality);
        $data = (string)ob_get_clean();
        // An empty result must not pass as "very small": it would be stored
        // as an empty file, a broken picture in the browser
        if (!$ok || $data === '') {
            throw new \RuntimeException('Encoding the image failed');
        }
        return $data;
    }

    private static function resize(\GdImage $source, int $width, int $height): \GdImage
    {
        $target = self::canvas($width, $height);
        imagecopyresampled($target, $source, 0, 0, 0, 0, $width, $height, imagesx($source), imagesy($source));
        return $target;
    }

    /** Transparent areas become white; photos have none, logos look right. */
    private static function flatten(\GdImage $image): \GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $target = self::canvas($width, $height);
        imagefill($target, 0, 0, (int)imagecolorallocate($target, 255, 255, 255));
        imagecopy($target, $image, 0, 0, 0, 0, $width, $height);
        return $target;
    }

    /** A true-colour image; GD only fails here when memory runs out. */
    private static function canvas(int $width, int $height): \GdImage
    {
        $image = imagecreatetruecolor(max(1, $width), max(1, $height));
        if ($image === false) {
            throw new \RuntimeException('Not enough memory for a ' . $width . 'x' . $height . ' image');
        }
        return $image;
    }

    /** Applies the EXIF orientation of a JPEG (phones store it that way). */
    private static function upright(\GdImage $image, string $path): \GdImage
    {
        if (!function_exists('exif_read_data')) {
            return $image;
        }
        $exif = @exif_read_data($path);
        $orientation = is_array($exif) ? (int)($exif['Orientation'] ?? 1) : 1;

        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }
        $angle = match ($orientation) {
            3, 4 => 180,
            // Flipped first: 5 (transpose) is flip + quarter turn left,
            // 7 (transverse) flip + quarter turn right
            6, 7 => 270,
            5, 8 => 90,
            default => 0,
        };
        if ($angle !== 0) {
            $rotated = imagerotate($image, $angle, 0);
            if ($rotated !== false) {
                return $rotated;
            }
        }
        return $image;
    }

    /** "128M" => bytes; -1 (no limit) => 0. */
    private static function bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return 0;
        }
        $number = (int)$value;
        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }
}
