<?php

namespace Pms\Modules\Galerie;

use Pms\Module\Registry;

/**
 * Output of the placeholders on the website.
 *
 * #galerie#: albums grouped by year; ?album=<slug> on the same page opens
 * an album. #galerie_<slug>#: one album embedded. Internal albums only
 * appear with access (Access::canSeeInternal()); without it they do not
 * exist anywhere, not even in a count.
 *
 * The markup is what galerie.js turns into the lightbox (PhotoSwipe): each
 * thumbnail links to the full picture and carries its size, so the
 * lightbox opens without layout jumps and works without JavaScript too.
 */
final class View
{
    public const ALBUM_PARAM = 'album';

    /** Year shown by #galerie# (?jahr=2016); the newest without it. */
    public const YEAR_PARAM = 'jahr';

    public static function overview(): string
    {
        $internal = Access::canSeeInternal();

        $slug = $_GET[self::ALBUM_PARAM] ?? '';
        if (is_string($slug) && $slug !== '') {
            $album = Albums::findBySlug($slug);
            if ($album !== null && ((int)$album->intern === 0 || $internal)) {
                return '<div class="galerie">'
                    . '<p class="galerie-back"><a href="' . self::e(self::pageUrl(null)) . '">&#8249; Alle Alben</a></p>'
                    . self::albumHtml($album, true)
                    . '</div>';
            }
            // A link to an internal album: ask for the code. An unknown address gets
            // the same answer, so nobody can find out which albums exist.
            if (Access::code() !== '' && ($album === null || (int)$album->intern === 1)) {
                return '<div class="galerie">'
                    . '<p class="galerie-back"><a href="' . self::e(self::pageUrl(null)) . '">&#8249; Alle Alben</a></p>'
                    . '<p class="galerie-locked">Dieses Album ist nur mit Zugangscode erreichbar.</p>'
                    . self::accessBox(false, true)
                    . '</div>';
            }
        }

        $byYear = [];
        foreach (Albums::all($internal) as $album) {
            if ((int)$album->pictures === 0) {
                continue;
            }
            $year = preg_match('/^\d{4}/', (string)$album->date, $m) === 1 ? $m[0] : 'Ohne Datum';
            $byYear[$year][] = $album;
        }

        // One year per page: all years at once made a page without end
        $years = array_map('strval', array_keys($byYear));
        $chosen = $_GET[self::YEAR_PARAM] ?? '';
        $year = is_string($chosen) && in_array($chosen, $years, true) ? $chosen : ($years[0] ?? '');

        $html = '<div class="galerie">';
        if ($byYear === []) {
            $html .= '<p class="galerie-empty">Noch keine Alben.</p>';
        }
        if (count($byYear) > 1) {
            $html .= '<nav class="galerie-years" aria-label="Jahre">';
            foreach ($years as $option) {
                $html .= '<a href="' . self::e(self::yearUrl($option)) . '"'
                    . ($option === $year ? ' class="is-active" aria-current="page"' : '') . '>' . self::e($option) . '</a>';
            }
            $html .= '</nav>';
        }

        if ($year !== '') {
            $highlights = Highlights::forYear($year, $internal);
            $html .= '<section class="galerie-year" id="galerie-' . self::e($year) . '">'
                . ($highlights === [] ? '' : '<h3 class="galerie-highlights-title">Highlights ' . self::e($year) . '</h3>' . self::strip($highlights))
                . '<h3 class="galerie-albums-title">Alben ' . self::e($year) . '</h3>'
                . '<div class="galerie-cards">';
            foreach ($byYear[$year] as $album) {
                $html .= self::card($album);
            }
            $html .= '</div>';

            // On to the neighbouring years without scrolling back up
            $index = array_search($year, $years, true);
            $newer = $index !== false && $index > 0 ? $years[$index - 1] : null;
            $older = $index !== false ? ($years[$index + 1] ?? null) : null;
            if ($newer !== null || $older !== null) {
                $html .= '<nav class="galerie-pager" aria-label="Weitere Jahre">'
                    . ($newer !== null ? '<a href="' . self::e(self::yearUrl($newer)) . '">&#8249; ' . self::e($newer) . '</a>' : '<span></span>')
                    . ($older !== null ? '<a href="' . self::e(self::yearUrl($older)) . '">' . self::e($older) . ' &#8250;</a>' : '')
                    . '</nav>';
            }
            $html .= '</section>';
        }

        return $html . self::accessBox($internal) . '</div>';
    }

