<?php

namespace Pms\Modules\Termine;

/**
 * What the placeholders show on the website.
 *
 * Everything that comes from the database is escaped here; the registry
 * additionally keeps "[" from leaving the module.
 */
final class View
{
    /** Parameter that selects the month of the calendar ("2026-12"). */
    private const MONTH_PARAM = 'termine_monat';

    /** #termine# - next entries, list with archive, calendar and print button. */
    public static function full(): string
    {
        return '<div class="mod-termine">'
            . '<div class="termine-kopf"><button type="button" class="termine-drucken" data-termine-print hidden>'
            . 'Drucken / Als PDF speichern</button></div>'
            . self::next()
            . self::reminders()
            . self::upcomingList()
            . self::calendar()
            . '</div>';
    }

    /**
     * #termine_erinnerung# - folding menu to switch on reminders by push
     * message; empty while the reminders are off (tab "Erinnerungen" in
     * the backend). Hidden until the script has found out that the browser can
     * do it (js: termine-push.js), so nobody sees a menu that cannot work.
     */
    public static function reminders(): string
    {
        // Off by default: no menu, nothing is asked of the browser
        if (!Reminders::enabled()) {
            return '';
        }

        $options = static function (string $kind): string {
            $html = '<option value="0">Keine Erinnerung</option>';
            foreach (Reminders::LEADS as $minutes => $label) {
                $html .= '<option value="' . $minutes . '"' . ($minutes === Reminders::DEFAULT_LEADS[$kind] ? ' selected' : '') . '>'
                    . self::e($label . ' vorher') . '</option>';
            }
            return $html;
        };

        $groups = '';
        if (count(Events::groups()) > 1) {
            $groups = '<fieldset class="te-gruppen"><legend>Für welche Gruppen</legend>'
                . '<p class="te-hinweis">Ohne Auswahl für alle.</p>';
            foreach (Events::groups() as $group) {
                $groups .= '<label class="te-gruppe"><input type="checkbox" name="te_gruppe" value="' . (int)$group->id . '"> '
                    . self::e((string)$group->name) . '</label>';
            }
            $groups .= '</fieldset>';
        }

        return '<details class="termine-erinnerung" hidden data-termine-push'
            . ' data-api="' . self::e(\Pms\Module\Registry::endpointUrl('termine', 'push')) . '"'
            . ' data-worker="' . self::e(\Pms\Module\Registry::endpointUrl('termine', 'sw')) . '"'
            . ' data-key="' . self::e(Push::publicKey()) . '">'
            . '<summary>Erinnerungen aufs Handy</summary>'
            . '<div class="te-inhalt">'
            . '<p class="te-status" data-te-status aria-live="polite"></p>'
            . '<div class="te-felder" data-te-fields>'
            . '<label class="te-feld">Proben <select name="te_probe">' . $options('probe') . '</select></label>'
            . '<label class="te-feld">Veranstaltungen <select name="te_veranstaltung">' . $options('veranstaltung') . '</select></label>'
            . $groups
            . '</div>'
            . '<div class="te-aktionen">'
            . '<button type="button" class="te-an" data-te-on>Erinnerungen aktivieren</button>'
            . '<button type="button" class="te-aus" data-te-off hidden>Ausschalten</button>'
            . '</div>'
            . '<p class="te-hinweis">Freiwillig und anonym: Es wird kein Name gespeichert, nur die Adresse '
            . 'dieses Browsers beim Benachrichtigungsdienst. Mit „Ausschalten“ wird sie gelöscht.</p>'
            . '</div></details>';
    }

