<?php

namespace Pms\Module;

/**
 * What a module declares about itself (module.php in its directory).
 *
 * module.php returns an array:
 *
 *     return [
 *         'id' => 'mitglieder',            // same as the directory name
 *         'name' => 'Mitgliederverwaltung',
 *         'version' => '1.0.0',
 *         'description' => '…',
 *         'icon' => 'users',               // icon from View\Icons
 *         'controller' => Backend::class,  // backend area, optional
 *         'placeholders' => ['#mitglieder#' => [View::class, 'all']],
 *         // A placeholder with a variable part: "#probenplan_chor#" calls
 *         // View::summary('chor'). A method returning null leaves the
 *         // placeholder as it is (for example an unknown group).
 *         'placeholder_patterns' => ['probenplan_' => [View::class, 'summary']],
 *         'styles' => ['mitglieder.css'],  // from public/, for the website
 *         'scripts' => [],
 *         // Addresses of their own, for output without page frame (an
 *         // image, JSON, a calendar file). Public ones answer at
 *         // module.php?m=<id>&e=<name>, admin ones at
 *         // /admin/modul/<id>/<name> for logged-in users with a valid
 *         // CSRF token on POST. The method sends headers and output itself.
 *         'endpoints' => ['bild' => [Front::class, 'image']],
 *         'admin_endpoints' => ['upload' => [Api::class, 'upload']],
 *         // Called by cron.php every 15 minutes (see entrypoint.sh) for every
 *         // site with the module enabled. It decides itself whether
 *         // something is due and must be safe to run any number of times.
 *         'cron' => [Reminders::class, 'run'],
 *         // Section on the page for pictures shared from a phone (share
 *         // target): returns HTML or null; its script receives the files
 *         // through the event "pms-shared-files" (see js/admin-share.js)
 *         'share' => [Share::class, 'render'],
 *         // What the module needs from the PMS core ("Class::method" or
 *         // "Class"): the installer refuses a version the running core
 *         // cannot serve, instead of letting its pages break
 *         'requires' => ['Pms\\Support\\ImageShrink::encode'],
 *     ];
 *
 * Classes of a module live under src/ in the namespace
 * Pms\Modules\<Name>\ - for "mitglieder" that is Pms\Modules\Mitglieder\.
 */
final class Manifest
{
    /**
     * @param array<string, array{0: string, 1: string}> $placeholders
     * @param array<string, array{0: string, 1: string}> $placeholderPatterns prefix => target
     * @param list<string> $styles
     * @param list<string> $scripts
     * @param array<string, array{0: string, 1: string}> $endpoints name => target, public
     * @param array<string, array{0: string, 1: string}> $adminEndpoints name => target, logged in only
     * @param array{0: string, 1: string}|null $share Section of the share page
     * @param array{0: string, 1: string}|null $cron Periodic job, see runCron()
     */
    private function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $version,
        public readonly string $description,
        public readonly string $icon,
        public readonly string $directory,
        public readonly string $controller,
        public readonly array $placeholders,
        public readonly array $placeholderPatterns,
        public readonly array $styles,
        public readonly array $scripts,
        public readonly array $endpoints = [],
        public readonly array $adminEndpoints = [],
        public readonly ?array $share = null,
        public readonly ?array $cron = null,
    ) {
    }

    /** Reads module.php; null if the directory is not a valid module. */
    public static function load(string $directory): ?self
    {
        $file = $directory . '/module.php';
        $id = basename($directory);
        if (!Registry::validId($id) || !is_file($file)) {
            return null;
        }

        // Own scope: module.php sees no variables from here
        $data = (static fn(string $path): mixed => require $path)($file);
        if (!is_array($data) || ($data['id'] ?? '') !== $id) {
            return null;
        }

        $namespace = self::namespaceFor($id);

        $controller = (string)($data['controller'] ?? '');
        if ($controller !== '' && !str_starts_with($controller, $namespace)) {
            $controller = '';
        }

        $placeholders = self::targets($data['placeholders'] ?? [], '/^#[a-z0-9_]+#$/', $namespace);
        $patterns = self::targets($data['placeholder_patterns'] ?? [], '/^[a-z][a-z0-9_]*_$/', $namespace);
        $endpoints = self::targets($data['endpoints'] ?? [], '/^[a-z][a-z0-9_]{0,30}$/', $namespace);
        $adminEndpoints = self::targets($data['admin_endpoints'] ?? [], '/^[a-z][a-z0-9_]{0,30}$/', $namespace);

        return new self(
            $id,
            (string)($data['name'] ?? $id),
            (string)($data['version'] ?? '0'),
            (string)($data['description'] ?? ''),
            (string)($data['icon'] ?? 'info'),
            $directory,
            $controller,
            $placeholders,
            $patterns,
            self::assetNames($data['styles'] ?? [], 'css'),
            self::assetNames($data['scripts'] ?? [], 'js'),
            $endpoints,
            $adminEndpoints,
            self::targets(['share' => $data['share'] ?? null], '/^share$/', $namespace)['share'] ?? null,
            self::targets(['cron' => $data['cron'] ?? null], '/^cron$/', $namespace)['cron'] ?? null,
        );
    }

    /**
     * Entries "key => [class, method]" whose key matches the pattern and
     * whose class lies in the module's own namespace; the rest is dropped.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private static function targets(mixed $entries, string $keyPattern, string $namespace): array
    {
        $result = [];
        foreach ((array)$entries as $key => $target) {
            if (
                is_string($key) && preg_match($keyPattern, $key) === 1
                && is_array($target) && count($target) === 2
                && is_string($target[0] ?? null) && is_string($target[1] ?? null)
                && str_starts_with($target[0], $namespace)
            ) {
                $result[$key] = [$target[0], $target[1]];
            }
        }
        return $result;
    }

    /**
     * Core features listed under "requires" in a module.php that this PMS
     * does not have.
     *
     * @return list<string>
     */
    public static function missingCore(string $directory): array
    {
        $file = $directory . '/module.php';
        if (!is_file($file)) {
            return [];
        }
        $data = (static fn(string $path): mixed => require $path)($file);
        $missing = [];
        foreach ((array)(is_array($data) ? ($data['requires'] ?? []) : []) as $feature) {
            if (!is_string($feature)) {
                continue;
            }
            [$class, $method] = array_pad(explode('::', $feature, 2), 2, '');
            $present = $method === '' ? class_exists($class) : method_exists($class, $method);
            if (!$present) {
                $missing[] = $feature;
            }
        }
        return $missing;
    }

    /** Namespace of a module's classes, with trailing separator. */
    public static function namespaceFor(string $id): string
    {
        return 'Pms\\Modules\\' . str_replace(' ', '', ucwords(str_replace('_', ' ', $id))) . '\\';
    }

    /** @return list<string> */
    private static function assetNames(mixed $names, string $extension): array
    {
        $result = [];
        foreach ((array)$names as $name) {
            if (is_string($name) && preg_match('/^[a-z0-9_-]+\.' . $extension . '$/', $name) === 1) {
                $result[] = $name;
            }
        }
        return $result;
    }
}