    /** #galerie_<slug>#: null keeps the placeholder for an unknown album. */
    public static function album(string $slug): ?string
    {
        $album = Albums::findBySlug($slug);
        if ($album === null) {
            return null;
        }
        if ((int)$album->intern === 1 && !Access::canSeeInternal()) {
            return '';
        }
        return '<div class="galerie">' . self::albumHtml($album, false) . '</div>';
    }

    /** #galerie_highlights#: the highlights of the newest year that has some. */
    public static function latestHighlights(): string
    {
        $internal = Access::canSeeInternal();
        $year = Highlights::latestYear($internal);
        return $year === '' ? '' : self::highlightsBlock($year, $internal);
    }

    /** #galerie_highlights_<year>#; null keeps the placeholder for a non-year. */
    public static function yearHighlights(string $year): ?string
    {
        if (preg_match('/^\d{4}$/', $year) !== 1) {
            return null;
        }
        return self::highlightsBlock($year, Access::canSeeInternal());
    }

    private static function highlightsBlock(string $year, bool $internal): string
    {
        $pictures = Highlights::forYear($year, $internal);
        return $pictures === [] ? '' : '<div class="galerie"><h3 class="galerie-highlights-title">Highlights ' . self::e($year) . '</h3>'
            . self::strip($pictures) . '</div>';
    }

    /**
     * A swipeable row of highlights; opens the lightbox like an album. The
     * full picture, not the thumbnail: the row shows them large.
     *
     * @param list<object> $pictures
     */
    private static function strip(array $pictures): string
    {
        if ($pictures === []) {
            return '';
        }
        $html = '<div class="galerie-highlights" data-galerie aria-label="Highlights">';
        foreach ($pictures as $picture) {
            $caption = implode(' · ', array_filter([
                (string)$picture->caption,
                (string)$picture->album_title . ' (' . Albums::germanDate((string)$picture->album_date) . ')',
            ], static fn(string $part): bool => $part !== ''));
            $html .= '<a href="' . self::e(self::imageUrl($picture, false)) . '"'
                . ' data-pswp-width="' . (int)$picture->width . '" data-pswp-height="' . (int)$picture->height . '"'
                . ' data-caption="' . self::e($caption) . '" style="background-color:' . self::e((string)$picture->color) . '">'
                . '<img src="' . self::e(self::imageUrl($picture, false)) . '" alt="' . self::e((string)$picture->caption) . '" loading="lazy"'
                . ' width="' . (int)$picture->width . '" height="' . (int)$picture->height . '"></a>';
        }
        return $html . '</div>';
    }

    private static function card(object $album): string
    {
        $cover = $album->cover_picture;
        $image = '';
        $style = '';
        if ($cover !== null) {
            $style = ' style="background-color:' . self::e((string)$cover->color) . '"';
            $image = '<img src="' . self::e(self::imageUrl($cover, true)) . '" alt="" loading="lazy"'
                . ' width="' . (int)$cover->thumb_width . '" height="' . (int)$cover->thumb_height . '">';
        }

        return '<a class="galerie-card" href="' . self::e(self::pageUrl((string)$album->slug)) . '">'
            . '<span class="galerie-cover"' . $style . '>' . $image
            . ((int)$album->intern === 1 ? '<span class="galerie-badge">intern</span>' : '') . '</span>'
            . '<span class="galerie-card-text"><strong>' . self::e((string)$album->title) . '</strong>'
            . '<small>' . self::e(self::meta($album->date, (int)$album->pictures)) . '</small></span></a>';
    }

