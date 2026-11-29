<?php

namespace Pms\Modules\Galerie;

use Pms\Data\Db;

/**
 * Import of the former gallery script (bilder/index.php).
 *
 * Its layout: one folder per gallery below galleries/, folders may hold
 * sub-galleries; pictures are the jpg/jpeg/gif/png files of a folder
 * (sorted by name), thumb/ holds its thumbnails (ignored, they are made
 * anew). An optional file "info" holds the description in its first line
 * (HTML with <br>) and the file name of the cover picture in its second.
 * Folder names start with the date: "2013-11-02-Gero-70".
 *
 * legacy_key (folder path on albums, file name on pictures) makes every
 * run continue where the last one stopped and never import twice.
 */
final class LegacyImport
{
    public const DEFAULT_PATH = 'bilder/galleries';

    private const TYPES = ['jpg', 'jpeg', 'gif', 'png'];

    /** Folder names suggested as internal. */
    private const INTERNAL_HINTS = ['trauer', 'beerdigung', 'beisetzung'];

    /**
     * A path below the webroot, or null. Relative paths count from the
     * webroot (the working directory of the backend).
     */
    public static function resolve(string $path): ?string
    {
        $path = trim($path, " /\t");
        if ($path === '' || str_contains($path, '..') || preg_match('#^[A-Za-z0-9_./ -]+$#', $path) !== 1) {
            return null;
        }
        $root = realpath((string)getcwd());
        $real = realpath($path);
        if ($root === false || $real === false || !is_dir($real) || !str_starts_with($real . '/', $root . '/')) {
            return null;
        }
        return $real;
    }

    /**
     * The galleries below a folder, sub-galleries included.
     *
     * @return list<array{key: string, title: string, date: string, description: string, cover: string, files: list<string>, intern: bool}>
     */
    public static function scan(string $base, string $prefix = ''): array
    {
        $result = [];
        $entries = @scandir($base . ($prefix === '' ? '' : '/' . $prefix));
        if ($entries === false) {
            return [];
        }
        sort($entries, SORT_STRING);
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || $entry === 'thumb' || str_starts_with($entry, '.')) {
                continue;
            }
            $key = $prefix === '' ? $entry : $prefix . '/' . $entry;
            if (!is_dir($base . '/' . $key)) {
                continue;
            }
            $gallery = self::gallery($base, $key);
            if ($gallery['files'] !== []) {
                $result[] = $gallery;
            }
            array_push($result, ...self::scan($base, $key));
        }
        return $result;
    }

    /** @return array{key: string, title: string, date: string, description: string, cover: string, files: list<string>, intern: bool} */
    private static function gallery(string $base, string $key): array
    {
        $directory = $base . '/' . $key;
        $files = [];
        foreach ((array)@scandir($directory) as $file) {
            $file = (string)$file;
            if (is_file($directory . '/' . $file) && in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), self::TYPES, true)) {
                $files[] = $file;
            }
        }
        sort($files, SORT_STRING);

        $description = '';
        $cover = '';
        if (is_file($directory . '/info')) {
            $lines = explode("\n", str_replace("\r", '', (string)file_get_contents($directory . '/info')));
            $description = self::plainText($lines[0] ?? '');
            $cover = in_array(trim($lines[1] ?? ''), $files, true) ? trim($lines[1] ?? '') : '';
        }

        $parsed = self::parseName(basename($key));
        $lower = mb_strtolower($key);
        $intern = false;
        foreach (self::INTERNAL_HINTS as $hint) {
            $intern = $intern || str_contains($lower, $hint);
        }

        return $parsed + ['key' => $key, 'description' => $description, 'cover' => $cover, 'files' => $files, 'intern' => $intern];
    }

    /**
     * "2013-11-02-Gero-70" => date 2013-11-02, title "Gero 70".
     *
     * @return array{title: string, date: string}
     */
    public static function parseName(string $name): array
    {
        $date = '';
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[-_ ]+(.*))?$/', $name, $m) === 1 && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            $date = $m[1] . '-' . $m[2] . '-' . $m[3];
            $name = $m[4] ?? '';
        } elseif (preg_match('/^(\d{4})(?:[-_ ]+(.*))?$/', $name, $m) === 1 && (int)$m[1] > 1900) {
            // Only a year: sorted into that year, on its first day
            $date = $m[1] . '-01-01';
            $name = $m[2] ?? '';
        }
        $title = trim((string)preg_replace('/[-_ ]+/', ' ', $name));
        return ['title' => $title !== '' ? $title : ($date !== '' ? Albums::germanDate($date) : 'Album'), 'date' => $date];
    }

    /** The info line was stored as HTML with <br> and escaped brackets. */
    public static function plainText(string $html): string
    {
        $text = (string)preg_replace('#<br\s*/?>#i', "\n", $html);
        return trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** @return array<string, int> legacy key => album id */
    public static function albums(): array
    {
        $result = [];
        foreach (Db::select('SELECT id, legacy_key FROM ' . Db::table(Albums::ALBUM) . " WHERE legacy_key != ''") as $row) {
            $result[(string)$row->legacy_key] = (int)$row->id;
        }
        return $result;
    }

    /** @return array<string, true> file names already imported into an album */
    public static function importedFiles(int $album): array
    {
        $result = [];
        foreach (Db::select('SELECT legacy_key FROM ' . Db::table(Albums::PICTURE) . " WHERE album = :album AND legacy_key != ''", ['album' => $album]) as $row) {
            $result[(string)$row->legacy_key] = true;
        }
        return $result;
    }

    /**
     * Imports until the time budget is used up.
     *
     * @param array<string, bool> $selected gallery key => internal
     * @return array{pictures: int, albums: int, errors: list<string>, done: bool, remaining: int}
     */
    public static function run(string $base, array $selected, float $budgetSeconds = 15.0): array
    {
        $start = microtime(true);
        $result = ['pictures' => 0, 'albums' => 0, 'errors' => [], 'done' => true, 'remaining' => 0];
        $albums = self::albums();

        foreach (self::scan($base) as $gallery) {
            if (!array_key_exists($gallery['key'], $selected)) {
                continue;
            }

            $albumId = $albums[$gallery['key']] ?? 0;
            if ($albumId === 0) {
                $albumId = Albums::save(0, [
                    'title' => $gallery['title'],
                    'date' => $gallery['date'],
                    'description' => $gallery['description'],
                    'intern' => $selected[$gallery['key']] ? 1 : 0,
                ], $gallery['key']);
                if ($albumId === 0) {
                    $result['errors'][] = $gallery['key'] . ': Album ließ sich nicht anlegen.';
                    continue;
                }
                $albums[$gallery['key']] = $albumId;
                $result['albums']++;
            }

            $imported = self::importedFiles($albumId);
            foreach ($gallery['files'] as $file) {
                if (isset($imported[$file])) {
                    continue;
                }
                if (microtime(true) - $start > $budgetSeconds) {
                    $result['done'] = false;
                    $result['remaining']++;
                    continue;
                }
                $id = Albums::addPicture($albumId, $base . '/' . $gallery['key'] . '/' . $file, '', $file);
                if (is_string($id)) {
                    // Tried again on the next run; one run never loops over it
                    $result['errors'][] = $gallery['key'] . '/' . $file . ': ' . $id;
                    continue;
                }
                $result['pictures']++;
                if ($file === $gallery['cover']) {
                    Db::update(Albums::ALBUM, $albumId, ['cover' => $id]);
                }
            }
        }

        return $result;
    }
}
