<?php

namespace Pms\Modules\Termine;

/**
 * Reads the sheets of an XLSX file as rows of cell texts.
 *
 * Unlike parse_xlsx_to_text() in functions_xlsx.php, columns keep their
 * position (an empty cell does not shift the ones after it), and numbers
 * formatted as a date or a time come back as "2026-12-04", "20:00" or
 * "2026-12-04 20:00" instead of a serial number.
 */
final class Xlsx
{
    public const MAX_ROWS = 2000;
    public const MAX_COLUMNS = 26;

    /** Uncompressed size above which a part of the file is refused (zip bombs). */
    private const MAX_PART_BYTES = 20 * 1024 * 1024;

    /** Built-in number formats that show a date, a time, or both. */
    private const DATE_FORMATS = [14, 15, 16, 17, 22];
    private const TIME_FORMATS = [18, 19, 20, 21, 45, 46, 47];

    /**
     * @return array<string, list<list<string>>> sheet name => rows of cell texts
     * @throws \RuntimeException with a message for the user interface
     */
    public static function read(string $file): array
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('Auf dem Server fehlt die PHP-Erweiterung "zip".');
        }
        $zip = new \ZipArchive();
        if ($zip->open($file) !== true) {
            throw new \RuntimeException('Die Datei ist keine gültige XLSX-Datei.');
        }

        try {
            $strings = self::sharedStrings($zip);
            [$dateStyles, $timeStyles] = self::styles($zip);

            $sheets = [];
            foreach (self::sheetFiles($zip) as $name => $path) {
                $xml = self::part($zip, $path);
                if ($xml === null) {
                    continue;
                }
                $sheets[$name] = self::rows($xml, $strings, $dateStyles, $timeStyles);
            }
        } finally {
            $zip->close();
        }

        if ($sheets === []) {
            throw new \RuntimeException('Die Datei enthält keine lesbare Tabelle.');
        }
        return $sheets;
    }

    /** Column index (0-based) to letter: 0 => "A". */
    public static function columnLetter(int $index): string
    {
        $letters = '';
        for ($index++; $index > 0; $index = intdiv($index - 1, 26)) {
            $letters = chr(65 + ($index - 1) % 26) . $letters;
        }
        return $letters;
    }

    private static function part(\ZipArchive $zip, string $name): ?\SimpleXMLElement
    {
        $stat = $zip->statName($name);
        if ($stat === false) {
            return null;
        }
        if ((int)$stat['size'] > self::MAX_PART_BYTES) {
            throw new \RuntimeException('Die Datei ist zu groß.');
        }
        $content = $zip->getFromName($name);
        if (!is_string($content)) {
            return null;
        }
        // LIBXML_NONET: never fetch anything an XML file refers to
        $xml = simplexml_load_string($content, \SimpleXMLElement::class, LIBXML_NONET);
        return $xml === false ? null : $xml;
    }

    /** @return list<string> */
    private static function sharedStrings(\ZipArchive $zip): array
    {
        $xml = self::part($zip, 'xl/sharedStrings.xml');
        $strings = [];
        foreach ($xml !== null ? $xml->si : [] as $item) {
            $strings[] = self::text($item);
        }
        return $strings;
    }

    /** Text of a string item: plain <t> or rich text runs <r><t>. */
    private static function text(\SimpleXMLElement $item): string
    {
        if (isset($item->t)) {
            return (string)$item->t;
        }
        $text = '';
        foreach ($item->r as $run) {
            $text .= (string)$run->t;
        }
        return $text;
    }

    /**
     * Which cell styles show a date and which a time.
     *
     * @return array{0: array<int, true>, 1: array<int, true>}
     */
    private static function styles(\ZipArchive $zip): array
    {
        $xml = self::part($zip, 'xl/styles.xml');
        if ($xml === null) {
            return [[], []];
        }

        // Custom formats: a date has d or y, a time has h or s (m is both)
        $custom = [];
        foreach ($xml->numFmts->numFmt ?? [] as $format) {
            $code = strtolower((string)preg_replace('/"[^"]*"|\[[^\]]*\]|\\\\./', '', (string)$format['formatCode']));
            $custom[(int)$format['numFmtId']] = [
                'date' => preg_match('/[dy]/', $code) === 1,
                'time' => preg_match('/[hs]/', $code) === 1,
            ];
        }

        $dates = [];
        $times = [];
        $index = 0;
        foreach ($xml->cellXfs->xf ?? [] as $style) {
            $id = (int)$style['numFmtId'];
            $isDate = in_array($id, self::DATE_FORMATS, true) || ($custom[$id]['date'] ?? false);
            $isTime = in_array($id, self::TIME_FORMATS, true) || in_array($id, [22], true) || ($custom[$id]['time'] ?? false);
            if ($isDate) {
                $dates[$index] = true;
            }
            if ($isTime) {
                $times[$index] = true;
            }
            $index++;
        }
        return [$dates, $times];
    }

    /** @return array<string, string> sheet name => path inside the file */
    private static function sheetFiles(\ZipArchive $zip): array
    {
        $workbook = self::part($zip, 'xl/workbook.xml');
        $rels = self::part($zip, 'xl/_rels/workbook.xml.rels');
        if ($workbook === null || $rels === null) {
            throw new \RuntimeException('Die Datei ist keine gültige XLSX-Datei.');
        }

        $targets = [];
        foreach ($rels->Relationship as $rel) {
            $target = ltrim((string)$rel['Target'], '/');
            $targets[(string)$rel['Id']] = str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;
        }

        $files = [];
        foreach ($workbook->sheets->sheet ?? [] as $sheet) {
            $id = (string)$sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
            if (isset($targets[$id])) {
                $files[(string)$sheet['name']] = $targets[$id];
            }
        }
        return $files;
    }

    /**
     * @param list<string>     $strings
     * @param array<int, true> $dateStyles
     * @param array<int, true> $timeStyles
     * @return list<list<string>>
     */
    private static function rows(\SimpleXMLElement $sheet, array $strings, array $dateStyles, array $timeStyles): array
    {
        $rows = [];
        foreach ($sheet->sheetData->row ?? [] as $row) {
            if (count($rows) >= self::MAX_ROWS) {
                break;
            }
            $cells = [];
            $next = 0;
            foreach ($row->c as $cell) {
                // "C7" => column 2; without a reference the cell follows the previous one
                $column = preg_match('/^([A-Z]+)\d+$/', (string)$cell['r'], $m) === 1 ? self::columnIndex($m[1]) : $next;
                $next = $column + 1;
                if ($column >= self::MAX_COLUMNS) {
                    continue;
                }
                $cells[$column] = self::value($cell, $strings, $dateStyles, $timeStyles);
            }
            if ($cells === [] || implode('', $cells) === '') {
                continue;
            }
            $line = array_fill(0, max(array_keys($cells)) + 1, '');
            foreach ($cells as $column => $value) {
                $line[$column] = $value;
            }
            $rows[] = $line;
        }
        return $rows;
    }

    private static function columnIndex(string $letters): int
    {
        $index = 0;
        foreach (str_split($letters) as $letter) {
            $index = $index * 26 + (ord($letter) - 64);
        }
        return $index - 1;
    }

    /**
     * @param list<string>     $strings
     * @param array<int, true> $dateStyles
     * @param array<int, true> $timeStyles
     */
    private static function value(\SimpleXMLElement $cell, array $strings, array $dateStyles, array $timeStyles): string
    {
        $type = (string)$cell['t'];
        if ($type === 's') {
            return trim($strings[(int)$cell->v] ?? '');
        }
        if ($type === 'inlineStr') {
            return trim(self::text($cell->is));
        }
        $raw = trim((string)$cell->v);
        if ($type === 'b') {
            return $raw === '1' ? 'ja' : 'nein';
        }
        if ($raw === '' || !is_numeric($raw) || ($type !== '' && $type !== 'n')) {
            return $raw;
        }

        $style = (int)$cell['s'];
        $isDate = isset($dateStyles[$style]);
        $isTime = isset($timeStyles[$style]);
        if (!$isDate && !$isTime) {
            return $raw;
        }

        $number = (float)$raw;
        $days = (int)floor($number);
        $minutes = (int)round(($number - $days) * 1440);
        if ($minutes >= 1440) {
            $days++;
            $minutes -= 1440;
        }
        $time = sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
        if (!$isDate) {
            return $time;
        }
        // Serial day 1 is 1900-01-01; Excel counts a 29 February 1900 that never was
        $date = (new \DateTimeImmutable('1899-12-30'))->modify('+' . $days . ' days')->format('Y-m-d');
        return $isTime && $minutes > 0 ? $date . ' ' . $time : $date;
    }
}
