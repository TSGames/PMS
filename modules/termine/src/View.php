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
            . self::upcomingList()
            . self::calendar()
            . '</div>';
    }

    /** #termine_naechste# - exactly one next rehearsal and one next event. */
    public static function next(): string
    {
        $next = [];
        foreach (Events::upcoming() as $event) {
            $next[(string)$event->typ] ??= $event;
        }

        if ($next === []) {
            return '<p class="termine-leer">Keine zukünftigen Termine vorhanden.</p>';
        }

        $html = '<div class="termine-naechste">';
        foreach (Events::TYPES as $type => $label) {
            $event = $next[$type] ?? null;
            if ($event === null) {
                continue;
            }
            $html .= '<div class="termin-karte termin-' . $type . '">'
                . '<span class="termin-art">' . ($type === 'probe' ? 'Nächste Probe' : 'Nächste Veranstaltung') . '</span>'
                . '<div class="termin-datum">' . self::e(Events::longDate((string)$event->datum)) . '</div>'
                . ((string)$event->uhrzeit === '' ? '' : '<div class="termin-zeit">' . self::e((string)$event->uhrzeit) . ' Uhr</div>')
                . '<div class="termin-ort">' . self::e((string)$event->ort) . '</div>'
                . ((string)$event->titel === '' ? '' : '<div class="termin-titel">' . self::e((string)$event->titel) . '</div>')
                . self::groupBadges($event)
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

        if ($past !== []) {
            $html .= '<details class="termine-archiv"><summary>Vergangene Termine (' . count($past) . ')</summary>'
                . self::table($past, true) . '</details>';
        }

        return $html;
    }

    /** #termine_chor# - upcoming entries of the choir, for a section of another page. */
    public static function choir(): string
    {
        return self::groupList('chor');
    }

    /** #termine_bergfreunde# - upcoming entries of the Bergfreunde. */
    public static function bergfreunde(): string
    {
        return self::groupList('bergfreunde');
    }

    /** #probenplan_chor# - next rehearsal and next date of the Chorgemeinschaft, as two sentences. */
    public static function summaryChoir(): string
    {
        return self::summary('chor');
    }

    /** #probenplan_bergfreunde# - the same for the Bergfreunde. */
    public static function summaryBergfreunde(): string
    {
        return self::summary('bergfreunde');
    }

    /**
     * "Die nächste Singstunde ist am Freitag, dem 04.12.2026 in Wernshausen"
     * and "Nächster Termin ist am Sonntag, dem 06.12.2026: 16 Uhr: …" - the
     * wording of the former variables #probenplan_verarbeiten and
     * #probenplan_bergfreunde_verarbeiten.
     */
    private static function summary(string $group): string
    {
        $rehearsal = Events::nextOf('probe', $group);
        $event = Events::nextOf('veranstaltung', $group);

        if ($rehearsal === null && $event === null) {
            return '<div class="probenplan-kurz"><p>Der aktuelle Probenplan erscheint hier in Kürze.</p></div>';
        }

        $html = '<div class="probenplan-kurz">';
        if ($rehearsal !== null) {
            $html .= '<p class="probenplan-singstunde">Die nächste Singstunde ist am '
                . self::e(Events::sentenceDate((string)$rehearsal->datum)) . ' in '
                . '<b class="' . self::e(Events::placeClass((string)$rehearsal->ort)) . '">' . self::e((string)$rehearsal->ort) . '</b></p>';
        }
        if ($event !== null) {
            $time = Events::timeLabel((string)$event->uhrzeit);
            $html .= '<p class="probenplan-termin">Nächster <b>Termin</b> ist am <b>'
                . self::e(Events::sentenceDate((string)$event->datum)) . '</b>: '
                . ($time === '' ? '' : self::e($time) . ': ')
                . self::e((string)$event->titel)
                . ((string)$event->ort === '' ? '' : ' in <span class="' . self::e(Events::placeClass((string)$event->ort)) . '">' . self::e((string)$event->ort) . '</span>')
                . '.</p>';
        }

        return $html . '</div>';
    }

    /** #termine_kalender# - one month as a grid, with links to the neighbouring months. */
    public static function calendar(): string
    {
        $requested = (string)($_GET[self::MONTH_PARAM] ?? '');
        $month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $requested) === 1 ? $requested : substr(Events::today(), 0, 7);

        $first = \DateTimeImmutable::createFromFormat('!Y-m-d', $month . '-01', Events::timezone());
        if ($first === false) {
            return '';
        }

        $byDay = [];
        foreach (Events::ofMonth($month) as $event) {
            $byDay[(int)substr((string)$event->datum, 8, 2)][] = $event;
        }

        $html = '<section class="termine-kalender" id="termine-kalender">'
            . '<div class="termine-kalender-kopf">'
            . '<a href="' . self::monthUrl($first->modify('-1 month')->format('Y-m')) . '">&lsaquo; Vorheriger Monat</a>'
            . '<strong>' . Events::MONTHS[(int)$first->format('n')] . ' ' . $first->format('Y') . '</strong>'
            . '<a href="' . self::monthUrl($first->modify('+1 month')->format('Y-m')) . '">Nächster Monat &rsaquo;</a>'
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
            $html .= '<td' . ($date === $today ? ' class="termine-heute"' : '') . '><span class="termine-tag">' . $day . '</span>';
            foreach ($byDay[$day] ?? [] as $event) {
                $label = (string)$event->titel !== '' ? (string)$event->titel : Events::TYPES[(string)$event->typ] ?? '';
                $html .= '<div class="termine-eintrag termin-' . self::e((string)$event->typ) . '" title="'
                    . self::e(implode(', ', array_filter([$label, Events::timeLabel((string)$event->uhrzeit), (string)$event->ort]))) . '">'
                    . ((string)$event->uhrzeit === '' ? '' : '<span>' . self::e((string)$event->uhrzeit) . '</span> ') . self::e($label) . '</div>';
            }
            $html .= '</td>';
        }
        $trailing = (7 - ($offset + $days) % 7) % 7;
        $html .= str_repeat('<td class="termine-tag-leer"></td>', $trailing);

        return $html . '</tr></tbody></table></section>';
    }

    /** @param list<object> $events */
    private static function table(array $events, bool $withGroups): string
    {
        $html = '<div class="termine-tabelle"><table><thead><tr>'
            . '<th scope="col">Typ</th><th scope="col">Datum</th><th scope="col">Uhrzeit</th>'
            . '<th scope="col">Ort</th><th scope="col">Titel</th>'
            . ($withGroups ? '<th scope="col">Gruppen</th>' : '')
            . '</tr></thead><tbody>';

        foreach ($events as $event) {
            $html .= '<tr class="termin-' . self::e((string)$event->typ) . '">'
                . '<td>' . self::e(Events::TYPES[(string)$event->typ] ?? '') . '</td>'
                . '<td>' . self::e(Events::longDate((string)$event->datum)) . '</td>'
                . '<td>' . ((string)$event->uhrzeit === '' ? '' : self::e((string)$event->uhrzeit) . ' Uhr') . '</td>'
                . '<td>' . self::e((string)$event->ort) . '</td>'
                . '<td>' . self::e((string)$event->titel) . '</td>'
                . ($withGroups ? '<td>' . self::e(implode(', ', Events::groupLabels($event))) . '</td>' : '')
                . '</tr>';
        }

        return $html . '</tbody></table></div>';
    }

    private static function groupList(string $group): string
    {
        $events = Events::upcoming($group, 12);

        return $events === []
            ? '<p class="termine-leer">Keine zukünftigen Termine vorhanden.</p>'
            : '<div class="mod-termine">' . self::table($events, false) . '</div>';
    }

    private static function groupBadges(object $event): string
    {
        $html = '';
        foreach (Events::GROUPS as $column => $label) {
            if ((int)$event->$column === 1) {
                $html .= '<span class="termin-gruppe termin-gruppe-' . $column . '">' . $label . '</span>';
            }
        }
        return $html === '' ? '' : '<div class="termin-gruppen">' . $html . '</div>';
    }

    /** Address of the current page showing another month, escaped for an attribute. */
    private static function monthUrl(string $month): string
    {
        $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
        $path = (string)parse_url($uri, PHP_URL_PATH);
        parse_str((string)parse_url($uri, PHP_URL_QUERY), $query);
        $query[self::MONTH_PARAM] = $month;

        return self::e($path . '?' . http_build_query($query) . '#termine-kalender');
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
