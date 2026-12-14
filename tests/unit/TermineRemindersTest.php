<?php

declare(strict_types=1);

namespace Pms\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Pms\Modules\Termine\Reminders;

require_once dirname(__DIR__, 2) . '/modules/termine/src/Events.php';
require_once dirname(__DIR__, 2) . '/modules/termine/src/Reminders.php';

/**
 * Reminders by push message: which addresses are accepted, when a reminder
 * is due and how the message reads.
 */
final class TermineRemindersTest extends TestCase
{
    public function testOnlyKnownPushServicesAreAccepted(): void
    {
        self::assertTrue(Reminders::validEndpoint('https://fcm.googleapis.com/fcm/send/abc'));
        self::assertTrue(Reminders::validEndpoint('https://updates.push.services.mozilla.com/wpush/v2/abc'));
        self::assertTrue(Reminders::validEndpoint('https://web.push.apple.com/abc'));
        self::assertTrue(Reminders::validEndpoint('https://wns2-par02p.notify.windows.com/w/?token=abc'));

        // The server sends to this address: nothing else may get through
        self::assertFalse(Reminders::validEndpoint('http://fcm.googleapis.com/fcm/send/abc'));
        self::assertFalse(Reminders::validEndpoint('https://127.0.0.1/hook'));
        self::assertFalse(Reminders::validEndpoint('https://intranet.local/x'));
        self::assertFalse(Reminders::validEndpoint('https://evilgoogleapis.com/x'));
        self::assertFalse(Reminders::validEndpoint('https://googleapis.com.evil.test/x'));
        self::assertFalse(Reminders::validEndpoint('https://user@fcm.googleapis.com/x'));
        self::assertFalse(Reminders::validEndpoint('https://fcm.googleapis.com:8443/x'));
        self::assertFalse(Reminders::validEndpoint(''));
    }

    public function testKeysMustBeRealPushKeys(): void
    {
        $key = 'BHPpKJu2UrcUrEvHBYSwzrq_3i7y4twPsoYEvtT0zw2EwicWvAKYCdSRF-BCtQ8VJujOD-H1CrH1Pv_8-iYy_DI';
        $auth = '7Qb4co6SNBFtLciu5175cQ';

        self::assertTrue(Reminders::validKeys($key, $auth));
        // Right length but not an uncompressed point: the push library would throw
        self::assertFalse(Reminders::validKeys('A' . substr($key, 1), $auth));
        self::assertFalse(Reminders::validKeys('B' . str_repeat('x', 85), $auth));
        self::assertFalse(Reminders::validKeys($key, 'kurz'));
        self::assertFalse(Reminders::validKeys($key . '!', $auth));
        self::assertFalse(Reminders::validKeys('', ''));
    }

    public function testLeadTimesAreOnlyTheOffered(): void
    {
        self::assertSame(1440, Reminders::lead(1440));
        self::assertSame(60, Reminders::lead(60));
        self::assertSame(0, Reminders::lead(0));
        self::assertSame(0, Reminders::lead(7));
        self::assertSame(0, Reminders::lead(-60));
    }

    public function testPageIsAPathOnThisSite(): void
    {
        self::assertSame('/index.php?item=12', Reminders::page('/index.php?item=12'));
        self::assertSame('/', Reminders::page('//evil.test/x'));
        self::assertSame('/', Reminders::page('/\\evil.test'));
        self::assertSame('/', Reminders::page('https://evil.test/'));
        self::assertSame('/', Reminders::page('javascript:alert(1)'));
        self::assertSame('/', Reminders::page("/a b"));
        self::assertSame('/', Reminders::page(''));
    }

    public function testDueOnlyInsideTheWindowBeforeTheStart(): void
    {
        $start = 1_800_000_000;
        $day = 1440;

        // Not yet: 25 hours before, one day lead
        self::assertFalse(Reminders::isDue($start, true, $day, 0, $start - 25 * 3600));
        // Due from the moment one day before
        self::assertTrue(Reminders::isDue($start, true, $day, 0, $start - 86400));
        self::assertTrue(Reminders::isDue($start, true, $day, 0, $start - 3 * 3600));
        // Never after the start
        self::assertFalse(Reminders::isDue($start, true, $day, 0, $start));
        self::assertFalse(Reminders::isDue($start, true, $day, 0, $start + 60));
        // 0 = off
        self::assertFalse(Reminders::isDue($start, true, 0, 0, $start - 60));
    }

    public function testChangingTheSettingsNeverFiresALateReminder(): void
    {
        $start = 1_800_000_000;
        // Subscribed 5 hours before the start with "1 day before": that time has passed
        self::assertFalse(Reminders::isDue($start, true, 1440, $start - 5 * 3600, $start - 4 * 3600));
        // "1 hour before" chosen at the same moment still comes
        self::assertTrue(Reminders::isDue($start, true, 60, $start - 5 * 3600, $start - 3600));
    }

    public function testEntriesWithoutATimeAreOnlyRemindedDaysAhead(): void
    {
        $noon = 1_800_000_000;
        self::assertFalse(Reminders::isDue($noon, false, 120, 0, $noon - 3600), 'No reminder at night for a day without a time');
        self::assertFalse(Reminders::isDue($noon, false, 720, 0, $noon - 600));
        self::assertTrue(Reminders::isDue($noon, false, 1440, 0, $noon - 86400));
    }

    public function testTitleSaysWhenAndWhat(): void
    {
        $zone = new \DateTimeZone('Europe/Berlin');
        $now = (new \DateTimeImmutable('2026-12-14 10:00', $zone))->getTimestamp();
        $start = static fn(string $at): int => (new \DateTimeImmutable($at, $zone))->getTimestamp();

        $rehearsal = (object)['typ' => 'probe', 'datum' => '2026-12-15', 'uhrzeit' => '19:30', 'ort' => 'Gemeindehaus', 'titel' => ''];
        self::assertSame('Probe morgen, 19:30 Uhr', Reminders::title($rehearsal, $start('2026-12-15 19:30'), true, $now));

        $today = (object)['typ' => 'probe', 'datum' => '2026-12-14', 'uhrzeit' => '20:00', 'ort' => '', 'titel' => ''];
        self::assertSame('Probe heute, 20 Uhr', Reminders::title($today, $start('2026-12-14 20:00'), true, $now));

        $concert = (object)['typ' => 'veranstaltung', 'datum' => '2026-12-19', 'uhrzeit' => '16:00', 'ort' => 'Kirche', 'titel' => 'Adventskonzert'];
        self::assertSame('Adventskonzert am Samstag, 19.12.2026', Reminders::title($concert, $start('2026-12-19 16:00'), true, $now));

        $untimed = (object)['typ' => 'veranstaltung', 'datum' => '2026-12-16', 'uhrzeit' => '', 'ort' => '', 'titel' => ''];
        self::assertSame('Veranstaltung übermorgen', Reminders::title($untimed, $start('2026-12-16 12:00'), false, $now));
    }

    public function testBodyNamesPlaceAndGroups(): void
    {
        $event = (object)['typ' => 'probe', 'ort' => ' Gemeindehaus ', 'titel' => ''];
        $groups = [(object)['name' => 'Chor'], (object)['name' => 'Bergfreunde']];

        self::assertSame('Gemeindehaus · Chor, Bergfreunde', Reminders::body($event, $groups));
        self::assertSame('', Reminders::body((object)['typ' => 'probe', 'ort' => '', 'titel' => ''], []));
    }
}
