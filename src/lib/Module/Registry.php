<?php

namespace Pms\Module;

use Pms\Data\Db;

/**
 * The installed and the enabled modules.
 *
 * A module is installed when its directory exists below directory() - that
 * is where the installer puts it (from git). The directory lies outside the
 * webroot; what the browser needs is served by module_asset.php from the
 * module's public/ subdirectory.
 *
 * Enabling happens per website: the table "modules" lives in that site's
 * database. Only an enabled module gets its backend area, its placeholders
 * on the website and its classes loaded.
 *
 * The class deliberately has no dependency at load time: module_asset.php
 * includes it without the rest of the application.
 */
final class Registry
{
    /** @var array<string, Manifest>|null */
    private static ?array $installed = null;

    /** @var array<string, Manifest>|null */
    private static ?array $active = null;

    private static bool $autoloading = false;

    /** Where installed modules are stored. */
    public static function directory(): string
    {
        $configured = getenv('PMS_MODULES_DIR');
        return rtrim(is_string($configured) && $configured !== '' ? $configured : '/var/db/modules', '/');
    }

    /**
     * Where modules keep files of this website (uploaded pictures and the
     * like): outside the webroot, on the database volume, one directory per
     * site database and table prefix. Not created here.
     */
    public static function siteFilesDirectory(): string
    {
        global $db_databasename, $pms_db_prefix;
        $configured = getenv('PMS_FILES_DIR');
        $base = rtrim(is_string($configured) && $configured !== '' ? $configured : '/var/db/files', '/');
        $site = preg_replace('/[^A-Za-z0-9_-]/', '_', ((string)$db_databasename !== '' ? (string)$db_databasename : 'default') . (string)$pms_db_prefix);

        return $base . '/' . $site;
    }

    /** Files of one module on this website, see siteFilesDirectory(). */
    public static function filesDirectory(string $module): string
    {
        return self::siteFilesDirectory() . '/' . $module;
    }

    /** Ids double as directory name, table name part and address part. */
    public static function validId(string $id): bool
    {
        return preg_match('/^[a-z][a-z0-9_]{1,30}$/', $id) === 1;
    }

    /** @return array<string, Manifest> id => manifest, ordered by id */
    public static function installed(): array
    {
        if (self::$installed !== null) {
            return self::$installed;
        }

        self::$installed = [];
        foreach ((array)@scandir(self::directory()) as $entry) {
            if (!is_string($entry) || !self::validId($entry)) {
                continue;
            }
            $manifest = Manifest::load(self::directory() . '/' . $entry);
            if ($manifest !== null) {
                self::$installed[$entry] = $manifest;
            }
        }

        return self::$installed;
    }

    /** @return array<string, Manifest> The modules enabled for this website */
    public static function active(): array
    {
        if (self::$active !== null) {
            return self::$active;
        }

        self::$active = [];
        $installed = self::installed();
        if ($installed === []) {
            return self::$active;
        }

        foreach (Db::select('SELECT id FROM ' . Db::table('modules') . ' WHERE active = 1 ORDER BY id') as $row) {
            if (isset($installed[(string)$row->id])) {
                self::$active[(string)$row->id] = $installed[(string)$row->id];
            }
        }

        return self::$active;
    }

    /** An enabled module, or null. */
    public static function find(string $id): ?Manifest
    {
        return self::active()[$id] ?? null;
    }

    /**
     * Makes the classes of enabled modules loadable. Both entry points call
     * this once the database is available.
     */
    public static function boot(): void
    {
        if (self::$autoloading) {
            return;
        }
        self::$autoloading = true;

        spl_autoload_register(static function (string $class): void {
            if (!str_starts_with($class, 'Pms\\Modules\\')) {
                return;
            }
            foreach (self::active() as $manifest) {
                $prefix = Manifest::namespaceFor($manifest->id);
                if (!str_starts_with($class, $prefix)) {
                    continue;
                }
                $file = $manifest->directory . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                if (is_file($file)) {
                    require $file;
                }
                return;
            }
        });
    }

    /** Creates the table that records what is enabled. */
    public static function ensureTable(): void
    {
        Db::execute(
            'CREATE TABLE IF NOT EXISTS ' . Db::table('modules')
            . ' (id TEXT PRIMARY KEY, active INTEGER NOT NULL DEFAULT 0, version TEXT)'
        );
    }

    /**
     * Enables a module for this website and creates its tables.
     *
     * schema.sql only contains statements that are safe to repeat
     * (CREATE TABLE IF NOT EXISTS) - they run on every activation and again
     * after every update.
     */
    public static function activate(string $id): bool
    {
        self::forget();
        $manifest = self::installed()[$id] ?? null;
        if ($manifest === null) {
            return false;
        }

        self::ensureTable();
        if (!self::runSchema($manifest)) {
            return false;
        }

        $saved = Db::execute(
            'INSERT INTO ' . Db::table('modules') . ' (id, active, version) VALUES (:id, 1, :version)'
            . ' ON CONFLICT(id) DO UPDATE SET active = 1, version = excluded.version',
            ['id' => $id, 'version' => $manifest->version]
        );
        self::forget();

        return $saved;
    }

    /** Disables a module. Its data stays. */
    public static function deactivate(string $id): void
    {
        self::ensureTable();
        Db::execute('UPDATE ' . Db::table('modules') . ' SET active = 0 WHERE id = :id', ['id' => $id]);
        self::forget();
    }

