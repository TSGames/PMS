<?php

namespace Pms\Modules\Galerie;

use Pms\Data\Db;

/**
 * The best pictures of a year, spread over its days.
 *
 * The score (Quality) rates each picture alone; the spread is decided
 * here: round by round every day (album date) offers its next best
 * picture, the best of a round win, so no single event fills the year.
 * Near duplicates never come twice, a tie goes to a month not shown yet.
 * Pictures set to "always" are in first, "never" never.
 */
final class Highlights
{
    public const DEFAULT_PER_YEAR = 12;

    /** Fewer than this: no highlights for that year (one small album is no review). */
    public const MINIMUM = 4;

    /** @var array<string, array<string, list<object>>> visibility => year => candidates */
    private static array $cache = [];

    public static function perYear(): int
    {
        $setting = Albums::setting('highlights_per_year');
        return $setting === '' ? self::DEFAULT_PER_YEAR : max(0, min(48, (int)$setting));
    }

    /**
     * Highlights of one year, oldest first; empty below MINIMUM.
     *
     * @return list<object>
     */
    public static function forYear(string $year, bool $withInternal): array
    {
        $limit = self::perYear();
        $candidates = self::candidates($withInternal)[$year] ?? [];
        if ($limit === 0 || $candidates === []) {
            return [];
        }
        $chosen = self::select($candidates, $limit);
        return count($chosen) >= min(self::MINIMUM, $limit) ? $chosen : [];
    }

    /** Newest year that has highlights, or ''. */
    public static function latestYear(bool $withInternal): string
    {
        $years = array_keys(self::candidates($withInternal));
        rsort($years, SORT_STRING);
        foreach ($years as $year) {
            if (self::forYear((string)$year, $withInternal) !== []) {
                return (string)$year;
            }
        }
        return '';
    }

    /**
     * The selection itself, without database: candidates need id, score,
     * highlight, hash and album_date.
     *
     * @param list<object> $candidates
     * @return list<object> chronological
     */
    public static function select(array $candidates, int $limit): array
    {
        $byScore = static fn(object $a, object $b): int => (int)$b->score <=> (int)$a->score ?: (int)$a->id <=> (int)$b->id;

        $chosen = [];
        $pinned = array_values(array_filter($candidates, static fn(object $p): bool => (int)$p->highlight === 1));
        usort($pinned, $byScore);
        foreach (array_slice($pinned, 0, $limit) as $picture) {
            $chosen[] = $picture;
        }

        // One queue per day, best first
        $queues = [];
        foreach ($candidates as $picture) {
            if ((int)$picture->highlight === 0) {
                $queues[(string)$picture->album_date][] = $picture;
            }
        }
        foreach ($queues as &$queue) {
            usort($queue, $byScore);
        }
        unset($queue);

        while (count($chosen) < $limit && $queues !== []) {
            // Every day offers its next picture that is not a near duplicate
            $round = [];
            foreach (array_keys($queues) as $day) {
                while ($queues[$day] !== [] && self::duplicate($queues[$day][0], $chosen)) {
                    array_shift($queues[$day]);
                }
                if ($queues[$day] === []) {
                    unset($queues[$day]);
                    continue;
                }
                $round[] = array_shift($queues[$day]);
            }

            // Best first; a tie goes to a month not shown yet - decided anew
            // after every pick, since each pick fills a month
            while ($round !== [] && count($chosen) < $limit) {
                $months = [];
                foreach ($chosen as $picture) {
                    $months[substr((string)$picture->album_date, 0, 7)] = true;
                }
                usort($round, static function (object $a, object $b) use ($months, $byScore): int {
                    $byPoints = (int)$b->score <=> (int)$a->score;
                    if ($byPoints !== 0) {
                        return $byPoints;
                    }
                    $shownA = isset($months[substr((string)$a->album_date, 0, 7)]) ? 1 : 0;
                    $shownB = isset($months[substr((string)$b->album_date, 0, 7)]) ? 1 : 0;
                    return $shownA <=> $shownB ?: $byScore($a, $b);
                });
                $picture = array_shift($round);
                if (!self::duplicate($picture, $chosen)) {
                    $chosen[] = $picture;
                }
            }
        }

        usort($chosen, static fn(object $a, object $b): int
            => strcmp((string)$a->album_date, (string)$b->album_date) ?: (int)$a->sort <=> (int)$b->sort ?: (int)$a->id <=> (int)$b->id);
        return $chosen;
    }

    /** @param list<object> $chosen */
    private static function duplicate(object $picture, array $chosen): bool
    {
        foreach ($chosen as $other) {
            $limit = (string)$other->album_date === (string)$picture->album_date ? Quality::SIMILAR_BITS_SAME_DAY : Quality::SIMILAR_BITS;
            if ((int)$other->id === (int)$picture->id
                || Quality::distance((string)$picture->hash, (string)$other->hash) <= $limit) {
                return true;
            }
        }
        return false;
    }

    /**
     * Every picture that may become a highlight, by year of its album.
     *
     * @return array<string, list<object>>
     */
    private static function candidates(bool $withInternal): array
    {
        $key = $withInternal ? 'all' : 'public';
        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }
        $rows = Db::select(
            'SELECT p.id, p.album, p.file, p.ext, p.width, p.height, p.thumb_width, p.thumb_height, p.color, p.caption,'
            . ' p.sort, p.score, p.highlight, p.hash, a.date AS album_date, a.title AS album_title, a.slug AS album_slug, a.intern'
            . ' FROM ' . Db::table(Albums::PICTURE) . ' p JOIN ' . Db::table(Albums::ALBUM) . ' a ON a.id = p.album'
            . " WHERE a.date != '' AND p.file != '' AND p.highlight >= 0" . ($withInternal ? '' : ' AND a.intern = 0')
        );
        $byYear = [];
        foreach ($rows as $row) {
            $byYear[substr((string)$row->album_date, 0, 4)][] = $row;
        }
        return self::$cache[$key] = $byYear;
    }

    /** After changes in the same request. */
    public static function forget(): void
    {
        self::$cache = [];
    }
}
