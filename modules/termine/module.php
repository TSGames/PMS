<?php
/**
 * Rehearsal and event schedule: manifest. See Pms\Module\Manifest for the format.
 */

return [
    'id' => 'termine',
    'name' => 'Termine',
    'version' => '1.0.0',
    'description' => 'Proben und Veranstaltungen pflegen; nächste Termine, Liste, Monatskalender und Druckansicht für die Website.',
    'icon' => 'calendar',
    'controller' => \Pms\Modules\Termine\Backend::class,
    'placeholders' => [
        '#termine#' => [\Pms\Modules\Termine\View::class, 'full'],
        '#termine_naechste#' => [\Pms\Modules\Termine\View::class, 'next'],
        '#termine_liste#' => [\Pms\Modules\Termine\View::class, 'upcomingList'],
        '#termine_kalender#' => [\Pms\Modules\Termine\View::class, 'calendar'],
        '#termine_chor#' => [\Pms\Modules\Termine\View::class, 'choir'],
        '#termine_bergfreunde#' => [\Pms\Modules\Termine\View::class, 'bergfreunde'],
        '#probenplan_chor#' => [\Pms\Modules\Termine\View::class, 'summaryChoir'],
        '#probenplan_bergfreunde#' => [\Pms\Modules\Termine\View::class, 'summaryBergfreunde'],
    ],
    'styles' => ['termine.css'],
    'scripts' => ['termine.js'],
];