    private static function albumHtml(object $album, bool $withTitle): string
    {
        $pictures = Albums::pictures((int)$album->id);

        $html = '';
        if ($withTitle) {
            $html .= '<h2 class="galerie-title">' . self::e((string)$album->title)
                . ((int)$album->intern === 1 ? ' <span class="galerie-badge">intern</span>' : '') . '</h2>'
                . '<p class="galerie-meta">' . self::e(self::meta($album->date, count($pictures))) . '</p>';
        }
        if ((string)$album->description !== '') {
            $html .= '<p class="galerie-description">' . nl2br(self::e((string)$album->description)) . '</p>';
        }

        $html .= '<div class="galerie-grid" data-galerie>';
        foreach ($pictures as $picture) {
            $caption = (string)$picture->caption;
            $html .= '<a href="' . self::e(self::imageUrl($picture, false)) . '"'
                . ' data-pswp-width="' . (int)$picture->width . '" data-pswp-height="' . (int)$picture->height . '"'
                . ($caption !== '' ? ' data-caption="' . self::e($caption) . '"' : '')
                . ' style="background-color:' . self::e((string)$picture->color) . '">'
                . '<img src="' . self::e(self::imageUrl($picture, true)) . '" alt="' . self::e($caption) . '" loading="lazy"'
                . ' width="' . (int)$picture->thumb_width . '" height="' . (int)$picture->thumb_height . '"></a>';
        }
        return $html . '</div>';
    }

    /** Small form for the access code; only where a code is set and needed. */
    private static function accessBox(bool $internal, bool $open = false): string
    {
        if (Access::code() === '') {
            return '';
        }
        $here = self::currentPath();
        $action = self::e(Registry::endpointUrl('galerie', 'zugang'));

        if ($internal && !Access::mayMaintain()) {
            return '<form class="galerie-access" method="post" action="' . $action . '" data-galerie-keep="' . self::e(Access::currentToken()) . '">'
                . '<input type="hidden" name="ziel" value="' . self::e($here) . '">'
                . '<button type="submit" name="abmelden" value="1" class="galerie-link">Zugang zu internen Alben auf diesem Gerät beenden</button>'
                . '</form>';
        }
        if ($internal) {
            return '';
        }

        $failed = ($_GET['zugang'] ?? '') === 'fehler';
        $expired = ($_GET['zugang'] ?? '') === 'abgelaufen';
        return '<details class="galerie-access"' . ($failed || $open ? ' open' : '') . ' data-galerie-restore' . ($expired ? ' data-expired' : '') . '>'
            . '<summary>Zugangscode eingeben</summary>'
            . '<form method="post" action="' . $action . '">'
            . '<input type="hidden" name="ziel" value="' . self::e($here) . '">'
            . '<label>Zugangscode <input type="text" name="code" autocomplete="off" autocapitalize="none" spellcheck="false" required></label> '
            . '<button type="submit">Öffnen</button>'
            . ($failed ? '<p class="galerie-error">Der Code stimmt nicht oder es gab zu viele Versuche.</p>' : '')
            . '</form></details>';
    }

    private static function meta(mixed $date, int $count): string
    {
        $parts = [];
        if ((string)$date !== '') {
            $parts[] = Albums::germanDate((string)$date);
        }
        $parts[] = $count === 1 ? '1 Bild' : $count . ' Bilder';
        return implode(' · ', $parts);
    }

    public static function imageUrl(object $picture, bool $thumb): string
    {
        return Registry::endpointUrl('galerie', 'bild', ['id' => (int)$picture->id] + ($thumb ? ['t' => 1] : []));
    }

    /** This page with ?album=<slug>, or without it for null. */
    private static function pageUrl(?string $slug): string
    {
        $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
        $path = (string)parse_url($uri, PHP_URL_PATH);
        parse_str((string)parse_url($uri, PHP_URL_QUERY), $query);
        unset($query[self::ALBUM_PARAM], $query['zugang']);
        if ($slug !== null) {
            $query[self::ALBUM_PARAM] = $slug;
        }
        return $path . ($query === [] ? '' : '?' . http_build_query($query));
    }

    /** This page with ?jahr=<year>, without an open album. */
    private static function yearUrl(string $year): string
    {
        $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
        $path = (string)parse_url($uri, PHP_URL_PATH);
        parse_str((string)parse_url($uri, PHP_URL_QUERY), $query);
        unset($query[self::ALBUM_PARAM], $query['zugang']);
        $query[self::YEAR_PARAM] = $year;
        return $path . '?' . http_build_query($query);
    }

    private static function currentPath(): string
    {
        $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
        return str_starts_with($uri, '/') ? $uri : '/';
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
