<?php

namespace Pms\Modules\Galerie;

/**
 * How good a picture is for the highlights.
 *
 * Measured on the server from the pixels (no AI): sharpness, brightness,
 * clipped areas and a fingerprint for near duplicates. The number of faces
 * comes from the browser (public/galerie-faces.js), which runs a face
 * detector shipped with the module - no picture leaves the site, and only
 * the count is stored. score() combines both into 0-100.
 */
final class Quality
{
    /** Width the measurements are taken at, so values compare across sizes. */
    private const WIDTH = 400;

    /** Sharpness at which a picture counts as fully sharp. */
    private const SHARP = 1200;

    /** Below this a picture is flagged as blurred. */
    public const BLURRED = 400;

    /** Fingerprints this close (bits out of 64) count as the same scene. */
    public const SIMILAR_BITS = 12;

    /**
     * Same day: series of shots of one scene, slightly moved. Measured on
     * a choir's stage photos: such a pair 15 bits apart, unrelated pictures
     * from 18 on.
     */
    public const SIMILAR_BITS_SAME_DAY = 16;

    /**
     * @return array{sharpness: int, brightness: int, clipped: int, hash: string}
     */
    public static function measure(\GdImage $source): array
    {
        $width = min(self::WIDTH, imagesx($source));
        $height = max(1, (int)round(imagesy($source) * $width / imagesx($source)));
        $image = imagecreatetruecolor($width, $height);
        if ($image === false) {
            return ['sharpness' => -1, 'brightness' => -1, 'clipped' => -1, 'hash' => ''];
        }
        imagecopyresampled($image, $source, 0, 0, 0, 0, $width, $height, imagesx($source), imagesy($source));

        $gray = [];
        $sum = 0.0;
        $clipped = 0;
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $rgb = imagecolorat($image, $x, $y);
                $l = 0.299 * ($rgb >> 16 & 255) + 0.587 * ($rgb >> 8 & 255) + 0.114 * ($rgb & 255);
                $gray[$y][$x] = $l;
                $sum += $l;
                if ($l < 8 || $l > 247) {
                    $clipped++;
                }
            }
        }

        // Variance of the Laplacian: high for crisp edges, low for blur
        $s = 0.0;
        $s2 = 0.0;
        $n = 0;
        for ($y = 1; $y < $height - 1; $y++) {
            for ($x = 1; $x < $width - 1; $x++) {
                $v = 4 * $gray[$y][$x] - $gray[$y - 1][$x] - $gray[$y + 1][$x] - $gray[$y][$x - 1] - $gray[$y][$x + 1];
                $s += $v;
                $s2 += $v * $v;
                $n++;
            }
        }

        return [
            'sharpness' => $n > 0 ? (int)round($s2 / $n - ($s / $n) ** 2) : 0,
            'brightness' => (int)round($sum / ($width * $height)),
            'clipped' => (int)round(1000 * $clipped / ($width * $height)),
            'hash' => self::hash($source),
        ];
    }

    /** Difference hash: 64 bits, each "is this pixel brighter than its right neighbour" at 9 x 8. */
    public static function hash(\GdImage $source): string
    {
        $small = imagecreatetruecolor(9, 8);
        if ($small === false) {
            return '';
        }
        imagecopyresampled($small, $source, 0, 0, 0, 0, 9, 8, imagesx($source), imagesy($source));
        $bits = '';
        for ($y = 0; $y < 8; $y++) {
            for ($x = 0; $x < 8; $x++) {
                $bits .= (imagecolorat($small, $x, $y) & 255) > (imagecolorat($small, $x + 1, $y) & 255) ? '1' : '0';
            }
        }
        return $bits;
    }

    /** Differing bits of two fingerprints; 64 if one is missing. */
    public static function distance(string $a, string $b): int
    {
        if (strlen($a) !== 64 || strlen($b) !== 64) {
            return 64;
        }
        $distance = 0;
        for ($i = 0; $i < 64; $i++) {
            $distance += $a[$i] === $b[$i] ? 0 : 1;
        }
        return $distance;
    }

    /**
     * 0-100: people 45 %, sharpness 35 %, exposure 20 %.
     *
     * People: none still counts a little (a stage, a landscape), one or two
     * faces already count well (portraits), a group counts fully from ten
     * on - so a group shot wins, but not by miles. Faces not counted yet
     * count as neutral. -1 if nothing has been measured.
     */
    public static function score(int $sharpness, int $brightness, int $clipped, int $faces): int
    {
        if ($sharpness < 0) {
            return -1;
        }
        $people = match (true) {
            $faces < 0 => 0.5,
            $faces === 0 => 0.15,
            $faces <= 2 => 0.65,
            default => min(1.0, 0.75 + 0.25 * ($faces - 3) / 7),
        };
        $sharp = min(1.0, $sharpness / self::SHARP);
        $exposure = 1 - 0.7 * min(1.0, abs($brightness - 120) / 90) - 0.3 * min(1.0, $clipped / 250);

        return (int)round(100 * (0.45 * $people + 0.35 * $sharp + 0.2 * max(0.0, $exposure)));
    }

    /**
     * Short hints for the backend: "unscharf", "dunkel" ...
     *
     * @return list<string>
     */
    public static function flags(object $picture): array
    {
        $flags = [];
        if ((int)$picture->sharpness >= 0 && (int)$picture->sharpness < self::BLURRED) {
            $flags[] = 'unscharf';
        }
        if ((int)$picture->brightness >= 0 && (int)$picture->brightness < 60) {
            $flags[] = 'dunkel';
        }
        if ((int)$picture->brightness > 200 || (int)$picture->clipped > 250) {
            $flags[] = 'überbelichtet';
        }
        return $flags;
    }
}
