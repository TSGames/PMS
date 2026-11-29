<?php
/**
 * Public endpoints of enabled modules: module.php?m=<module>&e=<endpoint>.
 *
 * Loads the application like index.php (configuration, database, session)
 * but renders no page: the endpoint sends its own headers and output, for
 * example an image or a calendar file. Which endpoints exist is declared in
 * the module's manifest; anything else, and every disabled module, gets 404.
 * Endpoints decide about access themselves.
 */

define('PMS_FRONTEND', 1);
require __DIR__ . '/bootstrap.php';
require 'functions.php';

\Pms\Module\Registry::boot();

$pms_module = $_GET['m'] ?? '';
$pms_endpoint = $_GET['e'] ?? '';

if (
    !is_string($pms_module) || !is_string($pms_endpoint)
    || !\Pms\Module\Registry::runEndpoint($pms_module, $pms_endpoint, false)
) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not found';
}
