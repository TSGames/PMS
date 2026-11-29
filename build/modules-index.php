<?php
/**
 * Writes modules/index.json: every module in modules/ with its name,
 * version and the SHA-256 checksum of each of its files.
 *
 * The backend installs modules from this index (Pms\Module\Installer) and
 * refuses any file whose checksum differs. Run this after every change to
 * a module and commit the result; tests/unit/ModuleIndexTest.php fails if
 * the index is out of date.
 *
 *     php build/modules-index.php           # write the index
 *     php build/modules-index.php --print   # print it instead
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

/** @return array{modules: list<array<string, mixed>>} */
function pms_modules_index(string $root): array
{
    $modules = [];
    foreach ((array)scandir($root) as $id) {
        $directory = $root . '/' . $id;
        if (!is_string($id) || $id[0] === '.' || !is_file($directory . '/module.php')) {
            continue;
        }
        $manifest = require $directory . '/module.php';

        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $files[str_replace('\\', '/', substr($file->getPathname(), strlen($directory) + 1))] = hash_file('sha256', $file->getPathname());
        }
        ksort($files);

        $modules[] = [
            'id' => $id,
            'name' => (string)($manifest['name'] ?? $id),
            'version' => (string)($manifest['version'] ?? '0'),
            'description' => (string)($manifest['description'] ?? ''),
            'files' => $files,
        ];
    }
    return ['modules' => $modules];
}

if (realpath($argv[0] ?? '') === __FILE__) {
    $root = dirname(__DIR__) . '/modules';
    $json = json_encode(pms_modules_index($root), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    in_array('--print', $argv, true) ? print($json) : file_put_contents($root . '/index.json', $json);
}
