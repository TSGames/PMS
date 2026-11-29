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

        $placeholders = [];
        foreach ((array)($data['placeholders'] ?? []) as $key => $target) {
            if (
                is_string($key) && preg_match('/^#[a-z0-9_]+#$/', $key) === 1
                && is_array($target) && count($target) === 2
                && is_string($target[0]) && is_string($target[1])
                && str_starts_with($target[0], $namespace)
            ) {
                $placeholders[$key] = [$target[0], $target[1]];
            }
        }

        $patterns = [];
        foreach ((array)($data['placeholder_patterns'] ?? []) as $prefix => $target) {
            if (
                is_string($prefix) && preg_match('/^[a-z][a-z0-9_]*_$/', $prefix) === 1
                && is_array($target) && count($target) === 2
                && is_string($target[0]) && is_string($target[1])
                && str_starts_with($target[0], $namespace)
            ) {
                $patterns[$prefix] = [$target[0], $target[1]];
            }
        }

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
        );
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
