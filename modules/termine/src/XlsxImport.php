<?php

namespace Pms\Modules\Termine;

use Pms\Data\Db;

/**
 * Turns the rows of a spreadsheet into schedule entries.
 *
 * The wizard in the backend lets the user say which column holds what
 * (Mapping); this class reads the rows with that mapping, checks them, and
 * marks duplicates - against the entries already stored and within the
 * file itself.
 *
 * Mapping keys: date, time, place, title, type, groups - each a 0-based
 * column index or -1 for "none". type_mode is "auto" (rows with a title
 * are events), "probe", "veranstaltung" or "column". default_groups are
 * group ids for rows without a group column value. year is used for dates
 * written without a year ("04.12."); like the former plans, the year rolls
 * over when the month goes back.
 */
final class XlsxImport
{
    /** A row that would be imported. */
    public const NEW = 'new';
    /** The same entry exists already. */
    public const EXISTS = 'exists';
    /** The same entry appears earlier in the file. */
    public const REPEATED = 'repeated';
    /** On that day there is already an entry of the same type, with another text. */
    public const SIMILAR = 'similar';
    /** The row cannot be imported (no valid date, no place for a rehearsal …). */
    public const INVALID = 'invalid';

    /**
     * @param list<list<string>> $rows
     * @param array{header: bool, date: int, time: int, place: int, title: int, type: int, groups: int, type_mode: string, default_groups: list<int>, year: int} $map
     * @return list<array{index: int, line: int, typ: string, datum: string, uhrzeit: string, ort: string, titel: string, groups: list<int>, status: string, notes: list<string>}>
     */
    public static function analyse(array $rows, array $map): array
    {
        $groupsByName = [];
        foreach (Events::groups() as $group) {
            $groupsByName[mb_strtolower((string)$group->name)] = (int)$group->id;
            $groupsByName[mb_strtolower((string)$group->slug)] = (int)$group->id;
        }

        $year = $map['year'];
        $previousMonth = 0;
        $result = [];

        foreach ($rows as $index => $row) {
            if ($index === 0 && $map['header']) {
                continue;
            }
            $cell = static fn(int $column): string => $column >= 0 ? trim((string)($row[$column] ?? '')) : '';
            $notes = [];

            [$date, $timeFromDate] = self::date($cell($map['date']), $year, $previousMonth);
            $time = self::time($cell($map['time']));
            if ($time === '' && $cell($map['time']) !== '') {
                $notes[] = 'Uhrzeit „' . $cell($map['time']) . '“ nicht erkannt';
            }
            if ($time === '') {
                $time = $timeFromDate;
            }

            $place = $cell($map['place']);
            $title = $cell($map['title']);

            // Without a time column the time is often written into the text:
            // "17:30 Uhr Weihnachtsfeier" or "Schmalkalden, 19 Uhr!"
            if ($time === '' && preg_match('/^(\d{1,2})(?:[:.](\d{2}))?\s*Uhr\b\s*:?\s*(.+)$/u', $title, $m) === 1 && (int)$m[1] < 24) {
                $time = sprintf('%02d:%02d', (int)$m[1], (int)($m[2] !== '' ? $m[2] : 0));
                $title = trim($m[3]);
            }
            if ($time === '') {
                [$place, $time] = Events::splitPlaceTime($place);
            }
            $type = match ($map['type_mode']) {
                'probe', 'veranstaltung' => $map['type_mode'],
                'column' => self::type($cell($map['type']), $title),
                default => $title !== '' ? 'veranstaltung' : 'probe',
            };

            $groups = $map['default_groups'];
            $groupText = $cell($map['groups']);
            if ($groupText !== '') {
                $groups = [];
                foreach (preg_split('/\s*(?:[,;\/+&]|\bund\b)\s*/iu', $groupText) ?: [] as $name) {
                    $name = mb_strtolower(trim($name));
                    if ($name === '') {
                        continue;
                    }
                    if (isset($groupsByName[$name])) {
                        $groups[] = $groupsByName[$name];
                    } else {
                        $notes[] = 'Gruppe „' . $name . '“ unbekannt';
                    }
                }
            }

            $status = self::NEW;
            if ($date === '') {
                $status = self::INVALID;
                $notes[] = $cell($map['date']) === '' ? 'Kein Datum' : 'Datum „' . $cell($map['date']) . '“ nicht erkannt';
            } elseif ($type === 'probe' && $place === '') {
                $status = self::INVALID;
                $notes[] = 'Probe ohne Ort';
            } elseif ($type === 'veranstaltung' && $title === '') {
                $status = self::INVALID;
                $notes[] = 'Veranstaltung ohne Titel';
            } elseif (mb_strlen($place) > 120 || mb_strlen($title) > 200) {
                $status = self::INVALID;
                $notes[] = 'Ort oder Titel zu lang';
            }

            // Rows that are entirely empty in the mapped columns are noise, not errors
            if ($status === self::INVALID && $cell($map['date']) === '' && $place === '' && $title === '') {
                continue;
            }

            $result[] = [
                'index' => $index,
                'line' => $index + 1,
                'typ' => $type,
                'datum' => $date,
                'uhrzeit' => $time,
                'ort' => $place,
                'titel' => $title,
                'groups' => array_values(array_unique($groups)),
                'status' => $status,
                'notes' => $notes,
            ];
        }

        return self::markDuplicates($result);
    }