    /** Runs a module's schema.sql. */
    public static function runSchema(Manifest $manifest): bool
    {
        $file = $manifest->directory . '/schema.sql';
        if (!is_file($file)) {
            return true;
        }

        global $pms_db_prefix;
        $sql = str_replace('{prefix}', (string)$pms_db_prefix, (string)file_get_contents($file));
        // Strip comment lines first: a semicolon inside a comment would
        // otherwise tear the split into statements apart
        $sql = (string)preg_replace('/^\s*--.*$/m', '', $sql);

        foreach (explode(';', $sql) as $statement) {
            $statement = trim($statement);
            if ($statement === '' || Db::execute($statement)) {
                continue;
            }
            // SQLite has no "ADD COLUMN IF NOT EXISTS": a column added in a
            // later version fails with "duplicate column name" on every run
            // after the first, and on fresh installs whose CREATE TABLE
            // already has it. That is the expected, repeatable outcome.
            if (preg_match('/^ALTER\s+TABLE\s+\S+\s+ADD\s+COLUMN\b/i', $statement) === 1
                && str_contains(Db::lastError(), 'duplicate column name')) {
                continue;
            }
            return false;
        }
        return true;
    }

    /** Forgets what was read - after installing, removing or toggling. */
    public static function forget(): void
    {
        self::$installed = null;
        self::$active = null;
    }

    /**
     * Puts the output of modules in place of their placeholders.
     *
     * The text still passes through make_dynamic() afterwards, which executes
     * [php] blocks. So that maintained data (a name, a place) can never become
     * such a block, no square bracket leaves a module.
     */
    public static function replacePlaceholders(string $content): string
    {
        if (!str_contains($content, '#')) {
            return $content;
        }

        foreach (self::active() as $manifest) {
            foreach ($manifest->placeholders as $placeholder => [$class, $method]) {
                if (!str_contains($content, $placeholder)) {
                    continue;
                }
                $content = str_replace($placeholder, self::render($class, $method) ?? '', $content);
            }

            // Fixed placeholders first, so "#termine_liste#" is never read as
            // the pattern "termine_" with the argument "liste"
            foreach ($manifest->placeholderPatterns as $prefix => [$class, $method]) {
                if (!str_contains($content, '#' . $prefix)) {
                    continue;
                }
                $content = (string)preg_replace_callback(
                    '/#' . preg_quote($prefix, '/') . '([a-z0-9_]+)#/',
                    static fn(array $match): string => self::render($class, $method, $match[1]) ?? $match[0],
                    $content
                );
            }
        }

        return $content;
    }

    /** Output of a placeholder; null keeps the placeholder text. */
    private static function render(string $class, string $method, string ...$arguments): ?string
    {
        try {
            if (!is_callable([$class, $method])) {
                return null;
            }
            $output = $class::$method(...$arguments);
            return $output === null ? null : str_replace('[', '&#91;', (string)$output);
        } catch (\Throwable $error) {
            error_log('PMS module placeholder failed: ' . $error->getMessage());
            return '';
        }
    }

    /** Stylesheets and scripts of the enabled modules, for the head of the website. */
    public static function frontendHead(): string
    {
        $html = '';
        foreach (self::active() as $manifest) {
            foreach ($manifest->styles as $file) {
                $html .= '<link rel="stylesheet" type="text/css" href="' . self::assetUrl($manifest, $file) . '">' . "\n";
            }
            foreach ($manifest->scripts as $file) {
                $html .= '<script defer src="' . self::assetUrl($manifest, $file) . '"></script>' . "\n";
            }
        }
        return $html;
    }

    /**
     * Runs an endpoint of an enabled module (see Manifest: endpoints,
     * admin_endpoints). False if there is no such endpoint - the caller
     * answers with 404 then. Access checks are the caller's job.
     */
    public static function runEndpoint(string $module, string $name, bool $admin): bool
    {
        $manifest = self::validId($module) ? self::find($module) : null;
        if ($manifest === null) {
            return false;
        }
        $target = ($admin ? $manifest->adminEndpoints : $manifest->endpoints)[$name] ?? null;
        if ($target === null || !is_callable($target)) {
            return false;
        }

        [$class, $method] = $target;
        $class::$method();
        return true;
    }

    /**
     * Runs the periodic job of every enabled module (manifest "cron"). A
     * failing job is logged and never stops the others.
     *
     * @return list<string> ids of the modules whose job ran
     */
    public static function runCron(int $now): array
    {
        $ran = [];
        foreach (self::active() as $id => $manifest) {
            if ($manifest->cron === null || !is_callable($manifest->cron)) {
                continue;
            }
            try {
                [$class, $method] = $manifest->cron;
                $class::$method($now);
                $ran[] = $id;
            } catch (\Throwable $error) {
                error_log('PMS module cron failed (' . $id . '): ' . $error->getMessage());
            }
        }
        return $ran;
    }

    /**
     * Address of a public endpoint, not escaped.
     *
     * @param array<string, string|int> $params
     */
    public static function endpointUrl(string $module, string $name, array $params = []): string
    {
        return \Pms\Support\Url::asset('module.php') . '?' . http_build_query(['m' => $module, 'e' => $name] + $params);
    }

    /** Address of an admin endpoint, not escaped. */
    public static function adminEndpointUrl(string $module, string $name): string
    {
        return \Pms\Support\Url::base() . '/admin/modul/' . $module . '/' . $name;
    }

    /** Address of a file from public/, escaped for use in an attribute. */
    public static function assetUrl(Manifest $manifest, string $file): string
    {
        $query = http_build_query(['m' => $manifest->id, 'f' => $file, 'v' => $manifest->version]);
        return htmlspecialchars(\Pms\Support\Url::asset('module_asset.php') . '?' . $query, ENT_QUOTES, 'UTF-8');
    }
}
