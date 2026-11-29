<?php

namespace Pms\Modules\Termine;

use Pms\Data\Db;

/**
 * Data access and date helpers for rehearsals and events.
 *
 * All dates are calendar dates in Europe/Berlin; an entry counts as
 * upcoming for the whole of its day.
 */
final class Events
{
    public const TABLE = 'mod_termine_event';

    public const TYPES = ['probe' => 'Probe', 'veranstaltung' => 'Veranstaltung'];

    /** Column => label of the groups an entry can concern. */
    public const GROUPS = ['chor' => 'Chorgemeinschaft', 'bergfreunde' => 'Bergfreunde'];

    /** Places offered before any entry exists. */
    private const DEFAULT_PLACES = ['Wernshausen', 'Schmalkalden', 'Möckers'];

    private const WEEKDAYS = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'];

    public const MONTHS = [
        1 => 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni',
        'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember',
    ];

    public static function timezone(): \DateTimeZone
    {
        return new \DateTimeZone('Europe/Berlin');
    }

    /** Today as an ISO date. */
    public static function today(): string
    {
        return (new \DateTimeImmutable('now', self::timezone()))->format('Y-m-d');
    }

    public static function find(int $id): ?object
    {
        return $id > 0
            ? Db::first('SELECT * FROM ' . Db::table(self::TABLE) . ' WHERE id = :id', ['id' => $id])
            : null;
    }

    /**
     * Entries from today on, soonest first.
     *
     * @param string $group Column of a group to restrict to, or ''
     * @return list<object>
     */
    public static function upcoming(string $group = '', int $limit = 0): array
    {
        $where = 'datum >= :today' . (isset(self::GROUPS[$group]) ? ' AND ' . $group . ' = 1' : '');

        return Db::select(
            'SELECT * FROM ' . Db::table(self::TABLE) . ' WHERE ' . $where . ' ORDER BY datum, uhrzeit, id'
            . ($limit > 0 ? ' LIMIT ' . $limit : ''),
            ['today' => self::today()]
        );
    }

    /** @return list<object> Past entries, most recent first */
    public static function past(int $limit): array
    {
        return Db::select(
            'SELECT * FROM ' . Db::table(self::TABLE) . ' WHERE datum < :today ORDER BY datum DESC, uhrzeit DESC LIMIT ' . $limit,
            ['today' => self::today()]
        );
    }

    /** @return list<object> Entries of one month ("2026-12") */
    public static function ofMonth(string $month): array
    {
        return Db::select(
            'SELECT * FROM ' . Db::table(self::TABLE) . ' WHERE datum LIKE :month ORDER BY datum, uhrzeit, id',
            ['month' => $month . '-%']
        );
    }

    /** @return list<string> Places for the suggestion list: the defaults plus every place used so far */
    public static function places(): array
    {
        $places = self::DEFAULT_PLACES;
        foreach (Db::select('SELECT DISTINCT ort FROM ' . Db::table(self::TABLE) . " WHERE ort != '' ORDER BY ort") as $row) {
            if (!in_array((string)$row->ort, $places, true)) {
                $places[] = (string)$row->ort;
            }
        }
        return $places;
    }

    /** A real ISO date, or ''. */
    public static function isoDate(string $value): string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', trim($value), $m) !== 1) {
            return '';
        }
        return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? $m[0] : '';
    }

    /** A time as HH:MM, or ''. */
    public static function time(string $value): string
    {
        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', trim($value)) === 1 ? trim($value) : '';
    }

    /** "Freitag, 04.12.2026" */
    public static function longDate(string $iso): string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $iso, self::timezone());
        return $date === false ? '' : self::WEEKDAYS[(int)$date->format('w')] . ', ' . $date->format('d.m.Y');
    }

    /** "Freitag, dem 04.12.2026" - as in the sentences of the rehearsal plan summary. */
    public static function sentenceDate(string $iso): string
    {
        $long = self::longDate($iso);
        return $long === '' ? '' : str_replace(', ', ', dem ', $long);
    }

    /** "16 Uhr" or "14:30 Uhr"; '' without a time. */
    public static function timeLabel(string $time): string
    {
        if (self::time($time) === '') {
            return '';
        }
        return (str_ends_with($time, ':00') ? (string)(int)substr($time, 0, 2) : $time) . ' Uhr';
    }

    /** CSS class for a place, so a template can colour places: "termin-ort-moeckers". */
    public static function placeClass(string $place): string
    {
        $slug = strtr(mb_strtolower(trim($place)), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
        $slug = trim((string)preg_replace('/[^a-z0-9]+/', '-', $slug), '-');
        return 'termin-ort termin-ort-' . ($slug === '' ? 'leer' : $slug);
    }

    /** The first upcoming entry of a type for a group, or null. */
    public static function nextOf(string $type, string $group): ?object
    {
        if (!isset(self::TYPES[$type]) || !isset(self::GROUPS[$group])) {
            return null;
        }
        return Db::first(
            'SELECT * FROM ' . Db::table(self::TABLE) . ' WHERE typ = :typ AND ' . $group . ' = 1 AND datum >= :today'
            . ' ORDER BY datum, uhrzeit, id LIMIT 1',
            ['typ' => $type, 'today' => self::today()]
        );
    }

    /** Labels of the groups an entry concerns. @return list<string> */
    public static function groupLabels(object $event): array
    {
        $labels = [];
        foreach (self::GROUPS as $column => $label) {
            if ((int)$event->$column === 1) {
                $labels[] = $label;
            }
        }
        return $labels;
    }
}
