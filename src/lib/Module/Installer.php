<?php

namespace Pms\Module;

/**
 * Fetches modules from git and stores them below Registry::directory().
 *
 * The source is the modules/ directory of the PMS repository. Its index.json
 * lists every offered module: id, name, version and the SHA-256 checksum of
 * each file (written by build/modules-index.php). The installer loads
 * index.json, then every file, and compares the checksums before anything
 * is put in place.
 *
 * A module is PHP code that runs on the server afterwards. Therefore:
 *   - The source is fixed (DEFAULT_SOURCE) and can only be changed through
 *     the server's environment (PMS_MODULES_SOURCE), never through a form.
 *   - Remote sources only over HTTPS, without redirects.
 *   - File names and types are restricted, size and count are limited.
 *   - Files are written to a staging directory; only when everything
 *     matches does it swap places with the previous version.
 */
final class Installer
{
    public const DEFAULT_SOURCE = 'https://raw.githubusercontent.com/TSGames/PMS/master/modules';

    // bin: weights of a model run in the browser (galerie: face detection)
    private const EXTENSIONS = ['php', 'sql', 'css', 'js', 'md', 'json', 'png', 'jpg', 'gif', 'webp', 'bin'];
    private const MAX_FILES = 200;
    // Room for such a model (about 6 MB); every file is checked against its SHA-256 anyway
    private const MAX_FILE_BYTES = 8 * 1048576;

    /** Where modules come from: an HTTPS address or a local directory. */
    public static function source(): string
    {
        $configured = getenv('PMS_MODULES_SOURCE');
        return rtrim(is_string($configured) && $configured !== '' ? $configured : self::DEFAULT_SOURCE, '/');
    }

    /**
     * The offered modules.
     *
     * @return array<string, array{id: string, name: string, version: string, description: string, files: array<string, string>}>
     * @throws \RuntimeException if the source is unreachable or invalid
     */
    public static function catalog(): array
    {
        $index = json_decode(self::fetch('index.json'), true);
        if (!is_array($index) || !is_array($index['modules'] ?? null)) {
            throw new \RuntimeException('Das Modulverzeichnis der Quelle ist ungültig.');
        }

        $catalog = [];
        foreach ($index['modules'] as $entry) {
            $id = is_array($entry) ? (string)($entry['id'] ?? '') : '';
            if (!Registry::validId($id) || !is_array($entry['files'] ?? null)) {
                continue;
            }
            $files = [];
            foreach ($entry['files'] as $path => $hash) {
                if (is_string($path) && is_string($hash)) {
                    $files[$path] = strtolower($hash);
                }
            }
            $catalog[$id] = [
                'id' => $id,
                'name' => (string)($entry['name'] ?? $id),
                'version' => (string)($entry['version'] ?? '0'),
                'description' => (string)($entry['description'] ?? ''),
                'files' => $files,
            ];
        }
        ksort($catalog);

        return $catalog;
    }

    /**
     * Installs a module or replaces it with the offered version.
     *
     * @throws \RuntimeException with a message for the user interface
     */
    public static function install(string $id): void
    {
        $entry = self::catalog()[$id] ?? null;
        if ($entry === null) {
            throw new \RuntimeException('Die Quelle bietet dieses Modul nicht an.');
        }

        $files = $entry['files'];
        if (!isset($files['module.php']) || count($files) > self::MAX_FILES) {
            throw new \RuntimeException('Die Dateiliste des Moduls ist ungültig.');
        }
        foreach (array_keys($files) as $path) {
            if (!self::validPath($path)) {
                throw new \RuntimeException('Unzulässiger Dateiname im Modul: ' . $path);
            }
        }

        $base = Registry::directory();
        if (!is_dir($base) && !@mkdir($base, 0755, true)) {
            throw new \RuntimeException('Das Modulverzeichnis lässt sich nicht anlegen.');
        }

        $staging = $base . '/.neu-' . $id . '-' . bin2hex(random_bytes(4));
        try {
            foreach ($files as $path => $hash) {
                $content = self::fetch($id . '/' . $path);
                if (!hash_equals($hash, hash('sha256', $content))) {
                    throw new \RuntimeException('Prüfsumme stimmt nicht: ' . $path);
                }
                $target = $staging . '/' . $path;
                if (!is_dir(dirname($target)) && !@mkdir(dirname($target), 0755, true)) {
                    throw new \RuntimeException('Verzeichnis lässt sich nicht anlegen: ' . dirname($path));
                }
                if (file_put_contents($target, $content) === false) {
                    throw new \RuntimeException('Datei lässt sich nicht schreiben: ' . $path);
                }
            }

            // Never put a version in place that the running core cannot serve
            $missing = Manifest::missingCore($staging);
            if ($missing !== []) {
                throw new \RuntimeException('Diese Fassung braucht ein neueres PMS. Bitte zuerst das Docker-Image aktualisieren'
                    . ' und dann das Modul erneut aktualisieren. (Es fehlt: ' . implode(', ', $missing) . ')');
            }

            $target = $base . '/' . $id;
            $previous = $base . '/.alt-' . $id . '-' . bin2hex(random_bytes(4));
            if (is_dir($target) && !@rename($target, $previous)) {
                throw new \RuntimeException('Die bisherige Fassung lässt sich nicht ersetzen.');
            }
            if (!@rename($staging, $target)) {
                if (is_dir($previous)) {
                    @rename($previous, $target);
                }
                throw new \RuntimeException('Das Modul lässt sich nicht an seinen Platz legen.');
            }
            self::removeDirectory($previous);
        } finally {
            self::removeDirectory($staging);
            Registry::forget();
        }
    }

