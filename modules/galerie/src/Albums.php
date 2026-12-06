<?php

namespace Pms\Modules\Galerie;

use Pms\Data\Db;
use Pms\Module\Registry;
use Pms\Support\ImageShrink;

/**
 * Albums, their pictures and the stored files.
 *
 * Pictures live outside the webroot (Registry::filesDirectory()) and only
 * leave through the endpoint "bild" (Front::image()), which checks whether
 * the visitor may see the album.
 */
final class Albums
{
    public const ALBUM = 'mod_galerie_album';
    public const PICTURE = 'mod_galerie_picture';
    public const SETTING = 'mod_galerie_setting';
    public const ATTEMPT = 'mod_galerie_attempt';

    /** Stored picture: at most 3 megapixels and maxKilobytes() (default 75 KB). */
    public const DEFAULT_MAX_KB = 75;
    public const MIN_KB = 20;
    public const MAX_KB = 500;
    public const MAX_PIXELS = 3_000_000;

    /** Thumbnail: 250 px long edge, 3 KB aimed at, 5 KB for detailed pictures. */
    public const THUMB_EDGE = 250;
    public const THUMB_TARGET_BYTES = 3072;
    public const THUMB_MAX_BYTES = 5120;

    public const DEFAULT_QUOTA_MB = 1500;

    public static function find(int $id): ?object
    {
        return $id > 0
            ? Db::first('SELECT * FROM ' . Db::table(self::ALBUM) . ' WHERE id = :id', ['id' => $id])
            : null;
    }

    public static function findBySlug(string $slug): ?object
    {
        return $slug !== ''
            ? Db::first('SELECT * FROM ' . Db::table(self::ALBUM) . ' WHERE slug = :slug', ['slug' => $slug])
            : null;
    }

    /**
     * Albums with picture count, bytes and cover picture, newest first.
     *
     * @return list<object>
     */
    public static function all(bool $withInternal): array
    {
        $albums = Db::select(
            'SELECT a.*, COUNT(p.id) AS pictures, COALESCE(SUM(p.bytes + p.thumb_bytes), 0) AS size,'
            . ' COALESCE(NULLIF(a.cover, 0), MIN(p.id)) AS cover_id'
            . ' FROM ' . Db::table(self::ALBUM) . ' a LEFT JOIN ' . Db::table(self::PICTURE) . ' p ON p.album = a.id'
            . ($withInternal ? '' : ' WHERE a.intern = 0')
            . ' GROUP BY a.id ORDER BY a.date DESC, a.id DESC'
        );

        $covers = self::picturesById(array_map(static fn(object $album): int => (int)$album->cover_id, $albums));
        foreach ($albums as $album) {
            $album->cover_picture = $covers[(int)$album->cover_id] ?? null;
        }
        return $albums;
    }

    /**
     * @param list<int> $ids
     * @return array<int, object>
     */
    private static function picturesById(array $ids): array
    {
        $ids = array_values(array_filter(array_unique($ids)));
        if ($ids === []) {
            return [];
        }
        $result = [];
        // Integers only, joined directly: SQLite caps bound parameters
        foreach (Db::select('SELECT * FROM ' . Db::table(self::PICTURE) . ' WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')') as $picture) {
            $result[(int)$picture->id] = $picture;
        }
        return $result;
    }

    /** @return list<object> */
    public static function pictures(int $album): array
    {
        return Db::select(
            'SELECT * FROM ' . Db::table(self::PICTURE) . ' WHERE album = :album ORDER BY sort, id',
            ['album' => $album]
        );
    }

    public static function picture(int $id): ?object
    {
        return $id > 0
            ? Db::first('SELECT * FROM ' . Db::table(self::PICTURE) . ' WHERE id = :id', ['id' => $id])
            : null;
    }

    /** Bytes of all stored pictures and thumbnails. */
    public static function totalBytes(): int
    {
        $row = Db::first('SELECT COALESCE(SUM(bytes + thumb_bytes), 0) AS total FROM ' . Db::table(self::PICTURE));
        return (int)($row->total ?? 0);
    }

    /**
     * Size limit per picture, set under "Zugang" (setting max_kb). A lower
     * limit costs resolution rather than quality: below the quality floor
     * ImageShrink shrinks the edges instead.
     */
    public static function maxKilobytes(): int
    {
        $kb = (int)self::setting('max_kb');
        return $kb > 0 ? max(self::MIN_KB, min(self::MAX_KB, $kb)) : self::DEFAULT_MAX_KB;
    }