    /** #termine_naechste# - exactly one next rehearsal and one next event, of all groups. */
    public static function next(): string
    {
        $next = [];
        foreach (Events::upcoming() as $event) {
            $next[(string)$event->typ] ??= $event;
        }
        if ($next === []) {
            return '<p class="termine-leer">Keine zukünftigen Termine vorhanden.</p>';
        }

        $groups = Events::groupsOf(array_values($next));
        $colors = Events::placeColors();

        $html = '<div class="termine-naechste">';
        foreach (array_keys(Events::TYPES) as $type) {
            $event = $next[$type] ?? null;
            if ($event === null) {
                continue;
            }
            $html .= '<div class="termin-karte termin-' . $type . '">'
                . '<span class="termin-art">' . ($type === 'probe' ? 'Nächste Probe' : 'Nächste Veranstaltung') . '</span>'
                . '<div class="termin-datum">' . self::e(Events::longDate((string)$event->datum)) . '</div>'
                . self::timeDiv(Events::displayTime($event, $groups[(int)$event->id] ?? []))
                . ((string)$event->ort === '' ? '' : '<div class="termin-ort">' . self::place((string)$event->ort, $colors) . '</div>')
                . ((string)$event->titel === '' ? '' : '<div class="termin-titel">' . self::e((string)$event->titel) . '</div>')
                . self::groupBadges($groups[(int)$event->id] ?? [])
                . '</div>';
        }

        return $html . '</div>';
    }

    /** #termine_liste# - upcoming entries as a table, past ones folded away below. */
    public static function upcomingList(): string
    {
        global $config_values;

        $upcoming = Events::upcoming();
        $past = Events::past(50);

        // The print view shows exactly this block, with its own heading
        $html = '<section class="termine-liste termine-druckbereich">'
            . '<div class="termine-druckkopf"><h1>Probenplan &amp; Veranstaltungen</h1>'
            . '<p>' . self::e((string)($config_values->name ?? '')) . '</p></div>'
            . ($upcoming === []
                ? '<p class="termine-leer">Keine zukünftigen Termine vorhanden.</p>'
                : self::table($upcoming, true))
            . '<div class="termine-druckfuss">Stand: ' . date('d.m.Y') . '</div>'
            . '</section>';

        return $html . self::archive($past, true);
    }

    /**
     * #termine_<group># - upcoming entries of one group, including the
     * events inherited through "events_from".
     */
    public static function groupList(string $slug): ?string
    {
        // Belongs to the calendar pattern, which runs first; never a group
        if (str_starts_with($slug, 'kalender_')) {
            return null;
        }
        $group = Events::groupBySlug($slug);
        if ($group === null) {
            return self::unknownGroup('termine_' . $slug);
        }

        $events = Events::upcoming((int)$group->id, 12);
        $past = Events::past(50, (int)$group->id);

        return '<div class="mod-termine">'
            . ($events === []
                ? '<p class="termine-leer">Keine zukünftigen Termine vorhanden.</p>'
                : self::table($events, false, $group))
            . self::archive($past, false, $group)
            . '</div>';
    }

    /**
     * #probenplan_<group># - "Die nächste Singstunde ist am Freitag, dem
     * 04.12.2026 in Wernshausen" and "Nächster Termin ist am …: 16 Uhr: …".
     *
     * The next event is the earliest of the group's own events and those
     * inherited through "events_from" - the same set the list and the
     * calendar show.
     */
    public static function summary(string $slug): ?string
    {
        $group = Events::groupBySlug($slug);
        if ($group === null) {
            return self::unknownGroup('probenplan_' . $slug);
        }

        $rehearsal = Events::nextOf('probe', (int)$group->id);
        $event = Events::nextOf('veranstaltung', (int)$group->id);

        if ($rehearsal === null && $event === null) {
            return '<div class="probenplan-kurz"><p>Der aktuelle Probenplan erscheint hier in Kürze.</p></div>';
        }

        $colors = Events::placeColors();
        $html = '<div class="probenplan-kurz">';
        if ($rehearsal !== null) {
            // " um 20 Uhr" only with a time of its own or the group's default
            $time = Events::timeLabel(Events::displayTime($rehearsal, Events::groupsOf([$rehearsal])[(int)$rehearsal->id] ?? [], $group));
            $html .= '<p class="probenplan-singstunde">Die nächste Singstunde ist am '
                . self::e(Events::sentenceDate((string)$rehearsal->datum)) . ' in '
                . '<b>' . self::place((string)$rehearsal->ort, $colors) . '</b>'
                . ($time === '' ? '' : ' um ' . self::e($time)) . '</p>';
        }
        if ($event !== null) {
            $time = Events::timeLabel((string)$event->uhrzeit);
            $html .= '<p class="probenplan-termin">Nächster <b>Termin</b> ist am <b>'
                . self::e(Events::sentenceDate((string)$event->datum)) . '</b>: '
                . ($time === '' ? '' : self::e($time) . ': ')
                . self::e((string)$event->titel)
                . ((string)$event->ort === '' ? '' : ' in ' . self::place((string)$event->ort, $colors))
                . '.</p>';
        }

        return $html . '</div>';
    }

