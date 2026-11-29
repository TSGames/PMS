<?php

namespace Pms\Modules\Termine;

use Pms\Data\Db;

/**
 * Import of the rehearsal plans that were kept as ordinary content items.
 *
 * Before this module, each plan was a content item in a fixed subcategory
 * (one for the Chorgemeinschaft, one for the Bergfreunde), and a [php]
 * variable read them. A plan is plain text:
 *
 *     2026                       first line: the year
 *     16.10. Möckers             one line per rehearsal: day.month. place
 *     23.10. Wernshausen
 *                                blank line
 *     21.11. 16 Uhr: Jahresendkonzert in der Stadtkirche
 *                                one line per further date: day.month. text
 *
 * The year rolls over when the month goes back (December to January). A
 * Bergfreunde plan without further dates of its own took those of the
 * Chorgemeinschaft plan with the same name, or else with the same year;
 * the import marks such dates for both groups.
 *
 * Running the import twice does not create duplicates: an entry with the
 * same type, date, place and title is reused and only gets the group flag.
 */
final class LegacyImport
{
    /**
     * Subcategories with how many content items each holds, for the form.
     *
     * @return array<int, string> id => label
     */
    public static function subcategories(): array
    {
        $labels = [];
        $rows = Db::select(
            'SELECT s.id, s.name, c.name AS cat_name, (SELECT COUNT(*) FROM ' . Db::table('item') . ' i WHERE i.subcat = s.id) AS items'
            . ' FROM ' . Db::table('subcat') . ' s LEFT JOIN ' . Db::table('cat') . ' c ON c.id = s.cat'
            . ' ORDER BY c.sort, c.name, s.sort, s.name'
        );
        foreach ($rows as $row) {
            $labels[(int)$row->id] = trim($row->cat_name . ' › ' . $row->name, ' ›')
                . ' (' . (int)$row->items . ' Inhalte, Nr. ' . (int)$row->id . ')';
        }
        return $labels;
    }

