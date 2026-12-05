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

        $result = Albums::addPicture($album, (string)$file['tmp_name'], trim((string)($_POST['caption'] ?? '')));
        if (is_string($result)) {
            self::send(['error' => $result], 422);
        }

        $picture = Albums::picture($result);
        self::send([
            'ok' => true,
            'id' => $result,
            'bytes' => (int)($picture->bytes ?? 0),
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

    /** @param array<string, mixed> $payload */
    private static function send(array $payload, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}
