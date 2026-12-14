<?php

namespace Pms\Modules\Termine;

use Pms\Backend\Push\PushService;
use Pms\Data\Db;

/**
 * Reminders for rehearsals and events by Web Push.
 *
 * Subscriptions are anonymous: a browser registers its push address and says,
 * per kind (rehearsal, event), how long before the start it wants to be
 * reminded - or nothing - and optionally for which groups. There is no
 * member and no login behind it. cron.php calls run() every 15 minutes
 * (manifest "cron"); a reminder is sent once per subscription and entry.
 */
final class Reminders
{
    public const TABLE = 'mod_termine_push';
    public const SENT = 'mod_termine_push_sent';
    public const ATTEMPT = 'mod_termine_push_attempt';
    public const SETTING = 'mod_termine_setting';

    /** Minutes before the start => label of the choice. */
    public const LEADS = [
        60 => '1 Stunde',
        120 => '2 Stunden',
        180 => '3 Stunden',
        720 => '12 Stunden',
        1440 => '1 Tag',
        2880 => '2 Tage',
        4320 => '3 Tage',
        10080 => '1 Woche',
    ];

    /** What a new subscription starts with, per kind. */
    public const DEFAULT_LEADS = ['probe' => 1440, 'veranstaltung' => 2880];

    /** Entries without a time count as noon; shorter reminders would fire at night. */
    private const UNTIMED_MINIMUM = 1440;

    /** Writing requests per address and hour before they are refused. */
    public const MAX_REQUESTS = 20;

    /** Upper limit for stored subscriptions (nobody can fill the table). */
    public const MAX_SUBSCRIPTIONS = 3000;

    /**
     * The push services of the browsers. The server sends to the stored
     * address, so it must be one of theirs and never an arbitrary host.
     */
    private const PUSH_HOSTS = ['googleapis.com', 'push.services.mozilla.com', 'push.apple.com', 'notify.windows.com'];

    // -----------------------------------------------------------------
    // Switch
    // -----------------------------------------------------------------

    /**
     * Are the reminders offered? Off until a site switches them on: they
     * store the push address of a browser, which a site has to mention in
     * its privacy notice first.
     */
    public static function enabled(): bool
    {
        return (string)Db::value('SELECT value FROM ' . Db::table(self::SETTING) . " WHERE name = 'push_enabled'") === '1';
    }

    public static function setEnabled(bool $enabled): void
    {
        Db::execute(
            'INSERT INTO ' . Db::table(self::SETTING) . " (name, value) VALUES ('push_enabled', :value)"
            . ' ON CONFLICT(name) DO UPDATE SET value = excluded.value',
            ['value' => $enabled ? '1' : '0']
        );
    }

    /** Deletes every subscription and what was recorded about them. */
    public static function removeAll(): int
    {
        $count = Db::count(self::TABLE);
        Db::execute('DELETE FROM ' . Db::table(self::SENT));
        Db::execute('DELETE FROM ' . Db::table(self::TABLE));

        return $count;
    }

    // -----------------------------------------------------------------
    // Subscriptions
    // -----------------------------------------------------------------

