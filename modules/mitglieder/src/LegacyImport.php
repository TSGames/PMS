<?php

namespace Pms\Modules\Mitglieder;

use Pms\Data\Db;

/**
 * One-time import of members that were kept as variables.
 *
 * Before this module, each member was a variable named #mitglied_<n>#
 * whose value held one field per line:
 *
 *     Simon            last name
 *     Thomas           first name
 *     15.05.1961       birthday
 *                      wedding day (often empty)
 *     1987             year of joining
 *     thomas_s.jpg     portrait, stored as <prefix><file>
 *     Bass 2           voice
 *     w                choir flag: "w" for the second choir, otherwise empty
 *
 * A [php] block in a page turned these into the member list. The import
 * remembers the variable name per member, so running it twice does not
 * create duplicates.
 */
final class LegacyImport
{
    /** @return list<object> The variables that hold a member */
    public static function variables(): array
    {
        return Db::select(
            'SELECT searcher, replacer FROM ' . Db::table('dynamic')
            . " WHERE searcher LIKE '#mitglied\\_%' ESCAPE '\\' ORDER BY id"
        );
    }

    /** @return array<string, true> Variable names that were imported already */
    public static function imported(): array
    {
        $keys = [];
        foreach (Db::select('SELECT legacy_key FROM ' . Db::table(Members::MEMBER) . " WHERE legacy_key != ''") as $row) {
            $keys[(string)$row->legacy_key] = true;
        }
        return $keys;
    }

    /**
     * Splits the value of a variable into its fields.
     *
     * Lines are separated by <br> or by a line break, depending on how the
     * variable was saved.
     *
     * @return array{lastname: string, firstname: string, birthday: string, wedding: string, joined: int, image: string, voice: string, flag: string}
     */
    public static function parse(string $value): array
    {
        $lines = preg_split('/[ \t]*<br\s*\/?>\r?\n?|\r?\n/i', $value) ?: [];
        $field = static fn(int $index): string => trim(html_entity_decode(
            strip_tags((string)($lines[$index] ?? '')),
            ENT_QUOTES | ENT_HTML5,
            'UTF-8'
        ));

        return [
            'lastname' => $field(0),
            'firstname' => $field(1),
            'birthday' => Members::isoDate($field(2)),
            'wedding' => Members::isoDate($field(3)),
            'joined' => preg_match('/^\d{4}$/', $field(4)) === 1 ? (int)$field(4) : 0,
            'image' => basename($field(5)),
            'voice' => self::voiceLabel($field(6)),
            'flag' => strtolower($field(7)),
        ];
    }

    /** "Bass 2" was the old spelling of "2. Bass". */
    public static function voiceLabel(string $value): string
    {
        return preg_match('/^(\p{L}+)\s*(\d)$/u', $value, $m) === 1 ? $m[2] . '. ' . $m[1] : $value;
    }

    /**
     * Imports every member variable that is not imported yet.
     *
     * @param int    $defaultChoir Choir for members without a flag
     * @param int    $flaggedChoir Choir for members flagged "w"
     * @param string $imagePrefix  Path prefix of the old portraits, relative to the webroot
     * @return array{members: int, images: int}
     */
    public static function run(int $defaultChoir, int $flaggedChoir, string $imagePrefix): array
    {
        $done = self::imported();
        $voices = array_flip(array_map('mb_strtolower', Members::optionLabels('voice')));
        $result = ['members' => 0, 'images' => 0];

        foreach (self::variables() as $variable) {
            $key = (string)$variable->searcher;
            if (isset($done[$key])) {
                continue;
            }

            $data = self::parse((string)$variable->replacer);
            if ($data['lastname'] === '' && $data['firstname'] === '') {
                continue;
            }

            // A voice that is not selectable yet becomes selectable
            $voice = 0;
            if ($data['voice'] !== '') {
                $lookup = mb_strtolower($data['voice']);
                if (!isset($voices[$lookup])) {
                    $voices[$lookup] = Db::insert(Members::OPTION, ['grp' => 'voice', 'label' => $data['voice']]);
                }
                $voice = (int)$voices[$lookup];
            }

            $id = Db::insert(Members::MEMBER, [
                'lastname' => $data['lastname'],
                'firstname' => $data['firstname'],
                'birthday' => $data['birthday'],
                'wedding' => $data['wedding'],
                'joined' => $data['joined'],
                'voice' => $voice,
                'choir' => $data['flag'] === 'w' ? $flaggedChoir : $defaultChoir,
                'legacy_key' => $key,
            ]);
            if ($id <= 0) {
                continue;
            }
            $result['members']++;

            $source = self::imageSource($imagePrefix, $data['image']);
            if ($source !== '' && Members::storeImage($id, $source) === '') {
                $result['images']++;
            }
        }

        return $result;
    }

    /** Full path of an old portrait, or '' if it is missing or outside the webroot. */
    private static function imageSource(string $prefix, string $file): string
    {
        if ($file === '' || !self::validPrefix($prefix)) {
            return '';
        }
        $path = realpath($prefix . $file);
        $root = realpath('.');
        return $path !== false && $root !== false && str_starts_with($path, $root . DIRECTORY_SEPARATOR) && is_file($path)
            ? $path
            : '';
    }

    /** A relative path below the webroot, such as "bilder/portraets/pass_". */
    public static function validPrefix(string $prefix): bool
    {
        return preg_match('#^[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]*)*$#', $prefix) === 1;
    }
}