    /**
     * #termine_kalender_<group># - the calendar of one group, including
     * the events inherited through "events_from".
     */
    public static function groupCalendar(string $slug): ?string
    {
        $group = Events::groupBySlug($slug);
        if ($group === null) {
            return self::unknownGroup('termine_kalender_' . $slug);
        }
        return self::calendar((int)$group->id, (string)$group->slug, $group);
    }

    /**
     * Note for a placeholder whose group does not exist (a typo, or the group
     * was renamed). Logged, so the cause shows up without opening the page.
     */
    private static function unknownGroup(string $placeholder): string
    {
        error_log('PMS module termine: no group for placeholder #' . $placeholder . '#');
        return '<p class="termine-leer">Termine: Für #' . self::e($placeholder) . '# gibt es keine Gruppe.</p>';
    }

    /**
     * #termine_kalender# - one month as a grid, with links to the neighbouring months.
     *
     * @param int    $groupId Restrict to a group, or 0 for all
     * @param string $slug    Group id, so several calendars on one page get distinct anchors
     */
    public static function calendar(int $groupId = 0, string $slug = '', ?object $context = null): string
    {
        $requested = (string)($_GET[self::MONTH_PARAM] ?? '');
        $month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $requested) === 1 ? $requested : substr(Events::today(), 0, 7);

        $first = \DateTimeImmutable::createFromFormat('!Y-m-d', $month . '-01', Events::timezone());
        if ($first === false) {
            return '';
        }

        $byDay = [];
        $monthEvents = Events::ofMonth($month, $groupId);
        $groupsOf = Events::groupsOf($monthEvents);
        foreach ($monthEvents as $event) {
            $byDay[(int)substr((string)$event->datum, 8, 2)][] = $event;
        }

        $anchor = 'termine-kalender' . ($slug === '' ? '' : '-' . $slug);
        $html = '<section class="termine-kalender" id="' . self::e($anchor) . '">'
            . '<div class="termine-kalender-kopf">'
            . '<a href="' . self::monthUrl($first->modify('-1 month')->format('Y-m'), $anchor) . '" aria-label="Vorheriger Monat">&lsaquo;<span class="termine-nav-text"> Vorheriger Monat</span></a>'
            . '<strong>' . Events::MONTHS[(int)$first->format('n')] . ' ' . $first->format('Y') . '</strong>'
            . '<a href="' . self::monthUrl($first->modify('+1 month')->format('Y-m'), $anchor) . '" aria-label="Nächster Monat"><span class="termine-nav-text">Nächster Monat </span>&rsaquo;</a>'
            . '</div><table><thead><tr>';
        foreach (['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'] as $weekday) {
            $html .= '<th scope="col">' . $weekday . '</th>';
        }
        $html .= '</tr></thead><tbody><tr>';

        // Monday first: "N" is 1 for Monday to 7 for Sunday
        $offset = (int)$first->format('N') - 1;
        $days = (int)$first->format('t');
        $today = Events::today();

