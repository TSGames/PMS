/**
 * Termine: Erinnerungen per Push-Nachricht - anonyme Abos, Schutz des
 * Endpunkts, Aufklappmenü auf der Website, Backend-Reiter, Cron-Versand.
 *
 * Die Push-Dienste der Browser sind hier nicht erreichbar; geprüft wird
 * deshalb alles bis zum Versand: wer wann dran ist und was markiert wird.
 */

const { test, expect } = require('@playwright/test');
const { execFileSync } = require('child_process');
const path = require('path');
const { login, resetDatabase, submit } = require('../lib/admin');

const REPO_ROOT = path.resolve(__dirname, '../../..');

// Echte Schlüsselformate (65 Byte Punkt, 16 Byte Geheimnis), nicht zu verwenden
const KEY = 'BHPpKJu2UrcUrEvHBYSwzrq_3i7y4twPsoYEvtT0zw2EwicWvAKYCdSRF-BCtQ8VJujOD-H1CrH1Pv_8-iYy_DI';
const AUTH = '7Qb4co6SNBFtLciu5175cQ';
const ENDPOINT = 'https://fcm.googleapis.com/fcm/send/testgeraet';

function sql(query) {
  return execFileSync('php', ['-r', `
    $d = new SQLite3(getenv("PMS_MOCK_DB") ?: "/var/db/default.sqlite");
    $r = $d->querySingle($argv[1]);
    echo $r === null ? "" : $r;
  `, query], { encoding: 'utf8' });
}

function exec(query) {
  execFileSync('php', ['-r', `
    $d = new SQLite3(getenv("PMS_MOCK_DB") ?: "/var/db/default.sqlite");
    $d->exec($argv[1]);
  `, query]);
}

function inDays(days) {
  return new Date(Date.now() + days * 864e5).toISOString().slice(0, 10);
}

/** Läuft wie im Container: cron.php im Webroot, Module aus dem Laufzeitverzeichnis. */
function runCron() {
  return execFileSync('php', ['cron.php'], {
    cwd: path.join(REPO_ROOT, 'src'),
    encoding: 'utf8',
    env: {
      ...process.env,
      PMS_MODULES_DIR: path.join(REPO_ROOT, 'tests/.runtime/modules'),
      PMS_FILES_DIR: path.join(REPO_ROOT, 'tests/.runtime/files'),
    },
  });
}

async function enableTermine(page) {
  await page.goto('admin/module');
  const row = page.locator('tr', { hasText: 'Termine' });
  if (await row.locator('input[value="Installieren"]').count()) {
    await submit(page, row.locator('input[value="Installieren"]'));
  }
  await submit(page, row.locator('input[value="Einschalten"]'));
  await expect(row).toContainText('Eingeschaltet');
}

function api(page, data, headers = {}) {
  return page.request.post('module.php?m=termine&e=push', { form: data, headers });
}

function switchReminders(on) {
  exec(`INSERT OR REPLACE INTO mod_termine_setting (name, value) VALUES ('push_enabled', '${on ? 1 : 0}')`);
}

test.beforeEach(async ({ page }) => {
  resetDatabase();
  await login(page, 'admin');
  await enableTermine(page);
});

