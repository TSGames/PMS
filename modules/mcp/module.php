<?php
/**
 * MCP server for content: manifest. See Pms\Module\Manifest for the format.
 */

return [
    'id' => 'mcp',
    'name' => 'KI-Zugang (MCP)',
    'version' => '1.2.0',
    'description' => 'Lässt Claude Code Inhalte der Website lesen und bearbeiten (MCP über HTTP). Zugang nur mit Token, jede Änderung ist protokolliert und rücknehmbar.',
    'icon' => 'shield',
    'controller' => \Pms\Modules\Mcp\Backend::class,
    // Core features this version needs (Installer refuses it on an older core)
    'requires' => [
        'Pms\\Support\\ItemWriter::save',
        'Pms\\Support\\ItemWriter::storeImage',
        'Pms\\Support\\ImageShrink::load',
    ],
    // POST module.php?m=mcp&e=rpc; the endpoint checks the token itself
    'endpoints' => [
        'rpc' => [\Pms\Modules\Mcp\Rpc::class, 'handle'],
        // Picture as a file (multipart), for curl: module.php?m=mcp&e=upload
        'upload' => [\Pms\Modules\Mcp\Upload::class, 'handle'],
    ],
];
