<?php

namespace Pms\Modules\Termine;

use Pms\Data\Db;

/**
 * Data access and date helpers for rehearsals, events, groups and places.
 *
 * All dates are calendar dates in Europe/Berlin; an entry counts as
 * upcoming for the whole of its day.
 */
final class Events
{
    public const TABLE = 'mod_termine_event';
    public const GROUP = 'mod_termine_group';
    public const LINK = 'mod_termine_event_group';
    public const PLACE = 'mod_termine_place';

    public const TYPES = ['probe' => 'Probe', 'veranstaltung' => 'Veranstaltung'];

    /** Group ids that would clash with the fixed placeholders #termine_naechste# etc. */
    public const RESERVED_SLUGS = ['naechste', 'liste', 'kalender', 'erinnerung'];

    private const WEEKDAYS = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'];

    public const MONTHS = [
        1 => 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni',
        'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember',
    ];

    /** @var list<object>|null */
    private static ?array $groups = null;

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

    // -----------------------------------------------------------------
    // Groups
    // -----------------------------------------------------------------

    /** @return list<object> All groups in display order */
    public static function groups(): array
    {
        return self::$groups ??= Db::select('SELECT * FROM ' . Db::table(self::GROUP) . ' ORDER BY sort, name');
    }

    /** Forgets the cached groups after a change. */
    public static function forgetGroups(): void
    {
        self::$groups = null;
    }

    public static function group(int $id): ?object
    {
        foreach (self::groups() as $group) {
            if ((int)$group->id === $id) {
                return $group;
            }
        }
        return null;
    }

    public static function groupBySlug(string $slug): ?object
    {
        foreach (self::groups() as $group) {
            if ((string)$group->slug === $slug) {
                return $group;
            }
        }
        return null;
    }

