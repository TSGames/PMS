<?php

namespace Pms\Backend\Http;

use Pms\Support\Url;

/**
 * Adressen des Backends.
 *
 * Jeder Bereich hat einen sprechenden Pfad. Die frühere Form
 * admin.php?action=cat bleibt als Weiterleitung erhalten, damit
 * Lesezeichen und Verweise aus Inhalten gültig bleiben.
 */
final class Routes
{
    /** Aktion => Pfad (ohne Basispfad einer Unterverzeichnis-Installation) */
    private const PATHS = [
        'home' => '/admin',
        'config' => '/admin/einstellungen',
        'menu' => '/admin/menue',
        'user' => '/admin/benutzer',
        'cat' => '/admin/kategorien',
        'subcat' => '/admin/unterkategorien',
        'item' => '/admin/inhalte',
        'item_restore' => '/admin/inhalte/wiederherstellen',
        'item_recover' => '/admin/inhalte/versionen',
        'var' => '/admin/variablen',
        'poll' => '/admin/umfragen',
        'bans' => '/admin/sperrungen',
        'events' => '/admin/ereignisse',
        'backup' => '/admin/sicherungen',
        'activity' => '/admin/status',
        'logout' => '/admin/abmelden',
        'load_last' => '/admin/fortsetzen',
        'update' => '/admin/aktualisierung',
        'modules' => '/admin/module',
        'xlsx_import_ajax' => '/admin/api/xlsx-import',
        'crop_image_ajax' => '/admin/api/bild-zuschneiden',
        'options_ajax' => '/admin/api/auswahl',
        'image_ajax' => '/admin/api/bilder',
        'share_target' => '/admin/teilen',
        'share_landing' => '/admin/geteiltes-bild',
        'weekly_report' => '/admin/wochenbericht',
        'push_ajax' => '/admin/api/push',
    ];

    /** Pfad des Einstiegsskripts, das die Module anzeigt. */
    public const MODULE_PATH = '/admin/modul/{modul}';

    /** Endpoint of a module for logged-in users (Manifest: admin_endpoints). */
    public const MODULE_ENDPOINT_PATH = '/admin/modul/{modul}/{endpoint}';

    /** Is this request aimed at a module endpoint? */
    public static function isModuleEndpoint(): bool
    {
        $path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        $prefix = self::basePath() . '/admin/modul/';

        return str_starts_with($path, $prefix)
            && preg_match('#^[a-z][a-z0-9_]*/[a-z][a-z0-9_]*$#', substr($path, strlen($prefix))) === 1;
    }

    /** Die frühere Adresse; beantwortet alte Verweise. */
    public const LEGACY_PATH = '/admin.php';

    /** @return array<string, string> */
    public static function all(): array
    {
        return self::PATHS;
    }

    public static function has(string $action): bool
    {
        return isset(self::PATHS[$action]);
    }

    /** Pfad einer Aktion, inklusive Basispfad. */
    public static function path(string $action): string
    {
        $module = self::moduleOf($action);
        if ($module !== '') {
            return self::basePath() . '/admin/modul/' . $module;
        }

        return self::basePath() . (self::PATHS[$action] ?? self::PATHS['home']);
    }

    /** Prefix of the action under which a module's area runs. */
    public const MODULE_ACTION_PREFIX = 'mod_';

    /**
     * Module id for an action such as "mod_mitglieder" - empty if the action
     * belongs to no enabled module with an area of its own.
     */
    public static function moduleOf(string $action): string
    {
        if (!str_starts_with($action, self::MODULE_ACTION_PREFIX)) {
            return '';
        }
        $id = substr($action, strlen(self::MODULE_ACTION_PREFIX));
        $manifest = \Pms\Module\Registry::find($id);

        return $manifest !== null && $manifest->controller !== '' ? $id : '';
    }

    /**
     * Vollstaendige Adresse einer Aktion, mit Parametern.
     *
     * Das Frontend verweist an einigen Stellen ins Backend ("Bearbeiten").
     * Diese Verweise muessen absolut sein: Unter einer sprechenden Adresse
     * wie /content/probenplan.html zeigt ein relatives "admin.php?..." auf
     * /content/admin.php und damit ins Leere.
     *
     * @param array<string, string|int> $params
     */
    public static function url(string $action, array $params = []): string
    {
        $path = self::path($action);

        return $params === [] ? $path : $path . '?' . http_build_query($params);
    }

    /** Aktion zu einem Pfad, oder eine leere Zeichenkette. */
    public static function actionFor(string $path): string
    {
        $path = '/' . trim(substr($path, strlen(self::basePath())), '/');
        $found = array_search($path, self::PATHS, true);
        if (is_string($found)) {
            return $found;
        }

        // Area of a module: /admin/modul/<id>
        if (preg_match('#^/admin/modul/([a-z][a-z0-9_]*)$#', $path, $match) === 1) {
            $action = self::MODULE_ACTION_PREFIX . $match[1];
            return self::moduleOf($action) !== '' ? $action : '';
        }

        return '';
    }

    /**
     * Die Aktion der laufenden Anfrage - aus dem Pfad, ersatzweise aus dem
     * Parameter "action" der alten Adressform.
     */
    public static function currentAction(string $default = 'home'): string
    {
        $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
        $path = parse_url($uri, PHP_URL_PATH);

        if (is_string($path)) {
            $action = self::actionFor($path);
            if ($action !== '') {
                return $action;
            }
        }

        $legacy = $_POST['action'] ?? $_GET['action'] ?? '';
        if (is_string($legacy) && (self::has($legacy) || self::moduleOf($legacy) !== '')) {
            return $legacy;
        }

        return $default;
    }

    /** Das über ?modul= oder /admin/modul/… gewählte Modul. */
    public static function currentModule(): string
    {
        $path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        $prefix = self::basePath() . '/admin/modul/';

        if (str_starts_with($path, $prefix)) {
            // /admin/modul/<id>/<endpoint> belongs to the module <id>
            return explode('/', trim(substr($path, strlen($prefix)), '/'))[0];
        }

        $legacy = $_GET['modul'] ?? '';
        return is_string($legacy) ? $legacy : '';
    }

    /** Basispfad der Installation; teilen sich Frontend und Backend. */
    public static function basePath(): string
    {
        return Url::base();
    }

    /** Basis für relative Verweise im HTML-Kopf. */
    public static function baseHref(): string
    {
        return Url::baseHref();
    }
}
