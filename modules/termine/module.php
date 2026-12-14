<?php
/**
 * Rehearsal and event schedule: manifest. See Pms\Module\Manifest for the format.
 */

return [
    'id' => 'termine',
    'name' => 'Termine',
    'version' => '1.9.0',
    'description' => 'Proben und Veranstaltungen für beliebig viele Gruppen; nächste Termine, Liste, Monatskalender, Druckansicht und Kurzfassung je Gruppe für die Website.',
    'icon' => 'calendar',
    'controller' => \Pms\Modules\Termine\Backend::class,
    'placeholders' => [
        '#termine#' => [\Pms\Modules\Termine\View::class, 'full'],
        '#termine_naechste#' => [\Pms\Modules\Termine\View::class, 'next'],
        '#termine_liste#' => [\Pms\Modules\Termine\View::class, 'upcomingList'],
        '#termine_kalender#' => [\Pms\Modules\Termine\View::class, 'calendar'],
        '#termine_erinnerung#' => [\Pms\Modules\Termine\View::class, 'reminders'],
    ],
    // #termine_<group>#, #termine_kalender_<group># and #probenplan_<group># for every group
    // The longer prefix first: "#termine_kalender_chor#" is a calendar, not
    // the list of a group "kalender_chor"
    'placeholder_patterns' => [
        'termine_kalender_' => [\Pms\Modules\Termine\View::class, 'groupCalendar'],
        'termine_' => [\Pms\Modules\Termine\View::class, 'groupList'],
        'probenplan_' => [\Pms\Modules\Termine\View::class, 'summary'],
    ],
    // Reminders by push message: the website menu talks to "push", the
    // service worker comes from "sw"; cron.php sends what is due
    'endpoints' => [
        'push' => [\Pms\Modules\Termine\Push::class, 'api'],
        'sw' => [\Pms\Modules\Termine\Push::class, 'worker'],
    ],
    'cron' => [\Pms\Modules\Termine\Reminders::class, 'run'],
    'requires' => ['Pms\\Backend\\Push\\PushService::validKeys', 'Pms\\Module\\Registry::runCron'],
    'styles' => ['termine.css'],
    'scripts' => ['termine.js', 'termine-push.js'],
];
