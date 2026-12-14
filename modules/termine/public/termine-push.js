/**
 * Schedule module: the reminder menu (#termine_erinnerung#).
 *
 * Registers the module's service worker, asks the browser for permission
 * and tells the server what the user wants: how long before a rehearsal
 * and an event, and for which groups. The menu stays hidden in browsers
 * that cannot receive push messages.
 */
(function () {
    'use strict';

    function keyBytes(base64) {
        var padded = (base64 + '==='.slice((base64.length + 3) % 4)).replace(/-/g, '+').replace(/_/g, '/');
        var raw = atob(padded);
        var bytes = new Uint8Array(raw.length);
        for (var i = 0; i < raw.length; i++) {
            bytes[i] = raw.charCodeAt(i);
        }
        return bytes;
    }

    function init(box) {
        if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
            return;
        }

        var api = box.getAttribute('data-api');
        var status = box.querySelector('[data-te-status]');
        var fields = box.querySelector('[data-te-fields]');
        var on = box.querySelector('[data-te-on]');
        var off = box.querySelector('[data-te-off]');
        var probe = box.querySelector('select[name="te_probe"]');
        var event = box.querySelector('select[name="te_veranstaltung"]');
        var registration = null;
        var subscription = null;

        function say(text) {
            status.textContent = text;
        }

        function groups() {
            var ids = [];
            box.querySelectorAll('input[name="te_gruppe"]:checked').forEach(function (input) {
                ids.push(input.value);
            });
            return ids.join(',');
        }

        function post(data) {
            return fetch(api, {
                method: 'POST',
                credentials: 'same-origin',
                body: new URLSearchParams(data)
            }).then(function (response) {
                return response.json().then(function (body) {
                    if (!response.ok) {
                        throw new Error(body.error || 'Fehler');
                    }
                    return body;
                });
            });
        }

        function show() {
            var subscribed = subscription !== null;
            on.hidden = subscribed;
            off.hidden = !subscribed;
            fields.hidden = false;
            say(subscribed
                ? 'Erinnerungen sind an.'
                : (Notification.permission === 'denied'
                    ? 'Benachrichtigungen sind für diese Seite blockiert. Erlaube sie in den Browser-Einstellungen (Symbol neben der Adresse), dann geht es hier weiter.'
                    : 'Erinnerungen sind aus.'));
            on.disabled = Notification.permission === 'denied';
        }

        function save() {
            if (subscription === null) {
                return Promise.resolve();
            }
            var json = subscription.toJSON();
            return post({
                'do': 'save',
                endpoint: subscription.endpoint,
                p256dh: (json.keys || {}).p256dh || '',
                auth: (json.keys || {}).auth || '',
                probe: probe.value,
                veranstaltung: event.value,
                groups: groups(),
                page: location.pathname + location.search
            }).then(function () {
                say('Gespeichert. Erinnerungen sind an.');
            }).catch(function (error) {
                say('Das Speichern ist fehlgeschlagen: ' + error.message);
            });
        }

        function load() {
            if (subscription === null) {
                return Promise.resolve();
            }
            return post({ 'do': 'info', endpoint: subscription.endpoint }).then(function (info) {
                if (!info.subscribed) {
                    // The server forgot it (removed there): subscribe again on the next tap
                    subscription.unsubscribe().catch(function () {});
                    subscription = null;
                    return;
                }
                probe.value = String(info.probe);
                event.value = String(info.veranstaltung);
                box.querySelectorAll('input[name="te_gruppe"]').forEach(function (input) {
                    input.checked = info.groups.indexOf(parseInt(input.value, 10)) !== -1;
                });
            }).catch(function () {});
        }

        on.addEventListener('click', function () {
            on.disabled = true;
            say('Einen Moment …');
            Notification.requestPermission().then(function (permission) {
                if (permission !== 'granted') {
                    throw new Error('Ohne Erlaubnis kann keine Erinnerung kommen.');
                }
                return registration.pushManager.subscribe({
                    userVisibleOnly: true,
                    applicationServerKey: keyBytes(box.getAttribute('data-key'))
                });
            }).then(function (created) {
                subscription = created;
                return save();
            }).catch(function (error) {
                subscription = null;
                say(error.message || 'Das Einrichten ist fehlgeschlagen.');
            }).then(function () {
                show();
                if (subscription !== null) {
                    say('Erinnerungen sind an.');
                }
                on.disabled = Notification.permission === 'denied';
            });
        });

        off.addEventListener('click', function () {
            if (subscription === null) {
                return;
            }
            var endpoint = subscription.endpoint;
            off.disabled = true;
            post({ 'do': 'remove', endpoint: endpoint }).catch(function () {}).then(function () {
                return subscription.unsubscribe().catch(function () {});
            }).then(function () {
                subscription = null;
                off.disabled = false;
                show();
            });
        });

        // A change is saved at once while reminders are on
        box.addEventListener('change', function (change) {
            if (subscription !== null && change.target.closest('[data-te-fields]')) {
                save();
            }
        });

        navigator.serviceWorker.register(box.getAttribute('data-worker')).then(function () {
            return navigator.serviceWorker.ready;
        }).then(function (ready) {
            registration = ready;
            return ready.pushManager.getSubscription();
        }).then(function (existing) {
            subscription = existing;
            box.hidden = false;
            return load();
        }).then(show).catch(function () {
            // No service worker (private mode, old browser): the menu stays hidden
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('[data-termine-push]').forEach(init);
    });
})();
