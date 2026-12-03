<?php

namespace Pms\Modules\Termine;

use Pms\Data\Db;

/**
 * Recurring entries: the dates of a series ("every 2 weeks until ...") and
 * which of them already exist.
 *
 * The series is not stored as a rule: every date becomes an ordinary entry
 * that can be edited or deleted on its own. Before that the backend shows
 * every date for confirmation.
 */
final class Series
{
    public const UNITS = [
        'wochen' => 'Wöchentlich (alle … Wochen)',
        'tage' => 'Täglich (alle … Tage)',
        'monate' => 'Monatlich am selben Tag',
        'monatstag' => 'Monatlich am selben Wochentag (z. B. 2. Freitag)',
    ];

    /** More dates than this are refused - a typo in the end date, most likely. */
    public const MAX_DATES = 200;

    public const MAX_YEARS = 5;

    private const WEEKDAYS = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'];

    /**
     * The dates from $start to $until (both ISO, inclusive).
     *
     * @return list<string>|string The ISO dates, or a message for the user
     */
    public static function dates(string $start, string $until, int $every, string $unit): array|string
    {
        $first = self::parse($start);
        $last = self::parse($until);
        if ($first === null) {
            return 'Bitte geben Sie ein gültiges Datum an.';
        }
        if ($last === null) {
            return 'Bitte geben Sie an, bis wann wiederholt wird.';
        }
        if ($last < $first) {
            return 'Das Ende der Wiederholung liegt vor dem ersten Termin.';
        }
        if ($last > $first->modify('+' . self::MAX_YEARS . ' years')) {
            return 'Wiederholungen reichen höchstens ' . self::MAX_YEARS . ' Jahre weit.';
        }
        if ($every < 1 || $every > 52) {
            return 'Bitte eine Zahl von 1 bis 52 angeben.';
        }
        if (!isset(self::UNITS[$unit])) {
            return 'Bitte wählen Sie, in welchem Abstand wiederholt wird.';
        }

        $dates = [];
        for ($step = 0; ; $step++) {
            $date = self::nth($first, $step * $every, $unit);
            if ($date > $last) {
                break;
            }
            $dates[] = $date->format('Y-m-d');
            if (count($dates) > self::MAX_DATES) {
                return 'Das wären mehr als ' . self::MAX_DATES . ' Termine. Bitte den Zeitraum verkürzen oder den Abstand vergrößern.';
            }
        }
        return $dates;
    }

    /** "Alle 2 Wochen", "Jeden Monat am 2. Freitag" - the rule in words. */
    public static function describe(int $every, string $unit, string $start): string
    {
        $every = max(1, $every);
        $day = self::parse($start);
        return match ($unit) {
            'tage' => $every === 1 ? 'Jeden Tag' : 'Alle ' . $every . ' Tage',
            'wochen' => $every === 1 ? 'Jede Woche' : 'Alle ' . $every . ' Wochen',
            'monate' => ($every === 1 ? 'Jeden Monat' : 'Alle ' . $every . ' Monate') . ($day !== null ? ' am ' . $day->format('j') . '.' : ''),
            default => ($every === 1 ? 'Jeden Monat ' : 'Alle ' . $every . ' Monate ') . self::weekdayLabel($start),
        };
    }

    /** "am 2. Freitag", "am letzten Freitag" - for the monthly weekday rule. */
    public static function weekdayLabel(string $start): string
    {
        $date = self::parse($start);
        if ($date === null) {
            return '';
        }
        $weekday = self::WEEKDAYS[(int)$date->format('w')];
        $n = intdiv((int)$date->format('j') - 1, 7) + 1;
        return $n >= 5 ? 'am letzten ' . $weekday : 'am ' . $n . '. ' . $weekday;
    }

    /**
     * Status of each date compared to what is stored, as in the XLSX
     * import: same day, type and place (title for events) = exists.
     *
     * @param list<string> $dates
     * @return array<string, array{exists: bool, note: string}> date => status
     */
    public static function check(array $dates, string $type, string $place, string $title): array
    {
        $result = [];
        if ($dates === []) {
            return $result;
        }
        $stored = Db::select(
            'SELECT typ, datum, ort, titel FROM ' . Db::table(Events::TABLE) . ' WHERE datum BETWEEN :from AND :to AND typ = :typ',
            ['from' => min($dates), 'to' => max($dates), 'typ' => $type]
        );
        $keys = [];
        $days = [];
        foreach ($stored as $entry) {
            $keys[XlsxImport::key((string)$entry->typ, (string)$entry->datum, (string)$entry->ort, (string)$entry->titel)] = true;
            $days[(string)$entry->datum][] = $type === 'veranstaltung' ? (string)$entry->titel : (string)$entry->ort;
        }

        foreach ($dates as $date) {
            $exists = isset($keys[XlsxImport::key($type, $date, $place, $title)]);
            $note = $exists ? 'Schon vorhanden' : '';
            if (!$exists && isset($days[$date])) {
                $note = 'Am selben Tag gibt es schon: ' . implode(', ', array_filter($days[$date]));
            }
            $result[$date] = ['exists' => $exists, 'note' => $note];
        }
        return $result;
    }

    /** The date $count units after $first. */
    private static function nth(\DateTimeImmutable $first, int $count, string $unit): \DateTimeImmutable
    {
        if ($count === 0) {
            return $first;
        }
        return match ($unit) {
            'tage' => $first->modify('+' . $count . ' days'),
            'wochen' => $first->modify('+' . (7 * $count) . ' days'),
            'monate' => self::sameDay($first, $count),
            default => self::sameWeekday($first, $count),
        };
    }

    /** Same day of the month; the 31st becomes the last day of shorter months. */
    private static function sameDay(\DateTimeImmutable $first, int $months): \DateTimeImmutable
    {
        $month = $first->modify('first day of this month')->modify('+' . $months . ' months');
        $day = min((int)$first->format('j'), (int)$month->format('t'));
        return $month->setDate((int)$month->format('Y'), (int)$month->format('n'), $day);
    }

    /** Same n-th weekday of the month; a 5th one counts as the last one. */
    private static function sameWeekday(\DateTimeImmutable $first, int $months): \DateTimeImmutable
    {
        $weekday = (int)$first->format('w');
        $n = intdiv((int)$first->format('j') - 1, 7) + 1;
        $month = $first->modify('first day of this month')->modify('+' . $months . ' months');

        if ($n >= 5) {
            $day = $month->modify('last day of this month');
            while ((int)$day->format('w') !== $weekday) {
                $day = $day->modify('-1 day');
            }
            return $day;
        }
        $day = $month;
        while ((int)$day->format('w') !== $weekday) {
            $day = $day->modify('+1 day');
        }
        return $day->modify('+' . (7 * ($n - 1)) . ' days');
    }

    private static function parse(string $iso): ?\DateTimeImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $iso) !== 1) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $iso, Events::timezone());
        return $date !== false && $date->format('Y-m-d') === $iso ? $date : null;
    }
}
