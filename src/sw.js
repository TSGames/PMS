/**
 * Service Worker der installierten Backend-App.
 *
 * Bewusst zurückhaltend: Das Backend zeigt angemeldete, sich ständig
 * ändernde Daten - ein gecachtes Formular oder eine gecachte Übersicht
 * wäre schlimmer als gar keine. Gecacht werden nur die immer gleichen
 * Bausteine (Stylesheets, Skripte, Symbole); Seitenaufrufe und alles
 * andere (insbesondere jedes Formular-POST) gehen unverändert ins Netz.
 * Ohne einen Service Worker mit fetch-Handler böten die meisten Browser
 * das Installieren erst gar nicht an - mehr braucht es dafür nicht.
 */

const CACHE = 'pms-admin-shell-v5';

const SHELL_ASSETS = [
    'admin.css',
    'crop_modal.css',
    'admin-favicon.svg',
    'app-icons/icon-192.png',
    'app-icons/icon-512.png',
];

self.addEventListener('install', (event) => {
    self.skipWaiting();
    event.waitUntil(
        caches.open(CACHE).then((cache) => cache.addAll(SHELL_ASSETS).catch(() => {}))
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys().then((keys) =>
            Promise.all(keys.filter((key) => key !== CACHE).map((key) => caches.delete(key)))
        ).then(() => self.clients.claim())
    );
});

const STATIC_EXTENSIONS = /\.(css|js|png|svg|ico|woff2?)$/;

// Pictures shared from other apps (share target in manifest.php). Twenty
// photos from Google Photos are easily 100 MB - far more than the server
// accepts in one request, and then PHP drops every file. So they never go
// to the server from here: they are kept in IndexedDB and the share page
// (admin/geteiltes-bild?geteilt=<id>, js/admin-share.js) shrinks and
// uploads them one by one. See also js/admin-share.js for the database.
const SHARE_DB = 'pms-share';
const SHARE_STORE = 'files';

function shareDb() {
    return new Promise((resolve, reject) => {
        const open = indexedDB.open(SHARE_DB, 1);
        open.onupgradeneeded = () => open.result.createObjectStore(SHARE_STORE);
        open.onsuccess = () => resolve(open.result);
        open.onerror = () => reject(open.error);
    });
}

async function keepShared(files) {
    const db = await shareDb();
    const id = Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
    await new Promise((resolve, reject) => {
        const tx = db.transaction(SHARE_STORE, 'readwrite');
        const store = tx.objectStore(SHARE_STORE);
        // Forget shares older than a day that were never handled
        store.openCursor().onsuccess = (event) => {
            const cursor = event.target.result;
            if (cursor) {
                if (!cursor.value || cursor.value.time < Date.now() - 864e5) {
                    cursor.delete();
                }
                cursor.continue();
            }
        };
        store.put({ time: Date.now(), files }, id);
        tx.oncomplete = resolve;
        tx.onerror = () => reject(tx.error);
    });
    return id;
}

function isShareTarget(request) {
    const scope = new URL(self.registration.scope);
    const path = scope.pathname.replace(/\/$/, '') + '/teilen';
    return request.method === 'POST' && request.mode === 'navigate' && new URL(request.url).pathname === path;
}

async function receiveShare(request) {
    const landing = new URL(self.registration.scope.replace(/\/$/, '') + '/geteiltes-bild', self.location.href);
    try {
        const data = await request.formData();
        const files = data.getAll('images[]').concat(data.getAll('images')).filter((file) => file instanceof File);
        landing.searchParams.set('geteilt', files.length > 0 ? await keepShared(files) : 'leer');
    } catch (e) {
        landing.searchParams.set('geteilt', 'fehler');
    }
    return Response.redirect(landing.href, 303);
}

self.addEventListener('fetch', (event) => {
    const request = event.request;

    if (isShareTarget(request)) {
        event.respondWith(receiveShare(request));
        return;
    }

    // Nur lesende, gleich bleibende Anfragen behandeln - alles andere
    // (Seitenaufrufe mit Sitzungsdaten, jedes Formular-POST, die
    // JSON-Schnittstellen) läuft am Service Worker vorbei direkt ins Netz.
    if (request.method !== 'GET' || !STATIC_EXTENSIONS.test(new URL(request.url).pathname)) {
        return;
    }

    event.respondWith(
        caches.match(request).then((cached) => {
            const network = fetch(request).then((response) => {
                if (response.ok) {
                    const copy = response.clone();
                    caches.open(CACHE).then((cache) => cache.put(request, copy));
                }
                return response;
            }).catch(() => cached);

            return cached || network;
        })
    );
});

// Push-Nachrichten (Wochenbericht, siehe Backend\Push\PushService). Die
// Nachricht bringt Titel, Text und die zu öffnende Adresse als JSON mit.
self.addEventListener('push', (event) => {
    let message = {};
    try {
        message = event.data ? event.data.json() : {};
    } catch (e) {
        message = { body: event.data ? event.data.text() : '' };
    }

    event.waitUntil(self.registration.showNotification(message.title || 'PMS Administration', {
        body: message.body || '',
        icon: 'app-icons/icon-192.png',
        // Android nimmt vom Badge nur den Alphakanal - ein deckendes Bild
        // wird zum einfarbigen Viereck, deshalb eigene Silhouette
        badge: 'app-icons/badge-96.png',
        tag: 'pms-weekly-report',
        data: { url: message.url || self.registration.scope },
    }));
});

// Tippen auf die Nachricht: ein schon offenes Fenster der App nach vorn
// holen, sonst eines öffnen.
self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const url = new URL(event.notification.data && event.notification.data.url
        ? event.notification.data.url
        : self.registration.scope, self.location.href).href;

    event.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((windows) => {
        for (const client of windows) {
            if (client.url.startsWith(self.registration.scope) && 'focus' in client) {
                return client.navigate(url).then((navigated) => (navigated || client).focus());
            }
        }
        return self.clients.openWindow(url);
    }));
});