        $html .= str_repeat('<td class="termine-tag-leer"></td>', $offset);
        for ($day = 1; $day <= $days; $day++) {
            if ($day > 1 && ($offset + $day - 1) % 7 === 0) {
                $html .= '</tr><tr>';
            }
            $date = sprintf('%s-%02d', $month, $day);
            $classes = array_filter([$date === $today ? 'termine-heute' : '', isset($byDay[$day]) ? 'termine-hat-eintraege' : '']);
            // On a phone the cell shows only the day and a mark; the number
            // leads to the day's entries in the month list below the grid
            $number = isset($byDay[$day])
                ? '<a class="termine-tag" href="#' . self::e($anchor . '-' . $date) . '">' . $day . '</a>'
                : '<span class="termine-tag">' . $day . '</span>';
            $html .= '<td' . ($classes === [] ? '' : ' class="' . implode(' ', $classes) . '"') . '>' . $number;
            foreach ($byDay[$day] ?? [] as $event) {
                $label = (string)$event->titel !== '' ? (string)$event->titel : Events::TYPES[(string)$event->typ] ?? '';
                $time = Events::displayTime($event, $groupsOf[(int)$event->id] ?? [], $context);
                $names = array_map(static fn(object $g): string => (string)$g->name, $groupsOf[(int)$event->id] ?? []);
                // A <details> per entry: up to two lines in the cell, a tap
                // or click opens all details - works without JavaScript
                $html .= '<details class="termine-eintrag termin-' . self::e((string)$event->typ) . '">'
                    . '<summary>' . ($time === '' ? '' : '<span>' . self::e($time) . '</span> ') . self::e($label) . '</summary>'
                    . '<div class="termine-eintrag-info">'
                    . '<strong>' . self::e($label) . '</strong>'
                    . '<div>' . self::e(Events::longDate((string)$event->datum)) . ($time === '' ? '' : ', ' . self::timeText($time)) . '</div>'
                    . ((string)$event->ort === '' ? '' : '<div>' . self::e((string)$event->ort) . '</div>')
                    . ($names === [] ? '' : '<div class="termine-eintrag-gruppen">' . self::e(implode(', ', $names)) . '</div>')
                    . '</div></details>';
            }
            $html .= '</td>';
        }
        $trailing = (7 - ($offset + $days) % 7) % 7;
        $html .= str_repeat('<td class="termine-tag-leer"></td>', $trailing);

        $list = $monthEvents === []
            ? '<p class="termine-leer">In diesem Monat sind keine Termine eingetragen.</p>'
            : self::agenda($monthEvents, $groupsOf, Events::placeColors(), $groupId === 0, $context, $anchor);

