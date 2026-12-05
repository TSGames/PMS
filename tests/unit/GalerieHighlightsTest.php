<?php

declare(strict_types=1);

namespace Pms\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Pms\Modules\Galerie\Highlights;
use Pms\Modules\Galerie\Quality;

require_once dirname(__DIR__, 2) . '/modules/galerie/src/Quality.php';
require_once dirname(__DIR__, 2) . '/modules/galerie/src/Highlights.php';

/**
 * Gallery highlights: the score of a picture and the selection spread over
 * the days of a year.
 */
final class GalerieHighlightsTest extends TestCase
{
    private int $id = 0;

    public function testGroupsWinButPortraitsStillCount(): void
    {
        $group = Quality::score(1500, 120, 10, 30);
        $portrait = Quality::score(1500, 120, 10, 2);
        $nobody = Quality::score(1500, 120, 10, 0);
        $blurred = Quality::score(150, 120, 10, 30);
        $dark = Quality::score(1500, 30, 400, 30);

        self::assertSame(100, $group);
        self::assertGreaterThan($nobody, $portrait);
        self::assertGreaterThan($portrait, $group);
        self::assertLessThan(20, $group - $portrait, 'A portrait is not far behind a group');
        self::assertLessThan($group, $blurred);
        self::assertLessThan($group, $dark);
        self::assertSame(-1, Quality::score(-1, -1, -1, -1));
        // Faces not counted yet: neutral, between none and some
        self::assertGreaterThan($nobody, Quality::score(1500, 120, 10, -1));
    }

    public function testHashDistance(): void
    {
        $a = str_repeat('01', 32);
        self::assertSame(0, Quality::distance($a, $a));
        self::assertSame(64, Quality::distance($a, strtr($a, '01', '10')));
        self::assertSame(64, Quality::distance($a, ''));
    }

    public function testOneEventDoesNotFillTheYear(): void
    {
        $pictures = [];
        // A big festival with ten great pictures, three small events with one good one each
        for ($i = 0; $i < 10; $i++) {
            $pictures[] = $this->picture('2026-06-20', 95 - $i);
        }
        $pictures[] = $this->picture('2026-03-01', 60);
        $pictures[] = $this->picture('2026-09-12', 55);
        $pictures[] = $this->picture('2026-12-05', 50);

        $chosen = Highlights::select($pictures, 6);

        self::assertCount(6, $chosen);
        $days = array_count_values(array_map(static fn(object $p): string => $p->album_date, $chosen));
        self::assertSame(1, $days['2026-03-01']);
        self::assertSame(1, $days['2026-09-12']);
        self::assertSame(1, $days['2026-12-05']);
        self::assertSame(3, $days['2026-06-20'], 'The festival only fills what is left');
        // Chronological
        self::assertSame('2026-03-01', $chosen[0]->album_date);
        self::assertSame('2026-12-05', $chosen[5]->album_date);
    }

    public function testAlwaysAndNeverAndNearDuplicates(): void
    {
        $same = str_repeat('1', 64);
        $pictures = [
            $always = $this->picture('2026-01-10', 10, 1),
            $this->picture('2026-02-10', 99, -1),
            $best = $this->picture('2026-03-10', 90, 0, $same),
            $this->picture('2026-03-10', 89, 0, substr($same, 0, 60) . '0000'), // near duplicate of $best
            $other = $this->picture('2026-03-10', 40, 0, str_repeat('0', 64)),
        ];

        $ids = array_map(static fn(object $p): int => $p->id, Highlights::select($pictures, 10));

        self::assertContains($always->id, $ids, '"Always" is in despite its score');
        self::assertCount(3, $ids, 'The "never" picture and the near duplicate stay out');
        self::assertContains($best->id, $ids);
        self::assertContains($other->id, $ids);
    }

    public function testSeriesOfOneDayCountAsDuplicatesSoonerThanAcrossDays(): void
    {
        $hash = str_repeat('1', 64);
        $fifteenOff = str_repeat('0', 15) . str_repeat('1', 49);
        $sameDay = [$this->picture('2026-06-20', 90, 0, $hash), $this->picture('2026-06-20', 89, 0, $fifteenOff)];
        $otherDay = [$this->picture('2026-06-20', 90, 0, $hash), $this->picture('2026-08-01', 89, 0, $fifteenOff)];

        self::assertCount(1, Highlights::select($sameDay, 10));
        self::assertCount(2, Highlights::select($otherDay, 10));
    }

    public function testATieGoesToAMonthNotShownYet(): void
    {
        $pictures = [
            $this->picture('2026-05-01', 80),
            $this->picture('2026-05-20', 70),
            $july = $this->picture('2026-07-04', 70),
        ];

        $ids = array_map(static fn(object $p): int => $p->id, Highlights::select($pictures, 2));

        self::assertContains($july->id, $ids);
    }

    private function picture(string $date, int $score, int $highlight = 0, ?string $hash = null): object
    {
        $this->id++;
        // Distinct fingerprints unless given: every picture differs a lot from the others
        $hash ??= substr(str_repeat(str_pad(decbin($this->id * 2654435761 % 4294967296), 32, '0', STR_PAD_LEFT), 2), 0, 64);
        return (object)['id' => $this->id, 'score' => $score, 'highlight' => $highlight, 'hash' => $hash, 'album_date' => $date, 'sort' => 0];
    }
}