    /**
     * Stores the chosen rows. Rows that are invalid are skipped even when
     * chosen; everything else is the user's decision after the preview.
     *
     * @param list<array{index: int, typ: string, datum: string, uhrzeit: string, ort: string, titel: string, groups: list<int>, status: string}> $analysed
     * @param list<int> $chosen Row indexes
     */
    public static function store(array $analysed, array $chosen): int
    {
        $chosen = array_flip($chosen);
        $count = 0;
        foreach ($analysed as $row) {
            if (!isset($chosen[$row['index']]) || $row['status'] === self::INVALID) {
                continue;
            }
            $id = Db::insert(Events::TABLE, [
                'typ' => $row['typ'],
                'datum' => $row['datum'],
                'uhrzeit' => $row['uhrzeit'],
                'ort' => $row['ort'],
                'titel' => $row['typ'] === 'veranstaltung' ? $row['titel'] : '',
                // Columns of version 1.0, see schema.sql
                'chor' => 0,
                'bergfreunde' => 0,
            ]);
            if ($id > 0) {
                Events::setGroups($id, $row['groups']);
                $count++;
            }
        }
        return $count;
    }

    /**
     * Comparison key of an entry: type, date and the text that tells
     * entries of one day apart - the title of an event, the place of a
     * rehearsal. Case and surrounding space do not count.
     */
    public static function key(string $type, string $date, string $place, string $title): string
    {
        $text = $type === 'veranstaltung' ? $title : $place;
        return $type . '|' . $date . '|' . mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', $text)));
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function markDuplicates(array $rows): array
    {
        $dates = array_filter(array_column($rows, 'datum'));
        if ($dates === []) {
            return $rows;
        }

        $existing = [];
        $existingDays = [];
        $stored = Db::select(
            'SELECT typ, datum, ort, titel FROM ' . Db::table(Events::TABLE) . ' WHERE datum BETWEEN :from AND :to',
            ['from' => min($dates), 'to' => max($dates)]
        );
        foreach ($stored as $entry) {
            $existing[self::key((string)$entry->typ, (string)$entry->datum, (string)$entry->ort, (string)$entry->titel)] = true;
            $existingDays[$entry->typ . '|' . $entry->datum][] = (string)$entry->typ === 'veranstaltung' ? (string)$entry->titel : (string)$entry->ort;
        }

        $seen = [];
        foreach ($rows as &$row) {
            if ($row['status'] === self::INVALID) {
                continue;
            }
            $key = self::key($row['typ'], $row['datum'], $row['ort'], $row['titel']);
            if (isset($existing[$key])) {
                $row['status'] = self::EXISTS;
            } elseif (isset($seen[$key])) {
                $row['status'] = self::REPEATED;
                $row['notes'][] = 'Doppelt in der Datei (wie Zeile ' . $seen[$key] . ')';
            } elseif (isset($existingDays[$row['typ'] . '|' . $row['datum']])) {
                $row['status'] = self::SIMILAR;
                $row['notes'][] = 'Am selben Tag gibt es schon: ' . implode(', ', $existingDays[$row['typ'] . '|' . $row['datum']]);
            }
            $seen[$key] ??= $row['line'];
        }
        unset($row);

        return $rows;
    }

    /**
     * Reads a date: "2026-12-04", "04.12.2026", "4.12.26", "04.12." (year
     * from $year, rolling over), each optionally with a weekday in front
     * ("Freitag, 04.12.") and a time after it.
     *
     * @return array{0: string, 1: string} ISO date ('' if not a date) and time ('' if none)
     */
    public static function date(string $value, int &$year, int &$previousMonth): array
    {
        $value = trim((string)preg_replace('/^\p{L}+\.?,?\s+/u', '', trim($value)));
        $time = '';
        if (preg_match('/\s+(\d{1,2}[:.]\d{2}(?::\d{2})?(?:\s*Uhr)?|\d{1,2}\s*Uhr)$/u', $value, $m) === 1) {
            $time = self::time($m[1]);
            $value = trim(substr($value, 0, -strlen($m[0])));
        }

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) === 1) {
            [$y, $mo, $d] = [(int)$m[1], (int)$m[2], (int)$m[3]];
        } elseif (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{2}|\d{4})$/', $value, $m) === 1) {
            [$d, $mo, $y] = [(int)$m[1], (int)$m[2], (int)$m[3]];
            if ($y < 100) {
                $y += 2000;
            }
        } elseif (preg_match('/^(\d{1,2})\.(\d{1,2})\.?$/', $value, $m) === 1) {
            [$d, $mo] = [(int)$m[1], (int)$m[2]];
            // The month goes back (December to January): a new year begins
            if ($mo < $previousMonth) {
                $year++;
            }
            $y = $year;
        } else {
            return ['', ''];
        }

        if (!checkdate($mo, $d, $y)) {
            return ['', ''];
        }
        $year = $y;
        $previousMonth = $mo;
        return [sprintf('%04d-%02d-%02d', $y, $mo, $d), $time];
    }

    /** "20:00", "20.00", "20 Uhr", "20:00 Uhr", "20:00:00" as HH:MM; '' otherwise. */
    public static function time(string $value): string
    {
        $value = trim($value);
        if (preg_match('/^(\d{1,2})(?:[:.](\d{2}))?(?::\d{2})?\s*(?:Uhr)?$/iu', $value, $m) !== 1) {
            return '';
        }
        if (!isset($m[2]) && !str_contains(strtolower($value), 'uhr')) {
            return '';
        }
        $hour = (int)$m[1];
        $minute = (int)($m[2] ?? 0);
        return $hour < 24 && $minute < 60 ? sprintf('%02d:%02d', $hour, $minute) : '';
    }

    /** Type from a type column; falls back to "a title makes it an event". */
    private static function type(string $value, string $title): string
    {
        $value = mb_strtolower($value);
        if (preg_match('/probe|singstunde|übungsstunde/u', $value) === 1) {
            return 'probe';
        }
        if (preg_match('/veranst|termin|auftritt|konzert|feier|fest|ständchen/u', $value) === 1) {
            return 'veranstaltung';
        }
        return $title !== '' ? 'veranstaltung' : 'probe';
    }

    /**
     * Guesses the mapping from a header row.
     *
     * @param list<string> $header
     * @return array{date: int, time: int, place: int, title: int, type: int, groups: int}
     */
    public static function guess(array $header): array
    {
        $guess = ['date' => -1, 'time' => -1, 'place' => -1, 'title' => -1, 'type' => -1, 'groups' => -1];
        $patterns = [
            // Anchored where a short word would match inside another
            // ("tag" in "Wochentag", "wo" in "Wochentag")
            'date' => '/datum|^date$|^tag$/u',
            'time' => '/uhrzeit|^zeit|beginn|^uhr|^time$/u',
            'place' => '/^(ort|wo|place|location)\b|treffpunkt|veranstaltungsort/u',
            'title' => '/titel|^veranstaltung$|bezeichnung|^termin|anlass|^was$|^title$|beschreibung/u',
            'type' => '/^typ|^art$|^type$/u',
            'groups' => '/gruppe|^chor|^group/u',
        ];
        foreach ($header as $column => $text) {
            $text = mb_strtolower(trim($text));
            foreach ($patterns as $field => $pattern) {
                if ($guess[$field] === -1 && $text !== '' && preg_match($pattern, $text) === 1) {
                    $guess[$field] = $column;
                    continue 2;
                }
            }
        }
        return $guess;
    }

    /** Whether the first row looks like headings rather than data. */
    public static function looksLikeHeader(array $row): bool
    {
        $year = (int)date('Y');
        $month = 0;
        foreach ($row as $value) {
            if (self::date((string)$value, $year, $month)[0] !== '') {
                return false;
            }
        }
        return implode('', $row) !== '';
    }
}