    public static function maxBytes(): int
    {
        return self::maxKilobytes() * 1024;
    }

    public static function quotaMb(): int
    {
        $quota = (int)self::setting('quota_mb');
        return $quota > 0 ? $quota : self::DEFAULT_QUOTA_MB;
    }

    /** Is there an internal album at all? */
    public static function hasInternal(): bool
    {
        return Db::first('SELECT 1 AS x FROM ' . Db::table(self::ALBUM) . ' WHERE intern = 1 LIMIT 1') !== null;
    }

    // -----------------------------------------------------------------
    // Albums
    // -----------------------------------------------------------------

    /**
     * @param array{title: string, date: string, description: string, intern: int} $data
     * @return int Id of the album, 0 on failure
     */
    public static function save(int $id, array $data, string $legacyKey = ''): int
    {
        if ($id > 0) {
            return Db::update(self::ALBUM, $id, $data) ? $id : 0;
        }
        return Db::insert(self::ALBUM, $data + [
            'slug' => self::uniqueSlug($data['title'], $data['date']),
            'created' => time(),
            'legacy_key' => $legacyKey,
        ]);
    }

    /** "2013-11-02" + "Gero 70" => "2013_11_02_gero_70", unique among albums. */
    public static function uniqueSlug(string $title, string $date): string
    {
        $base = self::slug(trim($date . ' ' . $title));
        if ($base === '') {
            $base = 'album';
        }
        $slug = $base;
        for ($n = 2; self::findBySlug($slug) !== null; $n++) {
            $slug = $base . '_' . $n;
        }
        return $slug;
    }

