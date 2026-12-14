<?php

namespace Pms\Modules\Termine;

use Pms\Backend\Push\PushService;

/**
 * Public addresses of the reminders (module.php?m=termine&e=...):
 *
 * - "push": JSON interface the website menu talks to (query, save, remove)
 * - "sw":   the service worker that shows the notifications
 *
 * Nobody is logged in here. A subscription is identified by its push
 * address, which only the browser that created it knows.
 */
final class Push
{
    /** JSON interface; POST only. */
    public static function api(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');

        if (!Reminders::enabled()) {
            self::send(['error' => 'Nicht verfügbar'], 404);
        }

        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('Allow: POST');
            self::send(['error' => 'Nur POST'], 405);
        }
        // Only the own pages may ask (a form on a foreign site cannot)
        $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
        if ($origin !== '' && (string)parse_url($origin, PHP_URL_HOST) !== (string)parse_url('//' . (string)($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)) {
            self::send(['error' => 'Nicht erlaubt'], 403);
        }

        $endpoint = self::field('endpoint');
        switch (self::field('do')) {
            case 'info':
                $row = Reminders::find($endpoint);
                self::send($row === null
                    ? ['subscribed' => false]
                    : [
                        'subscribed' => true,
                        'probe' => (int)$row->probe_lead,
                        'veranstaltung' => (int)$row->veranstaltung_lead,
                        'groups' => Reminders::groupIds((string)$row->grp_ids),
                    ]);

            case 'save':
                self::guard();
                $error = Reminders::save(
                    $endpoint,
                    self::field('p256dh'),
                    self::field('auth'),
                    (int)self::field('probe'),
                    (int)self::field('veranstaltung'),
                    Reminders::groupIds(self::field('groups')),
                    self::field('page')
                );
                $error === '' ? self::send(['ok' => true]) : self::send(['error' => $error], 400);

            case 'remove':
                self::guard();
                Reminders::remove($endpoint);
                self::send(['ok' => true]);
        }

        self::send(['error' => 'Unbekannte Aktion'], 400);
    }

    /** The service worker: shows a notification and opens the page on a tap. */
    public static function worker(): void
    {
        if (!Reminders::enabled()) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Not found';
            return;
        }
        header('Content-Type: application/javascript; charset=utf-8');
        header('Cache-Control: no-cache');
        header('X-Content-Type-Options: nosniff');

        echo <<<'JS'
// Reminders of the schedule module. Receives push messages and shows them;
// knows nothing else and caches nothing.
self.addEventListener('install', function () { self.skipWaiting(); });
self.addEventListener('activate', function (event) { event.waitUntil(self.clients.claim()); });

self.addEventListener('push', function (event) {
    var message = {};
    try {
        message = event.data ? event.data.json() : {};
    } catch (e) {
        message = { body: event.data ? event.data.text() : '' };
    }
    event.waitUntil(self.registration.showNotification(message.title || 'Termin', {
        body: message.body || '',
        icon: new URL('app-icons/icon-192.png', self.location.href).href,
        badge: new URL('app-icons/badge-96.png', self.location.href).href,
        tag: message.tag || 'termine',
        data: { url: message.url || '/' }
    }));
});

self.addEventListener('notificationclick', function (event) {
    event.notification.close();
    var path = event.notification.data && event.notification.data.url ? event.notification.data.url : '/';
    var url = new URL(path, self.location.origin);
    // Only pages of this site, whatever the message says
    if (url.origin !== self.location.origin) {
        url = new URL('/', self.location.origin);
    }
    event.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (windows) {
        for (var i = 0; i < windows.length; i++) {
            if (windows[i].url === url.href && 'focus' in windows[i]) {
                return windows[i].focus();
            }
        }
        return self.clients.openWindow(url.href);
    }));
});
JS;
    }

    /** Public key the browser needs to subscribe (VAPID). */
    public static function publicKey(): string
    {
        return PushService::publicKey();
    }

    private static function field(string $name): string
    {
        $value = $_POST[$name] ?? '';
        return is_string($value) ? trim($value) : '';
    }

    /** Refuses a writing request that comes too often from one address. */
    private static function guard(): void
    {
        if (Reminders::throttled((string)($_SERVER['REMOTE_ADDR'] ?? ''))) {
            header('Retry-After: 3600');
            self::send(['error' => 'Zu viele Anfragen. Bitte später erneut versuchen.'], 429);
        }
    }

    /** @param array<string, mixed> $payload */
    private static function send(array $payload, int $status = 200): never
    {
        http_response_code($status);
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}