// Off until a site decides: no menu, no endpoint, no sending, and the
// switch lives in the backend
test('Erinnerungen: sind standardmäßig aus und im Backend einschaltbar', async ({ page }) => {
  exec(`UPDATE item SET content = '#termine#' WHERE id = 2`);

  await page.goto('index.php?item=2');
  await expect(page.locator('[data-termine-push]')).toHaveCount(0);
  expect((await page.request.get('module.php?m=termine&e=sw')).status()).toBe(404);
  expect((await api(page, { do: 'save', endpoint: ENDPOINT, p256dh: KEY, auth: AUTH, probe: '1440' })).status()).toBe(404);
  expect(sql('SELECT COUNT(*) FROM mod_termine_push')).toBe('0');

  // Backend: the tab offers the switch, but no message form yet
  await page.goto('admin/modul/termine?tab=push');
  await expect(page.locator('input[name="push_enabled"]')).not.toBeChecked();
  await expect(page.locator('input[name="push_message"]')).toHaveCount(0);

  await page.check('input[name="push_enabled"]');
  await submit(page, 'input[name="push_settings"]');
  await expect(page.locator('.info_ok')).toContainText('eingeschaltet');
  await expect(page.locator('input[name="push_message"]')).toBeVisible();

  await page.goto('index.php?item=2');
  await expect(page.locator('[data-termine-push]')).toBeVisible();
  expect((await api(page, { do: 'save', endpoint: ENDPOINT, p256dh: KEY, auth: AUTH, probe: '1440' })).status()).toBe(200);

  // Off again: the subscription stays but nothing is offered or sent
  await page.goto('admin/modul/termine?tab=push');
  await page.uncheck('input[name="push_enabled"]');
  await submit(page, 'input[name="push_settings"]');
  await expect(page.locator('.info_ok')).toContainText('ausgeschaltet');
  expect(sql('SELECT COUNT(*) FROM mod_termine_push')).toBe('1');
  await page.goto('index.php?item=2');
  await expect(page.locator('[data-termine-push]')).toHaveCount(0);
});

test('Erinnerungen: alle Abos lassen sich mit Rückfrage löschen', async ({ page }) => {
  switchReminders(true);
  await api(page, { do: 'save', endpoint: ENDPOINT, p256dh: KEY, auth: AUTH, probe: '1440' });
  exec(`INSERT INTO mod_termine_push_sent (sub, event, lead, stamp) VALUES (1, 1, 1440, '2099-01-01 19:30')`);

  await page.goto('admin/modul/termine?tab=push&delete_push=all');
  await expect(page.locator('.form-card')).toContainText('Alle Erinnerungs-Abos löschen');
  // Backing out deletes nothing
  await page.getByRole('link', { name: 'Abbrechen' }).click();
  expect(sql('SELECT COUNT(*) FROM mod_termine_push')).toBe('1');

  await page.goto('admin/modul/termine?tab=push&delete_push=all');
  await submit(page, 'input[name="confirm_delete"]');
  expect(sql('SELECT COUNT(*) FROM mod_termine_push')).toBe('0');
  expect(sql('SELECT COUNT(*) FROM mod_termine_push_sent')).toBe('0');
});

test('Erinnerungen: ausgeschaltet verschickt der Cron nichts', async ({ page }) => {
  exec(`INSERT INTO mod_termine_event (id, typ, datum, uhrzeit, ort, titel) VALUES (1, 'probe', '${inDays(1)}', '19:30', '', '')`);
  const alt = Math.floor(Date.now() / 1000) - 3 * 86400;
  exec(`INSERT INTO mod_termine_push (id, endpoint, p256dh, auth, probe_lead, veranstaltung_lead, created, changed) VALUES
    (1, '${ENDPOINT}', '${KEY}', '${AUTH}', 4320, 0, ${alt}, ${alt})`);

  runCron();
  expect(sql('SELECT COUNT(*) FROM mod_termine_push_sent')).toBe('0');

  switchReminders(true);
  runCron();
  expect(sql('SELECT COUNT(*) FROM mod_termine_push_sent')).toBe('1');
});

