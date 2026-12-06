<?php

namespace Pms\Support;

/**
 * Anmeldung und Rechte im Backend.
 *
 * Kapselt die Sitzungslogik, die bisher offen in admin.php stand:
 * Anmeldung per Formular oder Cookie, Abmeldung, Wiederaufnahme
 * abgebrochener Vorgänge und die Prüfung der Berechtigungsstufe.
 */
final class Auth
{
    /** Benutzertypen */
    public const TYPE_USER = 0;
    public const TYPE_MODERATOR = 1;
    public const TYPE_ADMIN = 2;
    public const TYPE_SUPERADMIN = 3;

    /** Ab dieser Stufe ist das Backend zugänglich. */
    public const BACKEND_MINIMUM = self::TYPE_ADMIN;

    private static ?object $user = null;

    /**
     * Verarbeitet Abmeldung, Formular- und Cookie-Anmeldung.
     * Muss vor jeder Ausgabe laufen, weil Cookies gesetzt werden.
     *
     * @param string $action Die aufgelöste Aktion der Anfrage. Sie kommt von
     *                       außen, weil Frontend und Backend sie
     *                       unterschiedlich ermitteln.
     */
    public static function handleRequest(string $action = ''): void
    {
        $cookieDomain = $GLOBALS['cookie_domain'] ?? '';

        if ($action === 'logout') {
            delete_sessions();
            Flash::success('Logout erfolgreich!');
            return;
        }

        $viaForm = Request::submitted('login');
        $viaCookie = !empty($_COOKIE['login_id']) && !empty($_COOKIE['login_pw']);

        if (!$viaForm && !$viaCookie) {
            return;
        }

        if ($viaForm) {
            $result = do_login(Request::string('login_name'), Request::text('login_password'), self::TYPE_MODERATOR);
        } else {
            $name = from_db('user', (int)$_COOKIE['login_id'], 'name');
            $result = do_login($name, $_COOKIE['login_pw'], self::TYPE_MODERATOR, 0);
        }

        // Moderators only get in with rights for at least one module
        if (is_array($result) && (int)$result[2] < self::BACKEND_MINIMUM && \Pms\Module\Access::modulesOf((int)$result[3]) === []) {
            delete_sessions();
            self::$user = null;
            $result = 4;
        }

        if (!is_array($result)) {
            setcookie('login_id', '', time() - 3600, '/', $cookieDomain);
            setcookie('login_pw', '', time() - 3600, '/', $cookieDomain);
            if ($viaForm) {
                Flash::error(self::loginErrorMessage((int)$result));
            }
            return;
        }

        setcookie('login_id', (string)$result[3], time() + 60 * 60 * 24 * 1000, '/', $cookieDomain);
        if (Request::checkbox('save_login')) {
            // Kein Passwort-Hash mehr im Cookie, sondern ein daran gebundenes
            // Token - siehe remember_token() in functions_user.php.
            setcookie('login_pw', remember_token((int)$result[3], (string)$result[1]), time() + 60 * 60 * 24 * 1000, '/', $cookieDomain);
        }

        // Vorgang, der bei der letzten Abmeldung offen blieb, kann fortgesetzt werden
        $GLOBALS['set_reloadable'] = reload_all(0);
        $_SESSION['reload_check'] = 1;
    }

    /**
     * Nimmt einen bei der letzten Abmeldung gespeicherten Vorgang wieder auf.
     *
     * @param string $action Die aufgelöste Aktion der Anfrage
     */
    public static function resumePendingAction(string $action = ''): void
    {
        if ($action === 'load_last') {
            unset($_SESSION['reload_check']);
            reload_all(1);
            return;
        }
        if ((int)($_SESSION['reload_check'] ?? 0) >= 2) {
            unset($_SESSION['reload_check']);
            reload_all(-1);
            return;
        }
        if (!empty($_SESSION['reload_check'])) {
            $_SESSION['reload_check']++;
        }
    }

    public static function isLoggedIn(): bool
    {
        return (int)($_SESSION['pmsglobal'] ?? 0) === 1 && self::userType() >= self::BACKEND_MINIMUM;
    }

    /**
     * A moderator who may maintain some modules (Module\Access). Gets into
     * the backend, but only into those modules - isLoggedIn() stays false,
     * so every other area and every core endpoint remains closed.
     */
    public static function isModuleUser(): bool
    {
        return (int)($_SESSION['pmsglobal'] ?? 0) === 1 && self::userType() === self::TYPE_MODERATOR && self::moduleIds() !== [];
    }

    /** May the user enter the backend at all (an administrator or a module user)? */
    public static function hasBackendAccess(): bool
    {
        return self::isLoggedIn() || self::isModuleUser();
    }

    /** May the user maintain this module? Administrators may maintain all. */
    public static function mayUseModule(string $module): bool
    {
        if (self::isLoggedIn()) {
            return true;
        }
        return (int)($_SESSION['pmsglobal'] ?? 0) === 1 && self::userType() === self::TYPE_MODERATOR
            && in_array($module, self::moduleIds(), true);
    }

    /** @var array<int, list<string>> */
    private static array $modules = [];

    /** @return list<string> the modules of the logged-in moderator */
    public static function moduleIds(): array
    {
        $id = self::userId();
        return self::$modules[$id] ??= \Pms\Module\Access::modulesOf($id);
    }

    /** Beendet die Sitzung, wenn die Rechte nicht (mehr) ausreichen. */
    public static function enforceBackendAccess(): void
    {
        if (self::userId() > 0 && self::userType() < self::BACKEND_MINIMUM && !self::isModuleUser()) {
            delete_sessions();
            self::$user = null;
        }
    }

    public static function userId(): int
    {
        return (int)($_SESSION['userid'] ?? 0);
    }

    public static function userType(): int
    {
        $user = self::user();
        return $user === null ? -1 : (int)$user->typ;
    }

    public static function userName(): string
    {
        $user = self::user();
        return $user === null ? '' : (string)$user->name;
    }

    /** Hat der angemeldete Benutzer mindestens diese Stufe? */
    public static function atLeast(int $level): bool
    {
        return self::userType() >= $level;
    }

    public static function isSuperAdmin(): bool
    {
        return self::atLeast(self::TYPE_SUPERADMIN);
    }

    /** Der angemeldete Benutzer, frisch aus der Datenbank. */
    public static function user(): ?object
    {
        $id = self::userId();
        if ($id === 0) {
            return null;
        }
        if (self::$user === null || (int)self::$user->id !== $id) {
            self::$user = \Pms\Data\Db::first(
                'SELECT * FROM ' . \Pms\Data\Db::table('user') . ' WHERE id = :id',
                ['id' => $id]
            );
        }
        return self::$user;
    }

    /** Vergisst den zwischengespeicherten Benutzer (nach Änderungen). */
    public static function forget(): void
    {
        self::$user = null;
        self::$modules = [];
    }

    private static function loginErrorMessage(int $code): string
    {
        return match ($code) {
            1 => 'Benutzer existiert nicht!',
            2 => 'Passwort ist ungültig!',
            3 => 'Der Benutzer ist gesperrt!',
            4 => 'Ihre Berechtigungen sind zu niedrig!',
            default => 'Anmeldung fehlgeschlagen!',
        };
    }
}
