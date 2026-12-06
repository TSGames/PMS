<?php

namespace Pms\Modules\Galerie;

/**
 * Admin endpoints (logged in, CSRF token checked by the kernel).
 *
 * upload: one picture per request (album, file "bild"). The browser has
 * usually shrunk it already (galerie-admin.js); the server encodes it anew
 * either way, so the limits hold for every client.
 */
final class Api
{
    public static function upload(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            self::send(['error' => 'Nur POST'], 405);
        }

        $album = (int)($_POST['album'] ?? 0);
        $file = $_FILES['bild'] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) {
            self::send(['error' => 'Das Bild ist nicht angekommen (zu groß?).'], 400);
        }

        // Faces counted in the browser before the upload; missing = rate later
        $faces = isset($_POST['faces']) && preg_match('/^\d{1,3}$/', (string)$_POST['faces']) === 1 ? (int)$_POST['faces'] : -1;
        $result = Albums::addPicture($album, (string)$file['tmp_name'], trim((string)($_POST['caption'] ?? '')), '', $faces);
        if (is_string($result)) {
            self::send(['error' => $result], 422);
        }

        $picture = Albums::picture($result);
        self::send([
            'ok' => true,
            'id' => $result,
            'bytes' => (int)($picture->bytes ?? 0),
            'faces' => (int)($picture->faces ?? -1),
            'thumb' => \Pms\Module\Registry::endpointUrl('galerie', 'bild', ['id' => $result, 't' => 1]),
        ]);
    }

    /** createAlbum: a new album from the share page (title, date, intern). */
    public static function createAlbum(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            self::send(['error' => 'Nur POST'], 405);
        }
        $title = trim((string)($_POST['title'] ?? ''));
        $date = (string)($_POST['date'] ?? '');
        if ($title === '') {
            self::send(['error' => 'Bitte einen Titel für das neue Album angeben.'], 422);
        }

        $id = Albums::save(0, [
            'title' => mb_substr($title, 0, 120),
            'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : '',
            'description' => '',
            'intern' => ($_POST['intern'] ?? '') === '1' ? 1 : 0,
        ]);
        $id > 0 ? self::send(['ok' => true, 'id' => $id]) : self::send(['error' => 'Das Album konnte nicht angelegt werden.'], 500);
    }

    /**
     * offen: pictures whose faces are not counted yet, for the browser to
     * analyse (public/galerie-faces.js). GET, optional album.
     */
    public static function unrated(): void
    {
        $album = (int)($_GET['album'] ?? 0);
        $items = [];
        foreach (Albums::unrated($album, 20) as $picture) {
            $items[] = ['id' => (int)$picture->id, 'url' => View::imageUrl($picture, false)];
        }
        self::send(['total' => Albums::unratedCount($album), 'items' => $items]);
    }

    /** bewertung: the counted faces of one picture (POST id, faces; -2 = failed). */
    public static function rate(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            self::send(['error' => 'Nur POST'], 405);
        }
        $picture = Albums::picture((int)($_POST['id'] ?? 0));
        if ($picture === null) {
            self::send(['error' => 'Das Bild gibt es nicht.'], 404);
        }
        self::send(['ok' => true, 'score' => Albums::rate($picture, (int)($_POST['faces'] ?? -2))]);
    }

    /** Quality of the JPEGs in a ZIP: a little above the stored WebP, no visible extra loss. */
    private const ZIP_JPEG_QUALITY = 80;

    /**
     * zip: an album (GET album) or the pictures ticked in it (POST album,
     * select[]) as JPEGs in a ZIP file.
     *
     * Only the stored pictures exist (the originals are not kept), so a
     * JPEG cannot be better than they are; quality 80 keeps the conversion
     * from adding visible loss. JPEGs are stored in the ZIP
     * without compression - they do not get smaller anyway.
     */
    public static function zip(): void
    {
        $album = Albums::find((int)($_POST['album_id'] ?? $_GET['album'] ?? 0));
        if ($album === null) {
            self::plain('Das Album gibt es nicht.', 404);
        }
        $pictures = Albums::pictures((int)$album->id);
        $suffix = '';
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            $chosen = array_map('intval', (array)($_POST['select'] ?? []));
            $pictures = array_values(array_filter($pictures, static fn(object $p): bool => in_array((int)$p->id, $chosen, true)));
            $suffix = '-auswahl';
            if ($pictures === []) {
                self::plain('Bitte zuerst die Bilder markieren, die in die ZIP-Datei sollen.', 400);
            }
        }
        if ($pictures === [] || !class_exists(\ZipArchive::class)) {
            self::plain($pictures === [] ? 'Das Album enthält keine Bilder.' : 'Der Server kann keine ZIP-Dateien erzeugen.', 400);
        }

        @set_time_limit(300);
        $file = tempnam(sys_get_temp_dir(), 'pms-galerie-');
        $zip = new \ZipArchive();
        if ($file === false || $zip->open($file, \ZipArchive::OVERWRITE) !== true) {
            self::plain('Die ZIP-Datei ließ sich nicht anlegen.', 500);
        }

        $number = 0;
        $width = max(2, strlen((string)count($pictures)));
        foreach ($pictures as $picture) {
            $content = @file_get_contents(Albums::path($picture));
            $image = $content === false ? false : @imagecreatefromstring($content);
            if ($image === false) {
                continue;
            }
            ob_start();
            imagejpeg($image, null, self::ZIP_JPEG_QUALITY);
            $jpeg = (string)ob_get_clean();

            $number++;
            $caption = self::fileName((string)$picture->caption);
            $name = str_pad((string)$number, $width, '0', STR_PAD_LEFT) . ($caption !== '' ? ' ' . $caption : '') . '.jpg';
            $zip->addFromString($name, $jpeg);
            $zip->setCompressionName($name, \ZipArchive::CM_STORE);
        }
        $zip->close();

        $download = (self::fileName((string)$album->title) ?: 'album') . $suffix . '.zip';
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/zip');
        header('Content-Length: ' . (string)filesize($file));
        header('Content-Disposition: attachment; filename="' . (string)preg_replace('/[^A-Za-z0-9._ -]/', '_', $download) . '"; filename*=UTF-8\'\'' . rawurlencode($download));
        header('Cache-Control: no-store');
        readfile($file);
        @unlink($file);
        exit;
    }

    /** Text usable as a file name on every system. */
    private static function fileName(string $text): string
    {
        $text = (string)preg_replace('~[\\\\/:*?"<>|\x00-\x1F]+~u', ' ', $text);
        return mb_substr(trim((string)preg_replace('/\s+/u', ' ', $text), ' .'), 0, 80);
    }

    /** A short message instead of JSON: the download is opened as a page. */
    private static function plain(string $message, int $status): never
    {
        http_response_code($status);
        header('Content-Type: text/plain; charset=utf-8');
        echo $message;
        exit;
    }

    /** @param array<string, mixed> $payload */
    private static function send(array $payload, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}