test('Erinnerungen: Endpunkt nimmt nur echte Abos an und verwaltet sie anonym', async ({ page }) => {
  switchReminders(true);
  expect((await page.request.get('module.php?m=termine&e=push')).status()).toBe(405);

  // Unbekannt, dann ungültige Ziele und Schlüssel
  expect(await (await api(page, { do: 'info', endpoint: ENDPOINT })).json()).toEqual({ subscribed: false });
  expect((await api(page, { do: 'save', endpoint: 'https://127.0.0.1/hook', p256dh: KEY, auth: AUTH })).status()).toBe(400);
  expect((await api(page, { do: 'save', endpoint: ENDPOINT, p256dh: 'B' + 'x'.repeat(85), auth: AUTH })).status()).toBe(400);
  expect(sql('SELECT COUNT(*) FROM mod_termine_push')).toBe('0');

  // Anmelden mit Auswahl je Art, dann ändern
  const saved = await api(page, { do: 'save', endpoint: ENDPOINT, p256dh: KEY, auth: AUTH, probe: '1440', veranstaltung: '4320', groups: '', page: '/index.php?item=2' });
  expect(saved.status()).toBe(200);
  expect(await (await api(page, { do: 'info', endpoint: ENDPOINT })).json())
    .toEqual({ subscribed: true, probe: 1440, veranstaltung: 4320, groups: [] });
  await api(page, { do: 'save', endpoint: ENDPOINT, p256dh: KEY, auth: AUTH, probe: '0', veranstaltung: '60', page: '//evil.test/x' });
  expect(sql('SELECT probe_lead || "," || veranstaltung_lead || "," || page FROM mod_termine_push')).toBe('0,60,/');
  expect(sql('SELECT COUNT(*) FROM mod_termine_push')).toBe('1');

  // Eine Dauer, die es nicht gibt, wird zu "keine Erinnerung"
  await api(page, { do: 'save', endpoint: ENDPOINT, p256dh: KEY, auth: AUTH, probe: '7', veranstaltung: '1440' });
  expect(sql('SELECT probe_lead FROM mod_termine_push')).toBe('0');

  // Fremde Seite darf nicht anfragen
  expect((await api(page, { do: 'info', endpoint: ENDPOINT }, { Origin: 'https://evil.test' })).status()).toBe(403);

  // Abmelden löscht
  await api(page, { do: 'remove', endpoint: ENDPOINT });
  expect(sql('SELECT COUNT(*) FROM mod_termine_push')).toBe('0');
});

test('Erinnerungen: zu viele schreibende Anfragen werden gebremst, die Adresse nur als Hash gespeichert', async ({ page }) => {
  switchReminders(true);
  let blocked = 0;
  for (let i = 0; i < 24; i++) {
    const response = await api(page, { do: 'remove', endpoint: ENDPOINT + i });
    blocked += response.status() === 429 ? 1 : 0;
  }
  expect(blocked).toBe(4);

  expect(sql('SELECT COUNT(*) FROM mod_termine_push_attempt')).toBe('20');
  expect(sql('SELECT ip FROM mod_termine_push_attempt LIMIT 1')).toMatch(/^[0-9a-f]{64}$/);
  // Lesen bleibt frei
  expect((await api(page, { do: 'info', endpoint: ENDPOINT })).status()).toBe(200);
});

test('Erinnerungen: Aufklappmenü auf der Website, Service Worker und Platzhalter', async ({ page }) => {
  switchReminders(true);
  exec(`INSERT INTO mod_termine_group (id, name, slug, sort) VALUES (1, 'Chor', 'chor', 10), (2, 'Bergfreunde', 'bergfreunde', 20)`);
  exec(`UPDATE item SET content = '<p>Vorab</p>#termine_erinnerung#' WHERE id = 2`);

  const worker = await page.request.get('module.php?m=termine&e=sw');
  expect(worker.headers()['content-type']).toContain('javascript');
  expect(await worker.text()).toContain("addEventListener('push'");

  await page.goto('index.php?item=2');
  const menu = page.locator('[data-termine-push]');
  await expect(menu).toBeVisible();
  await menu.locator('summary').click();
  await expect(menu.locator('select[name="te_probe"]')).toHaveValue('1440');
  await expect(menu.locator('select[name="te_veranstaltung"]')).toHaveValue('2880');
  await expect(menu.locator('select[name="te_probe"] option')).toHaveCount(9);
  // Bei mehreren Gruppen kann man sie wählen
  await expect(menu.locator('input[name="te_gruppe"]')).toHaveCount(2);
  await expect(menu.locator('[data-te-on]')).toBeVisible();
  await expect(menu.locator('[data-te-off]')).toBeHidden();

  // Die Gruppe heißt nicht "erinnerung": der Platzhalter bleibt das Menü
  await page.goto('admin/modul/termine?new_group=yes');
  await page.fill('#name', 'Erinnerung');
  await page.fill('#slug', 'erinnerung');
  await submit(page, 'input[name="group"]');
  expect(sql("SELECT COUNT(*) FROM mod_termine_group WHERE slug = 'erinnerung'")).toBe('0');
});