    /** An https address at a known push service. */
    public static function validEndpoint(string $endpoint): bool
    {
        if (strlen($endpoint) > 1000 || !str_starts_with($endpoint, 'https://')) {
            return false;
        }
        $parts = parse_url($endpoint);
        $host = strtolower((string)($parts['host'] ?? ''));
        if ($host === '' || isset($parts['user']) || isset($parts['port'])) {
            return false;
        }
        foreach (self::PUSH_HOSTS as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.' . $allowed)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The keys of a Web Push subscription: base64url, the public key an
     * uncompressed point (65 bytes, first byte 4), the auth secret 16 bytes.
     */
    public static function validKeys(string $p256dh, string $auth): bool
    {
        return PushService::validKeys($p256dh, $auth);
    }

    /** A lead time from LEADS, or 0 (no reminder). */
    public static function lead(int $minutes): int
    {
        return isset(self::LEADS[$minutes]) ? $minutes : 0;
    }

    /**
     * Group ids from "1,3": only existing groups, ascending.
     *
     * @return list<int>
     */
    public static function groupIds(string $list): array
    {
        $ids = [];
        foreach (explode(',', $list) as $part) {
            $id = (int)$part;
            if ($id > 0 && Events::group($id) !== null) {
                $ids[$id] = $id;
            }
        }
        sort($ids);
        return array_values($ids);
    }

    /** The site path a notification opens: absolute, on this site. */
    public static function page(string $path): string
    {
        return preg_match('#^/(?![/\\\\])[^\s<>"\x00-\x1f\x7f]{0,300}$#', $path) === 1 ? $path : '/';
    }

    public static function find(string $endpoint): ?object
    {
        return Db::first('SELECT * FROM ' . Db::table(self::TABLE) . ' WHERE endpoint = :endpoint', ['endpoint' => $endpoint]);
    }

    /**
     * Stores or updates a subscription.
     *
     * @param list<int> $groups Empty for all groups
     * @return string Empty on success, otherwise the reason
     */
    public static function save(string $endpoint, string $p256dh, string $auth, int $probe, int $event, array $groups, string $page): string
    {
        if (!self::validEndpoint($endpoint)) {
            return 'Dieser Browser kann nicht benachrichtigt werden.';
        }
        if (!self::validKeys($p256dh, $auth)) {
            return 'Das Abonnement ist unvollständig.';
        }

        $now = time();
        $values = [
            'p256dh' => $p256dh,
            'auth' => $auth,
            'probe_lead' => self::lead($probe),
            'veranstaltung_lead' => self::lead($event),
            'grp_ids' => implode(',', $groups),
            'page' => self::page($page),
            'changed' => $now,
        ];

        $existing = self::find($endpoint);
        if ($existing !== null) {
            return Db::update(self::TABLE, (int)$existing->id, $values) ? '' : 'Das Speichern ist fehlgeschlagen.';
        }
        if (Db::count(self::TABLE) >= self::MAX_SUBSCRIPTIONS) {
            return 'Zurzeit können keine weiteren Erinnerungen eingerichtet werden.';
        }

        return Db::insert(self::TABLE, ['endpoint' => $endpoint, 'created' => $now] + $values) > 0
            ? '' : 'Das Speichern ist fehlgeschlagen.';
    }

    public static function remove(string $endpoint): void
    {
        $row = self::find($endpoint);
        if ($row === null) {
            return;
        }
        Db::execute('DELETE FROM ' . Db::table(self::SENT) . ' WHERE sub = :id', ['id' => (int)$row->id]);
        Db::delete(self::TABLE, (int)$row->id);
    }

    /**
     * Counts a writing request of an address and says whether it is one too
     * many. Only a keyed hash of the address is kept, for an hour at most.
     */
    public static function throttled(string $ip): bool
    {
        global $website_key;
        $hash = hash_hmac('sha256', $ip, (string)$website_key . '|termine-push');

        Db::execute('DELETE FROM ' . Db::table(self::ATTEMPT) . ' WHERE time < :time', ['time' => time() - 3600]);
        $requests = (int)Db::value('SELECT COUNT(*) FROM ' . Db::table(self::ATTEMPT) . ' WHERE ip = :ip', ['ip' => $hash]);
        if ($requests >= self::MAX_REQUESTS) {
            return true;
        }
        Db::execute('INSERT INTO ' . Db::table(self::ATTEMPT) . ' (ip, time) VALUES (:ip, :time)', ['ip' => $hash, 'time' => time()]);

        return false;
    }

    // -----------------------------------------------------------------
    // When is a reminder due
    // -----------------------------------------------------------------

    /**
     * Start of an entry as a timestamp, and whether it has a time of day.
     *
     * @param list<object> $groups The entry's groups (default time of a rehearsal)
     * @return array{0: int, 1: bool}|null
     */
    public static function startOf(object $event, array $groups): ?array
    {
        $time = Events::time(Events::displayTime($event, $groups));
        $date = \DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i',
            (string)$event->datum . ' ' . ($time !== '' ? $time : '12:00'),
            Events::timezone()
        );

        return $date === false ? null : [$date->getTimestamp(), $time !== ''];
    }

    /**
     * Is the reminder due now? $changed is when the subscription was last
     * set: a reminder whose time lay before that is never sent late.
     */
    public static function isDue(int $start, bool $timed, int $lead, int $changed, int $now): bool
    {
        if ($lead <= 0 || (!$timed && $lead < self::UNTIMED_MINIMUM)) {
            return false;
        }
        $reminder = $start - $lead * 60;

        return $reminder <= $now && $now < $start && $reminder > $changed;
    }

    // -----------------------------------------------------------------
    // Sending
    // -----------------------------------------------------------------

    /** Periodic job (manifest "cron"): sends what is due, tidies up. */
    public static function run(int $now): void
    {
        Db::execute('DELETE FROM ' . Db::table(self::ATTEMPT) . ' WHERE time < :time', ['time' => $now - 3600]);
        if (!self::enabled()) {
            return;
        }
        Db::execute(
            'DELETE FROM ' . Db::table(self::SENT) . ' WHERE stamp < :stamp OR sub NOT IN (SELECT id FROM ' . Db::table(self::TABLE) . ')',
            ['stamp' => (new \DateTimeImmutable('@' . ($now - 3 * 86400)))->setTimezone(Events::timezone())->format('Y-m-d')]
        );

        $subscriptions = Db::select('SELECT * FROM ' . Db::table(self::TABLE));
        if ($subscriptions === []) {
            return;
        }

        // Entries that can still be due: the longest lead is a week
        $horizon = $now + (int)max(array_keys(self::LEADS)) * 60;
        $entries = [];
        $candidates = [];
        foreach (Events::upcoming() as $event) {
            $candidates[] = $event;
        }
        $groups = Events::groupsOf($candidates);
        foreach ($candidates as $event) {
            $start = self::startOf($event, $groups[(int)$event->id] ?? []);
            if ($start !== null && $start[0] > $now && $start[0] <= $horizon) {
                $entries[(int)$event->id] = ['event' => $event, 'start' => $start[0], 'timed' => $start[1]];
            }
        }
        if ($entries === []) {
            return;
        }

        // Entries per group selection ("" = all), as the group lists show them
        /** @var array<string, array<int, true>> $visible */
        $visible = [];
        /** @var array<string, list<object>> $batches */
        $batches = [];
        $info = [];
        foreach ($subscriptions as $subscription) {
            $selection = (string)$subscription->grp_ids;
            $visible[$selection] ??= self::visibleIds($selection);

            foreach ($entries as $id => $entry) {
                if ($selection !== '' && !isset($visible[$selection][$id])) {
                    continue;
                }
                $lead = (int)$subscription->{$entry['event']->typ . '_lead'};
                if (!self::isDue($entry['start'], $entry['timed'], $lead, (int)$subscription->changed, $now)) {
                    continue;
                }
                $stamp = (string)$entry['event']->datum . ' ' . (string)$entry['event']->uhrzeit;
                // Mark first: a crash in between loses a reminder rather than sending it twice
                if (!Db::execute(
                    'INSERT OR IGNORE INTO ' . Db::table(self::SENT) . ' (sub, event, lead, stamp) VALUES (:sub, :event, :lead, :stamp)',
                    ['sub' => (int)$subscription->id, 'event' => $id, 'lead' => $lead, 'stamp' => $stamp]
                ) || (int)Db::value('SELECT changes()') === 0) {
                    continue;
                }
                $key = $id . '|' . (string)$subscription->page;
                $batches[$key][] = $subscription;
                $info[$key] = [$id, (string)$subscription->page];
            }
        }

        foreach ($batches as $key => $rows) {
            [$id, $page] = $info[$key];
            $entry = $entries[$id];
            PushService::sendToRows($rows, [
                'title' => self::title($entry['event'], $entry['start'], $entry['timed'], $now),
                'body' => self::body($entry['event'], $groups[$id] ?? []),
                'url' => $page,
                'tag' => 'termin-' . $id,
            ], self::TABLE);
        }
    }

    /**
     * Ids of the entries the chosen groups show (inherited events included).
     *
     * @return array<int, true>
     */
    private static function visibleIds(string $selection): array
    {
        $ids = [];
        foreach (self::groupIds($selection) as $groupId) {
            foreach (Events::upcoming($groupId) as $event) {
                $ids[(int)$event->id] = true;
            }
        }
        return $ids;
    }

    /** "Probe morgen, 19:30 Uhr" / "Jahreskonzert am Samstag, 14.12.2026". */
    public static function title(object $event, int $start, bool $timed, int $now): string
    {
        $name = (string)$event->typ === 'veranstaltung' && trim((string)$event->titel) !== ''
            ? trim((string)$event->titel)
            : ((string)$event->typ === 'probe' ? 'Probe' : 'Veranstaltung');

        $today = new \DateTimeImmutable('@' . $now);
        $today = $today->setTimezone(Events::timezone())->setTime(0, 0);
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', (string)$event->datum, Events::timezone());
        $days = $day === false ? -1 : (int)$today->diff($day)->format('%r%a');

        $when = match ($days) {
            0 => ' heute',
            1 => ' morgen',
            2 => ' übermorgen',
            default => ' am ' . Events::longDate((string)$event->datum),
        };
        $time = $timed ? Events::timeLabel((new \DateTimeImmutable('@' . $start))->setTimezone(Events::timezone())->format('H:i')) : '';

        return $name . $when . ($time !== '' && $days <= 2 ? ', ' . $time : '');
    }

    /**
     * Place and groups of the entry.
     *
     * @param list<object> $groups
     */
    public static function body(object $event, array $groups): string
    {
        $parts = [];
        if (trim((string)$event->ort) !== '') {
            $parts[] = trim((string)$event->ort);
        }
        if (count($groups) > 0) {
            $parts[] = implode(', ', array_map(static fn(object $group): string => (string)$group->name, $groups));
        }
        if ((string)$event->typ === 'veranstaltung' && trim((string)$event->titel) === '') {
            array_unshift($parts, 'Veranstaltung');
        }

        return implode(' · ', $parts);
    }

    /**
     * A message from the maintainers to every subscribed device ("the
     * rehearsal is cancelled").
     *
     * @return array{sent: int, failed: int, removed: int}
     */
    public static function broadcast(string $title, string $body): array
    {
        if (!self::enabled()) {
            return ['sent' => 0, 'failed' => 0, 'removed' => 0];
        }
        $byPage = [];
        foreach (Db::select('SELECT * FROM ' . Db::table(self::TABLE)) as $row) {
            $byPage[(string)$row->page][] = $row;
        }

        $total = ['sent' => 0, 'failed' => 0, 'removed' => 0];
        foreach ($byPage as $page => $rows) {
            $result = PushService::sendToRows($rows, [
                'title' => $title,
                'body' => $body,
                'url' => (string)$page,
                'tag' => 'termine-mitteilung',
            ], self::TABLE);
            foreach ($total as $key => $value) {
                $total[$key] = $value + $result[$key];
            }
        }
        return $total;
    }

    /** @return array{devices: int, probe: int, veranstaltung: int} */
    public static function statistics(): array
    {
        $row = Db::first(
            'SELECT COUNT(*) AS devices, COALESCE(SUM(probe_lead > 0), 0) AS probe, COALESCE(SUM(veranstaltung_lead > 0), 0) AS veranstaltung'
            . ' FROM ' . Db::table(self::TABLE)
        );

        return [
            'devices' => (int)($row->devices ?? 0),
            'probe' => (int)($row->probe ?? 0),
            'veranstaltung' => (int)($row->veranstaltung ?? 0),
        ];
    }
}