    /** "Sängerkranz Möckers" => "saengerkranz_moeckers" */
    public static function slugFor(string $name): string
    {
        $slug = strtr(mb_strtolower(trim($name)), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
        return trim((string)preg_replace('/[^a-z0-9]+/', '_', $slug), '_');
    }

    public static function validSlug(string $slug): bool
    {
        // "kalender_…" belongs to the calendar placeholder #termine_kalender_<group>#
        return preg_match('/^[a-z0-9][a-z0-9_]{0,40}$/', $slug) === 1
            && !in_array($slug, self::RESERVED_SLUGS, true)
            && !str_starts_with($slug, 'kalender_');
    }

    /** A colour as #rrggbb, or ''. */
    public static function color(string $value): string
    {
        return preg_match('/^#[0-9a-fA-F]{6}$/', $value) === 1 ? strtolower($value) : '';
    }

    /**
     * The groups of several entries at once.
     *
     * @param list<object> $events
     * @return array<int, list<object>> event id => groups in display order
     */
    public static function groupsOf(array $events): array
    {
        $ids = array_map(static fn(object $event): int => (int)$event->id, $events);
        $result = array_fill_keys($ids, []);
        if ($ids === []) {
            return $result;
        }

        $links = [];
        foreach (Db::select('SELECT event, grp FROM ' . Db::table(self::LINK) . ' WHERE event IN (' . implode(',', $ids) . ')') as $row) {
            $links[(int)$row->event][(int)$row->grp] = true;
        }
        foreach (self::groups() as $group) {
            foreach ($ids as $id) {
                if (isset($links[$id][(int)$group->id])) {
                    $result[$id][] = $group;
                }
            }
        }
        return $result;
    }

    /** @return list<int> */
    public static function groupIdsOf(int $eventId): array
    {
        return array_map(
            static fn(object $row): int => (int)$row->grp,
            Db::select('SELECT grp FROM ' . Db::table(self::LINK) . ' WHERE event = :event', ['event' => $eventId])
        );
    }

    /** @param list<int> $groupIds */
    public static function setGroups(int $eventId, array $groupIds): void
    {
        Db::execute('DELETE FROM ' . Db::table(self::LINK) . ' WHERE event = :event', ['event' => $eventId]);
        foreach (array_unique($groupIds) as $groupId) {
            if (self::group($groupId) !== null) {
                Db::execute(
                    'INSERT OR IGNORE INTO ' . Db::table(self::LINK) . ' (event, grp) VALUES (:event, :grp)',
                    ['event' => $eventId, 'grp' => $groupId]
                );
            }
        }
    }

    // -----------------------------------------------------------------
    // Entries
    // -----------------------------------------------------------------

    /**
     * WHERE condition for the entries of a group: its own entries plus the
     * events (not rehearsals) of the group set under "events_from".
     *
     * Lists, calendar and summary all go through this, so inheritance
     * behaves the same everywhere.
     *
     * @param array<string, mixed> $params Receives the bound values
     */
    private static function groupCondition(int $groupId, array &$params): string
    {
        $link = Db::table(self::LINK);
        $params['grp'] = $groupId;
        $condition = 'EXISTS (SELECT 1 FROM ' . $link . ' l WHERE l.event = e.id AND l.grp = :grp)';

        $parent = (int)(self::group($groupId)->events_from ?? 0);
        if ($parent > 0 && $parent !== $groupId && self::group($parent) !== null) {
            $params['parent'] = $parent;
            $condition = '(' . $condition . " OR (e.typ = 'veranstaltung'"
                . ' AND EXISTS (SELECT 1 FROM ' . $link . ' p WHERE p.event = e.id AND p.grp = :parent)))';
        }

        return $condition;
    }

    /**
     * Entries from today on, soonest first.
     *
     * @param int $groupId Restrict to a group (own entries plus inherited
     *                     events, see groupCondition()), or 0 for all
     * @return list<object>
     */
    public static function upcoming(int $groupId = 0, int $limit = 0, string $type = ''): array
    {
        $params = ['today' => self::today()];
        $where = 'e.datum >= :today';
        if ($groupId > 0) {
            $where .= ' AND ' . self::groupCondition($groupId, $params);
        }
        if (isset(self::TYPES[$type])) {
            $where .= ' AND e.typ = :typ';
            $params['typ'] = $type;
        }

        return Db::select(
            'SELECT e.* FROM ' . Db::table(self::TABLE) . ' e WHERE ' . $where . ' ORDER BY e.datum, e.uhrzeit, e.id'
            . ($limit > 0 ? ' LIMIT ' . $limit : ''),
            $params
        );
    }

    /** The first upcoming entry of a type for a group (inherited events included), or null. */
    public static function nextOf(string $type, int $groupId): ?object
    {
        return self::upcoming($groupId, 1, $type)[0] ?? null;
    }

    /**
     * Past entries, most recent first.
     *
     * @param int $groupId Restrict to a group, as in upcoming(), or 0 for all
     * @return list<object>
     */
    public static function past(int $limit, int $groupId = 0): array
    {
        $params = ['today' => self::today()];
        $where = 'e.datum < :today';
        if ($groupId > 0) {
            $where .= ' AND ' . self::groupCondition($groupId, $params);
        }

        return Db::select(
            'SELECT e.* FROM ' . Db::table(self::TABLE) . ' e WHERE ' . $where
            . ' ORDER BY e.datum DESC, e.uhrzeit DESC LIMIT ' . $limit,
            $params
        );
    }

    /**
     * Entries of one month ("2026-12").
     *
     * @param int $groupId Restrict to a group, as in upcoming(), or 0 for all
     * @return list<object>
     */
    public static function ofMonth(string $month, int $groupId = 0): array
    {
        $params = ['month' => $month . '-%'];
        $where = 'e.datum LIKE :month';
        if ($groupId > 0) {
            $where .= ' AND ' . self::groupCondition($groupId, $params);
        }

        return Db::select(
            'SELECT e.* FROM ' . Db::table(self::TABLE) . ' e WHERE ' . $where . ' ORDER BY e.datum, e.uhrzeit, e.id',
            $params
        );
    }

    // -----------------------------------------------------------------
    // Places
    // -----------------------------------------------------------------

    /** @return list<object> Maintained places */
    public static function placeList(): array
    {
        return Db::select('SELECT * FROM ' . Db::table(self::PLACE) . ' ORDER BY name');
    }

    /**
     * Places for the suggestion list: the maintained ones. Only while none
     * are maintained, every place used so far - otherwise every spelling
     * ever typed or imported ends up in the list.
     *
     * @return list<string>
     */
    public static function places(): array
    {
        $places = array_map(static fn(object $place): string => (string)$place->name, self::placeList());
        if ($places !== []) {
            return $places;
        }
        foreach (Db::select('SELECT DISTINCT ort FROM ' . Db::table(self::TABLE) . " WHERE ort != '' ORDER BY ort") as $row) {
            if (!in_array((string)$row->ort, $places, true)) {
                $places[] = (string)$row->ort;
            }
        }
        return $places;
    }

    /**
     * Every place used by an entry, with how often.
     *
     * @return list<object{ort: string, n: int}>
     */
    public static function usedPlaces(): array
    {
        return Db::select(
            'SELECT ort, COUNT(*) AS n FROM ' . Db::table(self::TABLE) . " WHERE ort != '' GROUP BY ort ORDER BY ort"
        );
    }

    /**
     * Splits a time written at the end of a place: "Mittelschmalkalden,
     * 19:30 Uhr!!" => ["Mittelschmalkalden", "19:30"]. The former plans had
     * no field for the time, so it ended up in the text.
     *
     * @return array{0: string, 1: string} place, and the time or ''
     */
    public static function splitPlaceTime(string $place): array
    {
        if (preg_match('/^(.*?)[\s,;:-]*\b(\d{1,2})(?:[:.](\d{2}))?\s*Uhr\b[\s!.]*$/u', trim($place), $m) !== 1) {
            return [trim($place), ''];
        }
        $hour = (int)$m[2];
        $minute = (int)($m[3] ?? 0);
        // "Probe um 19 Uhr": the connecting word goes with the time
        $rest = trim((string)preg_replace('/\s+(um|ab|gegen)$/iu', '', trim($m[1])));
        if ($hour > 23 || $minute > 59 || $rest === '') {
            return [trim($place), ''];
        }
        return [$rest, sprintf('%02d:%02d', $hour, $minute)];
    }

    /** @return array<string, string> lower-case place name => colour */
    public static function placeColors(): array
    {
        $colors = [];
        foreach (self::placeList() as $place) {
            if (self::color((string)$place->color) !== '') {
                $colors[mb_strtolower((string)$place->name)] = (string)$place->color;
            }
        }
        return $colors;
    }

    // -----------------------------------------------------------------
    // Formatting
    // -----------------------------------------------------------------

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

    /**
     * The time to show for an entry: its own, or for a rehearsal without one
     * the default time of its groups ("probe_uhrzeit"), the context group
     * first, then the others in display order.
     *
     * @param list<object> $groups The entry's groups
     */
    public static function displayTime(object $event, array $groups, ?object $context = null): string
    {
        if ((string)$event->uhrzeit !== '' || (string)$event->typ !== 'probe') {
            return (string)$event->uhrzeit;
        }
        foreach ($context !== null ? [$context, ...$groups] : $groups as $group) {
            $time = self::time((string)($group->probe_uhrzeit ?? ''));
            if ($time !== '') {
                return $time;
            }
        }
        return '';
    }

    /** "16 Uhr" or "14:30 Uhr"; '' without a time. */
    public static function timeLabel(string $time): string
    {
        if (self::time($time) === '') {
            return '';
        }
        return (str_ends_with($time, ':00') ? (string)(int)substr($time, 0, 2) : $time) . ' Uhr';
    }
}