    /**
     * Turns stored content into one line per entry with single blank lines
     * between the blocks. The rich editor stores paragraphs, the text mode
     * real line breaks; both end up the same.
     */
    public static function planText(string $content): string
    {
        $text = str_replace("\xC2\xA0", ' ', $content);
        $text = (string)preg_replace('~<p[^>]*>\s*<br\s*/?>\s*</p>~i', '<p></p>', $text);
        $text = (string)preg_replace('~</p>|<br\s*/?>~i', "\n", $text);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // Again after decoding: "&nbsp;" only turns into a no-break space here,
        // and the split into date and place would not see it as a space
        $text = str_replace("\xC2\xA0", ' ', $text);

        $lines = [];
        $blank = true;
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                // Several blank lines in a row count as one
                if (!$blank) {
                    $lines[] = '';
                }
                $blank = true;
                continue;
            }
            $lines[] = $line;
            $blank = false;
        }
        while ($lines !== [] && end($lines) === '') {
            array_pop($lines);
        }

        return implode("\n", $lines);
    }

    /**
     * Reads the entries of one plan.
     *
     * @return list<array{typ: string, datum: string, uhrzeit: string, ort: string, titel: string}>
     */
    public static function parse(string $text): array
    {
        $lines = explode("\n", $text);
        $baseYear = (int)trim((string)array_shift($lines));
        if ($baseYear < 1900 || $baseYear > 2999) {
            return [];
        }

        $entries = [];
        $year = $baseYear;
        $previousMonth = 0;
        $rehearsals = true;
        $started = false;

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                // A blank line right after the year does not separate anything;
                // the further dates count again from the year of the first line
                if ($started && $rehearsals) {
                    $rehearsals = false;
                    $year = $baseYear;
                    $previousMonth = 0;
                }
                continue;
            }

            $parts = preg_split('/\s+/', $line, 2) ?: [];
            $date = explode('.', (string)($parts[0] ?? ''));
            if (count($date) < 2 || !ctype_digit($date[0]) || !ctype_digit($date[1])) {
                continue;
            }
            $started = true;

            $day = (int)$date[0];
            $month = (int)$date[1];
            // The month goes back (December to January): a new year begins
            if ($month < $previousMonth) {
                $year++;
            }
            $previousMonth = $month;
            if (!checkdate($month, $day, $year)) {
                continue;
            }

            $rest = str_replace('Moeckers', 'Möckers', trim((string)($parts[1] ?? '')));
            $entry = [
                'typ' => $rehearsals ? 'probe' : 'veranstaltung',
                'datum' => sprintf('%04d-%02d-%02d', $year, $month, $day),
                'uhrzeit' => '',
                'ort' => $rehearsals ? $rest : '',
                'titel' => $rehearsals ? '' : $rest,
            ];

            // "16 Uhr: Seniorenweihnachtsfeier" or "14:30 Uhr: …" - the time goes to its own field
            if (!$rehearsals && preg_match('/^(\d{1,2})(?:[:.](\d{2}))?\s*Uhr\s*:?\s*(.*)$/u', $rest, $match) === 1 && (int)$match[1] < 24) {
                $entry['uhrzeit'] = sprintf('%02d:%02d', (int)$match[1], (int)($match[2] !== '' ? $match[2] : 0));
                $entry['titel'] = trim($match[3]);
            }
            if ($entry['typ'] === 'veranstaltung' && $entry['titel'] === '') {
                $entry['titel'] = 'Termin';
            }

            $entries[] = $entry;
        }

        return $entries;
    }

    /**
     * Imports the plans of both subcategories.
     *
     * @return array{plans: int, created: int, flagged: int}
     */
    public static function run(int $choirSubcat, int $bergfreundeSubcat): array
    {
        $result = ['plans' => 0, 'created' => 0, 'flagged' => 0];

        $choirPlans = $choirSubcat > 0 ? self::plans($choirSubcat) : [];
        foreach ($choirPlans as $plan) {
            $entries = self::parse($plan['text']);
            $result['plans'] += $entries === [] ? 0 : 1;
            foreach ($entries as $entry) {
                self::store($entry, 'chor', $result);
            }
        }

        foreach ($bergfreundeSubcat > 0 ? self::plans($bergfreundeSubcat) : [] as $plan) {
            $entries = self::parse($plan['text']);
            $result['plans'] += $entries === [] ? 0 : 1;

            // Without further dates of its own, the plan takes those of the
            // Chorgemeinschaft plan with the same name, or else the same year
            $hasFurther = array_filter($entries, static fn(array $entry): bool => $entry['typ'] === 'veranstaltung') !== [];
            if (!$hasFurther) {
                $pick = null;
                foreach ($choirPlans as $candidate) {
                    if ($candidate['name'] === $plan['name']) {
                        $pick = $candidate;
                        break;
                    }
                }
                if ($pick === null) {
                    $year = (int)strtok($plan['text'], "\n");
                    foreach ($choirPlans as $candidate) {
                        if ((int)strtok($candidate['text'], "\n") === $year) {
                            $pick = $candidate;
                            break;
                        }
                    }
                }
                foreach ($pick !== null ? self::parse($pick['text']) : [] as $entry) {
                    if ($entry['typ'] === 'veranstaltung') {
                        $entries[] = $entry;
                    }
                }
            }

            foreach ($entries as $entry) {
                self::store($entry, 'bergfreunde', $result);
            }
        }

        return $result;
    }

    /** @return list<array{name: string, text: string}> */
    private static function plans(int $subcat): array
    {
        $plans = [];
        $rows = Db::select(
            'SELECT name, content FROM ' . Db::table('item') . ' WHERE subcat = :subcat ORDER BY sort DESC, id DESC',
            ['subcat' => $subcat]
        );
        foreach ($rows as $row) {
            $plans[] = ['name' => (string)$row->name, 'text' => self::planText((string)$row->content)];
        }
        return $plans;
    }

    /**
     * Inserts an entry, or marks an identical existing one for the group.
     *
     * @param array{typ: string, datum: string, uhrzeit: string, ort: string, titel: string} $entry
     * @param array{plans: int, created: int, flagged: int} $result
     */
    private static function store(array $entry, string $group, array &$result): void
    {
        $existing = Db::first(
            'SELECT id, ' . $group . ' AS flag FROM ' . Db::table(Events::TABLE)
            . ' WHERE typ = :typ AND datum = :datum AND ort = :ort AND titel = :titel',
            ['typ' => $entry['typ'], 'datum' => $entry['datum'], 'ort' => $entry['ort'], 'titel' => $entry['titel']]
        );

        if ($existing !== null) {
            if ((int)$existing->flag !== 1) {
                Db::update(Events::TABLE, (int)$existing->id, [$group => 1]);
                $result['flagged']++;
            }
            return;
        }

        $entry['chor'] = $group === 'chor' ? 1 : 0;
        $entry['bergfreunde'] = $group === 'bergfreunde' ? 1 : 0;
        if (Db::insert(Events::TABLE, $entry) > 0) {
            $result['created']++;
        }
    }
}
