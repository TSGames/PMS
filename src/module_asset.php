<?php
/**
 * Serves stylesheets, scripts and images of an installed module.
 *
 * Modules live outside the webroot (Module\Registry::directory()). What the
 * browser needs sits in their public/ subdirectory and only leaves through
 * this file: flat file name, fixed list of extensions, no PHP. Runs without
 * session and without database - the files are public and only change with
 * a new version of the module (hence the parameter v in the address and
 * the long cache lifetime).
 */

require __DIR__ . '/lib/Module/Registry.php';

use Pms\Module\Registry;

const PMS_MODULE_ASSET_TYPES = [
    'css' => 'text/css; charset=utf-8',
    'js' => 'text/javascript; charset=utf-8',
    'png' => 'image/png',
    'jpg' => 'image/jpeg',
    'gif' => 'image/gif',
    'webp' => 'image/webp',
    // Models that run in the browser (galerie: face detection)
    'json' => 'application/json',
    'bin' => 'application/octet-stream',
];

$module = (string)($_GET['m'] ?? '');
$file = (string)($_GET['f'] ?? '');
$extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));

$path = Registry::directory() . '/' . $module . '/public/' . $file;

if (
    !Registry::validId($module)
    || preg_match('/^[a-z0-9_-]+\.[a-z0-9]+$/', $file) !== 1
    || !isset(PMS_MODULE_ASSET_TYPES[$extension])
    || !is_file($path)
) {
    http_response_code(404);
    exit;
}

header('Content-Type: ' . PMS_MODULE_ASSET_TYPES[$extension]);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=31536000, immutable');
header('Content-Length: ' . (string)filesize($path));
readfile($path);
