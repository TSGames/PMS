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

    /** @param array<string, mixed> $payload */
    private static function send(array $payload, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}