    public static function slug(string $text): string
    {
        $text = strtr(mb_strtolower($text, 'UTF-8'), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'é' => 'e', 'è' => 'e']);
        $text = (string)preg_replace('/[^a-z0-9]+/', '_', $text);
        return substr(trim($text, '_'), 0, 60);
    }

    /** Deletes an album with all its pictures and files. */
    public static function delete(int $id): void
    {
        foreach (self::pictures($id) as $picture) {
            self::deletePicture($picture);
        }
        @rmdir(self::directory() . '/' . $id . '/thumb');
        @rmdir(self::directory() . '/' . $id);
        Db::delete(self::ALBUM, $id);
    }

    /** ISO date "2013-11-02" => "02.11.2013"; anything else unchanged. */
    public static function germanDate(string $iso): string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $iso, $m) === 1 ? $m[3] . '.' . $m[2] . '.' . $m[1] : $iso;
    }

    // -----------------------------------------------------------------
    // Pictures and files
    // -----------------------------------------------------------------

    public static function directory(): string
    {
        return Registry::filesDirectory('galerie');
    }

    public static function path(object $picture, bool $thumb = false): string
    {
        return self::directory() . '/' . (int)$picture->album . ($thumb ? '/thumb/' : '/')
            . (string)$picture->file . '.' . (string)$picture->ext;
    }

    /**
     * Shrinks a picture file and adds it to an album.
     *
     * @return int|string Id of the new picture, or a message for the user
     */
    /**
     * @param int $faces Faces counted in the browser before the upload, -1 if not
     */
    public static function addPicture(int $album, string $sourceFile, string $caption = '', string $legacyKey = '', int $faces = -1): int|string
    {
        if (self::find($album) === null) {
            return 'Das Album gibt es nicht.';
        }

        $image = ImageShrink::load($sourceFile);
        if (is_string($image)) {
            return $image;
        }

        try {
            $main = ImageShrink::encode($image, self::maxBytes(), self::MAX_PIXELS);
            $thumb = ImageShrink::encode($image, self::THUMB_MAX_BYTES, self::MAX_PIXELS, self::THUMB_EDGE, 10, self::THUMB_TARGET_BYTES, 20);
        } catch (\RuntimeException $error) {
            error_log('PMS galerie: ' . $error->getMessage());
            return 'Das Bild ließ sich nicht umwandeln. Bitte erneut hochladen.';
        }
        $color = ImageShrink::averageColor($image);
        $quality = Quality::measure($image);

        $file = bin2hex(random_bytes(8));
        $ext = ImageShrink::extension();
        $picture = (object)['album' => $album, 'file' => $file, 'ext' => $ext];

        $directory = self::directory() . '/' . $album . '/thumb';
        if (!is_dir($directory) && !@mkdir($directory, 0755, true)) {
            return 'Der Ordner für die Bilder lässt sich nicht anlegen.';
        }
        if (@file_put_contents(self::path($picture), $main['data']) === false
            || @file_put_contents(self::path($picture, true), $thumb['data']) === false) {
            @unlink(self::path($picture));
            return 'Das Bild konnte nicht gespeichert werden (Speicher voll?).';
        }

        $last = Db::first('SELECT COALESCE(MAX(sort), 0) AS sort FROM ' . Db::table(self::PICTURE) . ' WHERE album = :album', ['album' => $album]);

        $id = Db::insert(self::PICTURE, [
            'album' => $album,
            'file' => $file,
            'ext' => $ext,
            'width' => $main['width'],
            'height' => $main['height'],
            'bytes' => strlen($main['data']),
            'thumb_width' => $thumb['width'],
            'thumb_height' => $thumb['height'],
            'thumb_bytes' => strlen($thumb['data']),
            'color' => $color,
            'caption' => $caption,
            'sort' => (int)($last->sort ?? 0) + 10,
            'created' => time(),
            'legacy_key' => $legacyKey,
            // Counted in the browser: before the upload, or later (Api::rate)
            'faces' => max(-1, min(500, $faces)),
            'score' => Quality::score($quality['sharpness'], $quality['brightness'], $quality['clipped'], max(-1, min(500, $faces))),
        ] + $quality);
        if ($id <= 0) {
            // The row may exist although the database reported a problem:
            // then the files must stay, or the picture is left without them
            $stored = (int)Db::value('SELECT id FROM ' . Db::table(self::PICTURE) . ' WHERE file = :file', ['file' => $file]);
            if ($stored > 0) {
                error_log('PMS galerie: insert reported a failure, but picture ' . $stored . ' exists: ' . Db::lastError());
                return $stored;
            }
            @unlink(self::path($picture));
            @unlink(self::path($picture, true));
            // The reason belongs in the message: only logged-in users see it,
            // and without it nobody can tell a full disk from a locked database
            $reason = Db::lastError();
            error_log('PMS galerie: picture not stored in album ' . $album . ': ' . $reason);
            return 'Das Bild konnte nicht gespeichert werden' . ($reason !== '' ? ' (Datenbank: ' . $reason . ')' : '') . '. Bitte erneut hochladen.';
        }
        return $id;
    }

    /**
     * Stores the faces counted in the browser (-2: counting failed) and the
     * score; measures the pixels too where that was not done yet (pictures
     * from before version 1.3).
     *
     * @return int The new score
     */
    public static function rate(object $picture, int $faces): int
    {
        $data = ['faces' => max(-2, min(500, $faces))];
        if ((int)$picture->sharpness < 0) {
            $content = @file_get_contents(self::path($picture));
            $image = $content === false ? false : @imagecreatefromstring($content);
            if ($image !== false) {
                $data += Quality::measure($image);
            }
        }
        $merged = (object)($data + (array)$picture);
        $data['score'] = Quality::score((int)$merged->sharpness, (int)$merged->brightness, (int)$merged->clipped, (int)$data['faces']);
        Db::update(self::PICTURE, (int)$picture->id, $data);
        return (int)$data['score'];
    }

    /**
     * Pictures whose faces have not been counted yet, oldest first.
     *
     * @return list<object>
     */
    public static function unrated(int $album = 0, int $limit = 25): array
    {
        return Db::select(
            'SELECT * FROM ' . Db::table(self::PICTURE) . ' WHERE faces = -1 AND file != \'\''
            . ($album > 0 ? ' AND album = :album' : '') . ' ORDER BY id LIMIT ' . max(1, $limit),
            $album > 0 ? ['album' => $album] : []
        );
    }

    public static function unratedCount(int $album = 0): int
    {
        return (int)Db::value(
            'SELECT COUNT(*) FROM ' . Db::table(self::PICTURE) . ' WHERE faces = -1 AND file != \'\'' . ($album > 0 ? ' AND album = :album' : ''),
            $album > 0 ? ['album' => $album] : []
        );
    }

    /** Pictures whose face count failed in the browser (faces = -2). */
    public static function failedCount(int $album = 0): int
    {
        return (int)Db::value(
            'SELECT COUNT(*) FROM ' . Db::table(self::PICTURE) . ' WHERE faces = -2' . ($album > 0 ? ' AND album = :album' : ''),
            $album > 0 ? ['album' => $album] : []
        );
    }

    /**
     * Puts failed face counts back into the queue. A count fails when the
     * browser cannot load the picture (e.g. a server error at the time);
     * without this those pictures would never be rated again.
     */
    public static function retryFailed(int $album = 0): int
    {
        $count = self::failedCount($album);
        Db::execute(
            'UPDATE ' . Db::table(self::PICTURE) . ' SET faces = -1 WHERE faces = -2' . ($album > 0 ? ' AND album = :album' : ''),
            $album > 0 ? ['album' => $album] : []
        );
        return $count;
    }

    public static function deletePicture(object $picture): void
    {
        @unlink(self::path($picture));
        @unlink(self::path($picture, true));
        Db::delete(self::PICTURE, (int)$picture->id);
        Db::execute('UPDATE ' . Db::table(self::ALBUM) . ' SET cover = 0 WHERE cover = :id', ['id' => (int)$picture->id]);
    }

    /**
     * Pictures whose files are missing on disk.
     *
     * @return array{thumbs: list<object>, files: list<object>} thumbs: the
     *         picture is there but its thumbnail is missing, empty or not a
     *         readable image; files: the picture itself is gone (a row
     *         without file)
     */
    public static function missingFiles(): array
    {
        $result = ['thumbs' => [], 'files' => []];
        foreach (Db::select('SELECT * FROM ' . Db::table(self::PICTURE) . " WHERE file != ''") as $picture) {
            if (!is_file(self::path($picture))) {
                $result['files'][] = $picture;
            } elseif (!is_file(self::path($picture, true)) || @getimagesize(self::path($picture, true)) === false) {
                $result['thumbs'][] = $picture;
            }
        }
        return $result;
    }

    /** Makes the thumbnail anew from the stored picture. */
    public static function rebuildThumb(object $picture): bool
    {
        $content = @file_get_contents(self::path($picture));
        $image = $content === false ? false : @imagecreatefromstring($content);
        if ($image === false) {
            return false;
        }
        try {
            $thumb = ImageShrink::encode($image, self::THUMB_MAX_BYTES, self::MAX_PIXELS, self::THUMB_EDGE, 10, self::THUMB_TARGET_BYTES, 20);
        } catch (\RuntimeException $error) {
            return false;
        }
        $directory = dirname(self::path($picture, true));
        if (!is_dir($directory) && !@mkdir($directory, 0755, true)) {
            return false;
        }
        if (@file_put_contents(self::path($picture, true), $thumb['data']) === false) {
            return false;
        }
        Db::update(self::PICTURE, (int)$picture->id, [
            'thumb_width' => $thumb['width'],
            'thumb_height' => $thumb['height'],
            'thumb_bytes' => strlen($thumb['data']),
        ]);
        return true;
    }

    /** Swaps a picture with its neighbour; $direction -1 = forward, 1 = back. */
    public static function move(object $picture, int $direction): void
    {
        $pictures = self::pictures((int)$picture->album);
        $ids = array_map(static fn(object $p): int => (int)$p->id, $pictures);
        $index = array_search((int)$picture->id, $ids, true);
        if ($index === false || !isset($ids[$index + $direction])) {
            return;
        }
        [$ids[$index], $ids[$index + $direction]] = [$ids[$index + $direction], $ids[$index]];
        foreach ($ids as $position => $id) {
            Db::update(self::PICTURE, $id, ['sort' => ($position + 1) * 10]);
        }
    }

    // -----------------------------------------------------------------
    // Settings
    // -----------------------------------------------------------------

    public static function setting(string $name): string
    {
        $row = Db::first('SELECT value FROM ' . Db::table(self::SETTING) . ' WHERE name = :name', ['name' => $name]);
        return (string)($row->value ?? '');
    }

    public static function setSetting(string $name, string $value): void
    {
        Db::execute(
            'INSERT INTO ' . Db::table(self::SETTING) . ' (name, value) VALUES (:name, :value)'
            . ' ON CONFLICT(name) DO UPDATE SET value = excluded.value',
            ['name' => $name, 'value' => $value]
        );
    }
}
