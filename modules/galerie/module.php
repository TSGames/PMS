<?php
/**
 * Picture gallery: manifest. See Pms\Module\Manifest for the format.
 */

return [
    'id' => 'galerie',
    'name' => 'Galerie',
    'version' => '1.6.3',
    'description' => 'Fotoalben, öffentlich oder nur mit Zugangscode (auch als QR-Link); Bilder werden beim Hochladen verkleinert (Standard höchstens 75 KB, einstellbar). Lightbox mit Wischgesten.',
    'icon' => 'image',
    'controller' => \Pms\Modules\Galerie\Backend::class,
    'placeholders' => [
        '#galerie#' => [\Pms\Modules\Galerie\View::class, 'overview'],
        '#galerie_highlights#' => [\Pms\Modules\Galerie\View::class, 'latestHighlights'],
    ],
    // #galerie_highlights_<year># the highlights of a year, #galerie_<slug>#
    // one album; the longer prefix first
    'placeholder_patterns' => [
        'galerie_highlights_' => [\Pms\Modules\Galerie\View::class, 'yearHighlights'],
        'galerie_' => [\Pms\Modules\Galerie\View::class, 'album'],
    ],
    'styles' => ['galerie.css'],
    'scripts' => ['galerie.js'],
    'endpoints' => [
        'bild' => [\Pms\Modules\Galerie\Front::class, 'image'],
        'zugang' => [\Pms\Modules\Galerie\Front::class, 'access'],
    ],
    'admin_endpoints' => [
        'upload' => [\Pms\Modules\Galerie\Api::class, 'upload'],
        'album' => [\Pms\Modules\Galerie\Api::class, 'createAlbum'],
        'offen' => [\Pms\Modules\Galerie\Api::class, 'unrated'],
        'bewertung' => [\Pms\Modules\Galerie\Api::class, 'rate'],
        'zip' => [\Pms\Modules\Galerie\Api::class, 'zip'],
    ],
    // Core features this version needs (Installer refuses it on an older core)
    'requires' => [
        'Pms\\Module\\Registry::filesDirectory',
        'Pms\\Module\\Registry::adminEndpointUrl',
        'Pms\\Support\\ImageShrink::encode',
    ],
    // Target on the page for pictures shared from a phone
    'share' => [\Pms\Modules\Galerie\Share::class, 'render'],
];
