<?php

namespace Pms\Modules\Mitglieder;

use Pms\Data\Db;
use Pms\Support\Url;

/**
 * Data access for members and their selectable values (voice, choir).
 */
final class Members
{
    public const MEMBER = 'mod_mitglieder_member';
    public const OPTION = 'mod_mitglieder_option';

    /** Selectable groups: key => label. */
    public const GROUPS = ['voice' => 'Stimme', 'choir' => 'Chor'];

    /** Where uploaded portraits live, relative to the webroot. */
    public const IMAGE_DIR = 'images/modules/mitglieder/';

    /** @return list<object> */
    public static function options(string $group): array
    {
        return Db::select(
            'SELECT * FROM ' . Db::table(self::OPTION) . ' WHERE grp = :grp ORDER BY sort, label',
            ['grp' => $group]
        );
    }

    /** @return array<int, string> id => label, for select fields */
    public static function optionLabels(string $group): array
    {
        $labels = [];
        foreach (self::options($group) as $option) {
            $labels[(int)$option->id] = (string)$option->label;
        }
        return $labels;
    }

    public static function find(int $id): ?object
    {
        return $id > 0
            ? Db::first('SELECT * FROM ' . Db::table(self::MEMBER) . ' WHERE id = :id', ['id' => $id])
            : null;
    }

    /**
     * Visible members with the labels of their voice and choir.
     *
     * @return list<object>
     */
    public static function visible(): array
    {
        return Db::select(
            'SELECT m.*, v.label AS voice_label, c.label AS choir_label, c.color AS choir_color'
            . ' FROM ' . Db::table(self::MEMBER) . ' m'
            . ' LEFT JOIN ' . Db::table(self::OPTION) . ' v ON v.id = m.voice'
            . ' LEFT JOIN ' . Db::table(self::OPTION) . ' c ON c.id = m.choir'
            . ' WHERE m.visible = 1 ORDER BY m.lastname, m.firstname'
        );
    }

    public static function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('today', new \DateTimeZone('Europe/Berlin'));
    }

    /** "15.05.1961" or "1961-05-15" as ISO date; empty if it is not a real date. */
    public static function isoDate(string $value): string
    {
        $value = trim($value);
        if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $value, $m) === 1) {
            [$day, $month, $year] = [(int)$m[1], (int)$m[2], (int)$m[3]];
        } elseif (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) === 1) {
            [$year, $month, $day] = [(int)$m[1], (int)$m[2], (int)$m[3]];
        } else {
            return '';
        }
        return checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : '';
    }

    /** ISO date as "15.05.1961". */
    public static function germanDate(string $iso): string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $iso, $m) === 1 ? $m[3] . '.' . $m[2] . '.' . $m[1] : '';
    }

    /** Age in full years, or null without a birthday. */
    public static function age(string $iso, ?\DateTimeImmutable $today = null): ?int
    {
        if (self::isoDate($iso) === '') {
            return null;
        }
        $birthday = new \DateTimeImmutable($iso, new \DateTimeZone('Europe/Berlin'));
        return $birthday->diff($today ?? self::today())->y;
    }

    /** Address of a portrait for the browser, or '' without one. */
    public static function imageUrl(object $member): string
    {
        $file = (string)$member->image;
        if ($file === '' || preg_match('/^[a-z0-9_]+\.jpg$/', $file) !== 1) {
            return '';
        }
        return Url::asset(self::IMAGE_DIR . $file);
    }

    /**
     * Stores a portrait for a member, replacing the previous one.
     *
     * The picture is decoded and written again as JPEG, at most 600 pixels
     * on its longer side. Whatever else the uploaded file contained does not
     * survive that.
     *
     * @return string Error message for the form, '' on success
     */
    public static function storeImage(int $id, string $sourceFile): string
    {
        $info = @getimagesize($sourceFile);
        if ($info === false || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) {
            return 'Das Bild muss eine JPEG-, PNG-, GIF- oder WebP-Datei sein.';
        }

        $image = @imagecreatefromstring((string)file_get_contents($sourceFile));
        if ($image === false) {
            return 'Das Bild lässt sich nicht lesen.';
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, 600 / max($width, $height));
        $target = imagecreatetruecolor(max(1, (int)round($width * $scale)), max(1, (int)round($height * $scale)));
        // White background: transparent areas would otherwise turn black in JPEG
        imagefill($target, 0, 0, (int)imagecolorallocate($target, 255, 255, 255));
        imagecopyresampled($target, $image, 0, 0, 0, 0, imagesx($target), imagesy($target), $width, $height);

        if (!is_dir(self::IMAGE_DIR) && !@mkdir(self::IMAGE_DIR, 0755, true)) {
            return 'Das Bildverzeichnis lässt sich nicht anlegen.';
        }

        // New name on every upload, so browsers do not keep showing the old picture
        $file = 'm' . $id . '_' . bin2hex(random_bytes(4)) . '.jpg';
        if (!imagejpeg($target, self::IMAGE_DIR . $file, 85)) {
            return 'Das Bild lässt sich nicht speichern.';
        }

        self::deleteImage($id);
        Db::update(self::MEMBER, $id, ['image' => $file]);
        return '';
    }

    public static function deleteImage(int $id): void
    {
        $member = self::find($id);
        if ($member !== null && preg_match('/^[a-z0-9_]+\.jpg$/', (string)$member->image) === 1) {
            @unlink(self::IMAGE_DIR . $member->image);
        }
        Db::update(self::MEMBER, $id, ['image' => '']);
    }
}