        return $html . '</tr></tbody></table><div class="termine-monatsliste">' . $list . '</div></section>';
    }

    /** @param list<object> $events */
    private static function table(array $events, bool $withGroups, ?object $context = null): string
    {
        $groups = Events::groupsOf($events);
        $colors = Events::placeColors();

        $html = '<div class="termine-tabelle"><table><thead><tr>'
            . '<th scope="col">Typ</th><th scope="col">Datum</th><th scope="col">Uhrzeit</th>'
            . '<th scope="col">Ort</th><th scope="col">Titel</th>'
            . ($withGroups ? '<th scope="col">Gruppen</th>' : '')
            . '</tr></thead><tbody>';

        foreach ($events as $event) {
            $names = array_map(static fn(object $group): string => (string)$group->name, $groups[(int)$event->id] ?? []);
            $html .= '<tr class="termin-' . self::e((string)$event->typ) . '">'
                . '<td>' . self::e(Events::TYPES[(string)$event->typ] ?? '') . '</td>'
                . '<td>' . self::e(Events::longDate((string)$event->datum)) . '</td>'
                . '<td>' . self::timeText(Events::displayTime($event, $groups[(int)$event->id] ?? [], $context)) . '</td>'
                . '<td>' . self::place((string)$event->ort, $colors) . '</td>'
                . '<td>' . self::e((string)$event->titel) . '</td>'
                . ($withGroups ? '<td>' . self::e(implode(', ', $names)) . '</td>' : '')
                . '</tr>';
        }

        // The same entries as cards for narrow screens; termine.css shows
        // one or the other. The table stays for wide screens and printing.
        return $html . '</tbody></table></div>' . self::agenda($events, $groups, $colors, $withGroups, $context);
    }

    /**
     * Entries as a list of cards: a date block on the left, time, title,
     * place and groups on the right - readable on a phone, where a table of
     * five or six columns is not.
     *
     * @param list<object>              $events
     * @param array<int, list<object>>  $groups Groups per entry id
     * @param array<string, string>     $colors Place colours
     * @param string                    $dayAnchor Prefix for an id on the first entry of each day ('' for none)
     */
    private static function agenda(array $events, array $groups, array $colors, bool $withGroups, ?object $context, string $dayAnchor = ''): string
    {
        if ($events === []) {
            return '';
        }

        $thisYear = substr(Events::today(), 0, 4);
        $anchored = [];
        $html = '<ul class="termine-agenda">';
        foreach ($events as $event) {
            $iso = (string)$event->datum;
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $iso, Events::timezone());
            $long = Events::longDate($iso);
            $weekday = $long === '' ? '' : mb_substr($long, 0, 2);
            $day = $date === false ? $iso : $date->format(substr($iso, 0, 4) === $thisYear ? 'd.m.' : 'd.m.y');

            $id = '';
            if ($dayAnchor !== '' && !isset($anchored[$iso])) {
                $anchored[$iso] = true;
                $id = ' id="' . self::e($dayAnchor . '-' . $iso) . '"';
            }

            $time = Events::displayTime($event, $groups[(int)$event->id] ?? [], $context);
            $type = Events::TYPES[(string)$event->typ] ?? '';
            $title = (string)$event->titel;
            $head = $title !== '' ? $title : $type;
            $names = array_map(static fn(object $group): string => (string)$group->name, $groups[(int)$event->id] ?? []);

            $html .= '<li class="termin-' . self::e((string)$event->typ) . '"' . $id . '>'
                . '<div class="agenda-datum" aria-label="' . self::e($long) . '">'
                . '<span class="agenda-wochentag">' . self::e($weekday) . '</span>'
                . '<span class="agenda-tag">' . self::e($day) . '</span></div>'
                . '<div class="agenda-text">'
                . '<div class="agenda-titel">' . ($time === '' ? '' : '<span class="agenda-zeit">' . self::e($time) . '</span> ') . self::e($head) . '</div>'
                . ((string)$event->ort === '' ? '' : '<div class="agenda-ort">' . self::place((string)$event->ort, $colors) . '</div>')
                . ($withGroups && $names !== [] ? '<div class="agenda-gruppen">' . self::e(implode(', ', $names)) . '</div>' : '')
                . '</div></li>';
        }
        return $html . '</ul>';
    }

    /**
     * Past entries, folded away under "Vergangene Termine (n)".
     *
     * @param list<object> $past
     */
    private static function archive(array $past, bool $withGroups, ?object $context = null): string
    {
        return $past === []
            ? ''
            : '<details class="termine-archiv"><summary>Vergangene Termine (' . count($past) . ')</summary>'
                . self::table($past, $withGroups, $context) . '</details>';
    }

    private static function timeText(string $time): string
    {
        return $time === '' ? '' : self::e($time) . ' Uhr';
    }

    private static function timeDiv(string $time): string
    {
        return $time === '' ? '' : '<div class="termin-zeit">' . self::timeText($time) . '</div>';
    }

    /** @param list<object> $groups */
    private static function groupBadges(array $groups): string
    {
        $html = '';
        foreach ($groups as $group) {
            $color = Events::color((string)$group->color);
            $html .= '<span class="termin-gruppe"' . ($color === '' ? '' : ' style="--termin-gruppe:' . $color . '"') . '>'
                . self::e((string)$group->name) . '</span>';
        }
        return $html === '' ? '' : '<div class="termin-gruppen">' . $html . '</div>';
    }

    /**
     * A place, coloured when its colour is maintained under "Orte".
     *
     * @param array<string, string> $colors lower-case name => colour
     */
    private static function place(string $place, array $colors): string
    {
        $color = $colors[mb_strtolower($place)] ?? '';
        return $color === ''
            ? '<span class="termin-ort">' . self::e($place) . '</span>'
            : '<span class="termin-ort" style="color:' . $color . '">' . self::e($place) . '</span>';
    }

    /** Address of the current page showing another month, escaped for an attribute. */
    private static function monthUrl(string $month, string $anchor): string
    {
        $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
        $path = (string)parse_url($uri, PHP_URL_PATH);
        parse_str((string)parse_url($uri, PHP_URL_QUERY), $query);
        $query[self::MONTH_PARAM] = $month;

        return self::e($path . '?' . http_build_query($query) . '#' . $anchor);
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
