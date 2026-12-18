<?php

namespace Pms\Modules\Galerie;

use Pms\Data\Db;
use Pms\Support\Url;

/**
 * Public endpoints: pictures (module.php?m=galerie&e=bild&id=…) and the
 * access code (module.php?m=galerie&e=zugang, also the QR link).
 */
final class Front
{
    /** Sends a picture or its thumbnail (t=1); 404 for anything not visible. */
    public static function image(): void
    {
        $picture = Albums::picture((int)($_GET['id'] ?? 0));
        $album = $picture !== null ? Albums::find((int)$picture->album) : null;
        $thumb = ($_GET['t'] ?? '') === '1';

        // Internal albums do not exist for visitors without access: 404, not 403
        if ($picture === null || $album === null || ((int)$album->intern === 1 && !Access::canSeeInternal())) {
            self::notFound();
            return;
        }

        $path = Albums::path($picture, $thumb);
        if (!is_file($path)) {
            self::notFound();
            return;
        }

        // The session start sent "no-cache" headers; a picture never changes
        // under its address (a new upload gets a new id)
        header_remove('Pragma');
        header_remove('Expires');
        header('Content-Type: ' . ((string)$picture->ext === 'webp' ? 'image/webp' : 'image/jpeg'));
        header('X-Content-Type-Options: nosniff');
        header('Content-Length: ' . (string)filesize($path));
        header((int)$album->intern === 1
            ? 'Cache-Control: private, max-age=86400'
            : 'Cache-Control: public, max-age=31536000, immutable');

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        readfile($path);
    }

    /**
     * Checks the access code (GET from the QR link, POST from the form on
     * the gallery page) and returns to the gallery without the code in the
     * address.
     */
    public static function access(): void
    {
        $code = $_POST['code'] ?? $_GET['code'] ?? '';
        $target = self::target($_POST['ziel'] ?? $_GET['ziel'] ?? '');

        if (($_POST['abmelden'] ?? '') !== '') {
            Access::revoke();
            self::redirect($target);
            return;
        }

        // The browser hands back what it kept (localStorage) after the cookie was lost
        $token = $_POST['token'] ?? '';
        if (is_string($token) && $token !== '') {
            if (!Access::restore($token)) {
                $target .= (str_contains($target, '?') ? '&' : '?') . 'zugang=abgelaufen';
            }
            self::redirect($target);
            return;
        }

        $error = is_string($code) && $code !== ''
            ? Access::grant($code, (string)($_SERVER['REMOTE_ADDR'] ?? ''))
            : 'Bitte den Zugangscode eingeben.';

        if ($error !== '') {
            $target .= (str_contains($target, '?') ? '&' : '?') . 'zugang=fehler';
        }
        self::redirect($target);
    }

    /** Address of the page that shows #galerie#. */
    public static function galleryPage(): string
    {
        $item = (int)Albums::setting('page');
        if ($item <= 0) {
            $item = (int)Db::value(
                'SELECT id FROM ' . Db::table('item') . " WHERE content LIKE '%#galerie#%' ORDER BY visible DESC, id LIMIT 1"
            );
        }
        return Url::asset('index.php') . ($item > 0 ? '?item=' . $item : '');
    }

    /** Only paths on this site: no "//host", no scheme, no backslash. */
    private static function target(mixed $value): string
    {
        if (is_string($value) && preg_match('#^/(?![/\\\\])[^\\\\\s]*$#', $value) === 1) {
            // Never send the code or an earlier error back into the address
            return (string)preg_replace('/([?&])zugang=[^&]*(&|$)/', '$1', $value);
        }
        return self::galleryPage();
    }

    private static function redirect(string $target): void
    {
        header('Location: ' . rtrim($target, '?&'), true, 303);
    }

    private static function notFound(): void
    {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Not found';
    }
}