test('Erinnerungen: Backend-Reiter zeigt den Stand und verschickt Nachrichten', async ({ page }) => {
  switchReminders(true);
  await api(page, { do: 'save', endpoint: ENDPOINT, p256dh: KEY, auth: AUTH, probe: '1440', veranstaltung: '0' });

  await page.goto('admin/modul/termine?tab=push');
  const stand = page.locator('.form-card', { hasText: 'Stand' });
  await expect(stand).toContainText('1 Gerät hat Erinnerungen eingeschaltet');
  await expect(stand).toContainText('1 für Proben, 0 für Veranstaltungen');

  // Ohne Überschrift keine Nachricht
  await submit(page, 'input[name="push_message"]');
  await expect(page.locator('.field-error, .error, [class*="error"]').first()).toContainText('Überschrift');

  await page.fill('#push_title', 'Probe heute fällt aus');
  await submit(page, 'input[name="push_message"]');
  await expect(page.locator('.info_ok')).toContainText('Nachricht an');
});

test('Erinnerungen: der Cron schickt jede fällige Erinnerung einmal und übergeht defekte Abos', async ({ page }) => {
  switchReminders(true);
  const morgen = inDays(1);
  exec(`INSERT INTO mod_termine_event (id, typ, datum, uhrzeit, ort, titel) VALUES
    (1, 'probe', '${morgen}', '19:30', 'Gemeindehaus', ''),
    (2, 'veranstaltung', '${inDays(30)}', '18:00', '', 'Weit weg')`);
  // 3 Tage alt, damit die Erinnerung nicht "vor dem Einrichten" liegt
  const alt = Math.floor(Date.now() / 1000) - 3 * 86400;
  exec(`INSERT INTO mod_termine_push (id, endpoint, p256dh, auth, probe_lead, veranstaltung_lead, created, changed) VALUES
    (1, '${ENDPOINT}', '${KEY}', '${AUTH}', 4320, 10080, ${alt}, ${alt}),
    (2, 'https://fcm.googleapis.com/fcm/send/kaputt', 'B${'x'.repeat(85)}', '${AUTH}', 4320, 0, ${alt}, ${alt}),
    (3, 'https://fcm.googleapis.com/fcm/send/aus', '${KEY}', '${AUTH}', 0, 0, ${alt}, ${alt})`);

  runCron();
  // Nur die Probe morgen (die Veranstaltung ist zu weit weg), nichts für das
  // Gerät ohne Erinnerung; das defekte Abo wird entfernt, ohne den Rest zu stoppen
  expect(sql("SELECT COUNT(*) FROM mod_termine_push_sent WHERE sub = 1 AND event = 1")).toBe('1');
  expect(sql("SELECT COUNT(*) FROM mod_termine_push_sent WHERE sub = 3 OR event = 2")).toBe('0');
  expect(sql('SELECT group_concat(id) FROM (SELECT id FROM mod_termine_push ORDER BY id)')).toBe('1,3');

  // Zweiter Lauf: nichts doppelt; die Markierung des entfernten Abos wird aufgeräumt
  runCron();
  expect(sql('SELECT group_concat(sub || ":" || event) FROM mod_termine_push_sent')).toBe('1:1');
});