    /** Removes a module's files. Its data in the database stays. */
    public static function remove(string $id): void
    {
        if (!Registry::validId($id)) {
            return;
        }
        self::removeDirectory(Registry::directory() . '/' . $id);
        Registry::forget();
    }

    /** A path inside a module: no "..", no hidden parts, with an allowed extension. */
    public static function validPath(string $path): bool
    {
        if (preg_match('#^[A-Za-z0-9_-]+(?:[./][A-Za-z0-9_-]+)*$#', $path) !== 1) {
            return false;
        }
        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::EXTENSIONS, true);
    }

    /** @throws \RuntimeException */
    private static function fetch(string $relative): string
    {
        $source = self::source();

        if (str_starts_with($source, 'https://')) {
            return self::download($source . '/' . $relative);
        }

        // Local directory: for development and the tests
        if (!str_starts_with($source, '/') || !is_dir($source)) {
            throw new \RuntimeException('Die Modulquelle muss eine HTTPS-Adresse oder ein Verzeichnis sein.');
        }
        $file = realpath($source . '/' . $relative);
        $root = realpath($source);
        if ($file === false || $root === false || !str_starts_with($file, $root . '/') || !is_file($file)) {
            throw new \RuntimeException('Datei fehlt in der Modulquelle: ' . $relative);
        }
        if (filesize($file) > self::MAX_FILE_BYTES) {
            throw new \RuntimeException('Datei ist zu groß: ' . $relative);
        }
        return (string)file_get_contents($file);
    }

    /** @throws \RuntimeException */
    private static function download(string $url): string
    {
        if (function_exists('curl_init')) {
            $handle = curl_init($url);
            curl_setopt_array($handle, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_USERAGENT => 'PMS-Modules',
            ]);
            $body = curl_exec($handle);
            $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            $error = curl_error($handle);
            curl_close($handle);
        } else {
            $context = stream_context_create(['http' => [
                'timeout' => 30,
                'follow_location' => 0,
                'user_agent' => 'PMS-Modules',
                'ignore_errors' => true,
            ]]);
            $body = @file_get_contents($url, false, $context);
            $status = 0;
            foreach ($http_response_header ?? [] as $line) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match) === 1) {
                    $status = (int)$match[1];
                }
            }
            $error = $body === false ? 'keine Verbindung' : '';
        }

        if (!is_string($body) || $status !== 200) {
            throw new \RuntimeException(
                'Die Modulquelle antwortet nicht (' . ($error !== '' ? $error : 'Status ' . $status) . ').'
            );
        }
        if (strlen($body) > self::MAX_FILE_BYTES) {
            throw new \RuntimeException('Eine Datei der Modulquelle ist zu groß.');
        }
        return $body;
    }

    private static function removeDirectory(string $directory): void
    {
        if (!is_dir($directory) || is_link($directory)) {
            return;
        }
        foreach ((array)scandir($directory) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . '/' . $entry;
            is_dir($path) && !is_link($path) ? self::removeDirectory($path) : @unlink($path);
        }
        @rmdir($directory);
    }
}
