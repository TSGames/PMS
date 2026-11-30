<?php
/**
 * Picture gallery: manifest. See Pms\Module\Manifest for the format.
 */

return [
    'id' => 'galerie',
    'name' => 'Galerie',
    'version' => '1.2.0',
    'description' => 'Fotoalben, öffentlich oder nur mit Zugangscode (auch als QR-Link); Bilder werden beim Hochladen verkleinert (Standard höchstens 75 KB, einstellbar). Lightbox mit Wischgesten.',
    'icon' => 'image',
    'controller' => \Pms\Modules\Galerie\Backend::class,
    'placeholders' => [
        '#galerie#' => [\Pms\Modules\Galerie\View::class, 'overview'],
    ],
    // #galerie_<slug># embeds one album
    'placeholder_patterns' => [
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
    ],
    // Target on the page for pictures shared from a phone
    'share' => [\Pms\Modules\Galerie\Share::class, 'render'],
];
