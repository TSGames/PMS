<?php

namespace Pms\Modules\Mitglieder;

/**
 * What the placeholders show on the website.
 *
 * Everything that comes from the database is escaped here; the registry
 * additionally keeps "[" from leaving the module.
 */
final class View
{
    /** #mitglieder# - all visible members. */
    public static function all(): string
    {
        return self::cards(Members::visible());
    }

    /** #mitglieder_geburtstage# - birthdays of the current month, by day. */
    public static function birthdays(): string
    {
        $month = Members::today()->format('m');

        $members = array_values(array_filter(
            Members::visible(),
            static fn(object $member): bool => substr((string)$member->birthday, 5, 2) === $month
        ));
        usort($members, static fn(object $a, object $b): int
            => strcmp(substr((string)$a->birthday, 8, 2), substr((string)$b->birthday, 8, 2)));

        return self::cards($members);
    }

    /** #mitglieder_anzahl# - number of visible members. */
    public static function count(): string
    {
        return (string)count(Members::visible());
    }

    /** @param list<object> $members */
    private static function cards(array $members): string
    {
        if ($members === []) {
            return '';
        }

        $today = Members::today();
        $html = '<div class="mod-mitglieder">';

        foreach ($members as $member) {
            $color = preg_match('/^#[0-9a-fA-F]{6}$/', (string)$member->choir_color) === 1 ? (string)$member->choir_color : '';
            $html .= '<article class="mitglied"' . ($color === '' ? '' : ' style="--mitglied-farbe:' . $color . '"') . '>';

            $image = Members::imageUrl($member);
            $html .= $image === ''
                ? '<div class="mitglied-bild mitglied-bild-leer" aria-hidden="true"></div>'
                : '<img class="mitglied-bild" src="' . self::e($image) . '" alt="" loading="lazy">';

            $html .= '<div class="mitglied-text">'
                . '<h3 class="mitglied-name">' . self::e(trim($member->lastname . ', ' . $member->firstname, ', ')) . '</h3>';

            if ((string)$member->choir_label !== '') {
                $html .= '<p class="mitglied-chor">' . self::e((string)$member->choir_label) . '</p>';
            }

            $age = Members::age((string)$member->birthday, $today);
            if ($age !== null) {
                $html .= '<p>Geboren am ' . self::e(Members::germanDate((string)$member->birthday))
                    . ' (' . $age . ' Jahre)</p>';
            }

            $joined = (int)$member->joined;
            if ($joined > 0) {
                $years = (int)$today->format('Y') - $joined;
                $html .= '<p>' . match (true) {
                    $years < 1 => 'Dieses Jahr beigetreten',
                    $years === 1 => 'Seit 1 Jahr Mitglied.',
                    default => 'Seit ' . $years . ' Jahren Mitglied.',
                } . '</p>';
            }

            if ((string)$member->voice_label !== '') {
                $html .= '<p class="mitglied-stimme">' . self::e((string)$member->voice_label) . '</p>';
            }

            $html .= '</div></article>';
        }

        return $html . '</div>';
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
