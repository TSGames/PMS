<?php
/**
 * Members module: manifest. See Pms\Module\Manifest for the format.
 */

return [
    'id' => 'mitglieder',
    'name' => 'Mitglieder',
    'version' => '1.1.0',
    'description' => 'Mitglieder mit Bild, Stimme, Chor und Beitrittsjahr pflegen; Liste und Geburtstage für die Website.',
    'icon' => 'users',
    'controller' => \Pms\Modules\Mitglieder\Backend::class,
    'placeholders' => [
        '#mitglieder#' => [\Pms\Modules\Mitglieder\View::class, 'all'],
        '#mitglieder_geburtstage#' => [\Pms\Modules\Mitglieder\View::class, 'birthdays'],
        '#mitglieder_anzahl#' => [\Pms\Modules\Mitglieder\View::class, 'count'],
    ],
    'styles' => ['mitglieder.css'],
    'scripts' => ['mitglieder.js'],
];
