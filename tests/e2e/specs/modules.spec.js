/**
 * Module: installieren, einschalten, Mitglieder und Termine pflegen,
 * Platzhalter auf der Website.
 *
 * Die Module kommen aus dem Arbeitsverzeichnis (modules/) und landen in
 * tests/.runtime/modules - siehe playwright.config.js. Die Datenbank wird
 * vor jedem Test neu aufgebaut, eingeschaltet wird deshalb jedes Mal neu.
 */

const { test, expect } = require('@playwright/test');
const { execFileSync } = require('child_process');
const fs = require('fs');
const { login, logout, resetDatabase, submit, expectNoPhpError, selectFilter } = require('../lib/admin');
const { writeXlsx, serial } = require('../lib/xlsx');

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

/** Installiert ein Modul, falls nötig, und schaltet es ein. */
async function enableModule(page, name) {
  await page.goto('admin/module');
  const row = () => page.locator('tr', { hasText: name });
  if (await row().locator('input[value="Installieren"]').count()) {
    await submit(page, row().locator('input[value="Installieren"]'));
  }
  await submit(page, row().locator('input[value="Einschalten"]'));
  await expect(row()).toContainText('Eingeschaltet');
}

/** ISO-Datum in so vielen Tagen. */
function inDays(days) {
  return new Date(Date.now() + days * 864e5).toISOString().slice(0, 10);
}

test.beforeEach(async ({ page }) => {
  resetDatabase();
  await login(page, 'admin');
});

test('Die Modulverwaltung bietet beide Module an', async ({ page }) => {
  await page.goto('admin/module');
  await expect(page.locator('table.data-table')).toContainText('Mitglieder');
  await expect(page.locator('table.data-table')).toContainText('Termine');
  await expectNoPhpError(page);
});

test('Ein eingeschaltetes Modul erscheint in der Navigation und lässt sich wieder ausschalten', async ({ page }) => {
  await enableModule(page, 'Mitglieder');
  await expect(page.locator('.sidebar-nav .nav-label', { hasText: 'Mitglieder' })).toBeVisible();

  await page.goto('admin/modul/mitglieder');
  await expect(page.locator('h1, h2').first()).toContainText('Mitglieder');
  await expectNoPhpError(page);

  await page.goto('admin/module');
  await submit(page, page.locator('tr', { hasText: 'Mitglieder' }).locator('input[value="Ausschalten"]'));
  await expect(page.locator('.sidebar-nav .nav-label', { hasText: 'Mitglieder' })).toHaveCount(0);
});

test('Nur Super-Administratoren dürfen Module verwalten', async ({ page }) => {
  await logout(page);
  await login(page, 'redakteur');
  await page.goto('admin/module');
  await expect(page.locator('body')).toContainText('Berechtigungen sind zu niedrig');
  await expect(page.locator('input[value="Installieren"], input[value="Einschalten"]')).toHaveCount(0);
});

test('Ohne Anmeldung wird kein Modul eingeschaltet', async ({ page, request }) => {
  await logout(page);
  await request.post('admin/module', { form: { module_do: 'activate', module_id: 'mitglieder' } });
  expect(sql("SELECT COUNT(*) FROM modules WHERE active = 1")).toBe('0');
});

test('Die Dateiauslieferung gibt nur Dateien aus public/ heraus', async ({ page, request }) => {
  await enableModule(page, 'Mitglieder');

  const css = await request.get('module_asset.php?m=mitglieder&f=mitglieder.css');
  expect(css.status()).toBe(200);
  expect(css.headers()['content-type']).toContain('text/css');

  for (const query of ['m=mitglieder&f=../module.php', 'm=mitglieder&f=module.php', 'm=../mitglieder&f=mitglieder.css', 'm=mitglieder&f=..%2Fsrc%2FView.php', 'm=nix&f=x.css']) {
    expect((await request.get(`module_asset.php?${query}`)).status(), query).toBe(404);
  }
});

test('Mitglieder: anlegen mit Bild, erscheint über den Platzhalter auf der Website', async ({ page }) => {
  await enableModule(page, 'Mitglieder');

  await page.goto('admin/modul/mitglieder?new_option=choir');
  await page.fill('#label', 'Sängerkranz Möckers');
  await page.fill('#color', '#0000bb');
  await submit(page, 'input[name="option"]');

  await page.goto('admin/modul/mitglieder?new=yes');
  await page.fill('#lastname', 'Simon');
  await page.fill('#firstname', 'Thomas');
  await page.fill('#birthday', '1961-05-15');
  await page.fill('#joined', '1987');
  await page.selectOption('#voice', { label: '2. Bass' });
  await page.selectOption('#choir', { label: 'Sängerkranz Möckers' });
  await page.setInputFiles('#portrait', {
    name: 'portrait.png',
    mimeType: 'image/png',
    buffer: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64'),
  });
  await submit(page, 'input[name="member"]');
  await expect(page.locator('table.data-table')).toContainText('Simon, Thomas');
  expect(sql('SELECT image FROM mod_mitglieder_member')).toMatch(/^m\d+_[0-9a-f]+\.jpg$/);

  exec("UPDATE item SET content = '<p>Wir sind #mitglieder_anzahl#.</p>#mitglieder#' WHERE id = 2");
  await page.goto('index.php?item=2');
  const karte = page.locator('.mod-mitglieder .mitglied');
  await expect(karte).toHaveCount(1);
  await expect(karte).toContainText('Simon, Thomas');
  await expect(karte).toContainText('Sängerkranz Möckers');
  await expect(karte).toContainText('Geboren am 15.05.1961');
  await expect(karte).toContainText('2. Bass');
  await expect(karte.locator('img')).toHaveAttribute('src', /images\/modules\/mitglieder\/m\d+_/);
  await expect(page.locator('body')).toContainText('Wir sind 1.');
  await expectNoPhpError(page);
});

test('Mitglieder: Eingaben prüft der Server, ein Dateifeld nimmt nur Bilder', async ({ page }) => {
  await enableModule(page, 'Mitglieder');

  await page.goto('admin/modul/mitglieder?new=yes');
  await page.fill('#joined', '1700');
  await submit(page, 'input[name="member"]');
  await expect(page.locator('.field-error').first()).toBeVisible();
  expect(sql('SELECT COUNT(*) FROM mod_mitglieder_member')).toBe('0');

  await page.fill('#lastname', 'Test');
  await page.fill('#joined', '2000');
  await page.setInputFiles('#portrait', { name: 'shell.php', mimeType: 'image/png', buffer: Buffer.from('<?php echo 1;') });
  await submit(page, 'input[name="member"]');
  await expect(page.locator('.field-error')).toContainText('JPEG');
  expect(sql('SELECT image FROM mod_mitglieder_member')).toBe('');
});

test('Mitglieder: gepflegte Texte werden auf der Website weder als HTML noch als [php] ausgewertet', async ({ page, request }) => {
  await enableModule(page, 'Mitglieder');
  exec("INSERT INTO mod_mitglieder_member (lastname, firstname) VALUES ('<img src=x onerror=alert(1)>', '[php]echo ''PW''.''NED'';[/php]')");
  exec("UPDATE item SET content = '#mitglieder#' WHERE id = 2");

  const html = await (await request.get('index.php?item=2')).text();
  expect(html).not.toContain('<img src=x onerror');
  expect(html).not.toContain('PWNED');
  expect(html).toContain('&lt;img src=x');
});

test('Mitglieder: Altdaten aus den Variablen übernehmen, zweiter Lauf legt nichts doppelt an', async ({ page }) => {
  await enableModule(page, 'Mitglieder');
  exec("INSERT INTO dynamic (searcher, replacer, makebr) VALUES ('#mitglied_39#', 'Simon\nThomas\n15.05.1961\n\n1987\nthomas_s.jpg\nBass 2\n', 1)");
  exec("INSERT INTO dynamic (searcher, replacer, makebr) VALUES ('#mitglied_40#', 'M&uuml;ller<br>Karl<br>03.02.1950<br><br>2001<br>fehlt.jpg<br>Tenor 1<br>w', 1)");

  await page.goto('admin/modul/mitglieder?tab=import');
  await expect(page.locator('body')).toContainText('2 Variablen gefunden');
  await submit(page, 'input[name="legacy_import"]');
  await expect(page.locator('body')).toContainText('2 Mitglieder übernommen');

  expect(sql("SELECT lastname || '|' || firstname || '|' || birthday || '|' || joined FROM mod_mitglieder_member WHERE legacy_key = '#mitglied_39#'"))
    .toBe('Simon|Thomas|1961-05-15|1987');
  expect(sql("SELECT o.label FROM mod_mitglieder_member m JOIN mod_mitglieder_option o ON o.id = m.voice WHERE m.legacy_key = '#mitglied_39#'")).toBe('2. Bass');
  expect(sql("SELECT lastname FROM mod_mitglieder_member WHERE legacy_key = '#mitglied_40#'")).toBe('Müller');

  await page.goto('admin/modul/mitglieder?tab=import');
  await expect(page.locator('input[name="legacy_import"]')).toBeDisabled();
  expect(sql('SELECT COUNT(*) FROM mod_mitglieder_member')).toBe('2');
});

/** "04.12." für ein ISO-Datum. */
function dayMonth(iso) {
  return `${iso.slice(8, 10)}.${iso.slice(5, 7)}.`;
}

/** "Freitag, dem 04.12.2026" für ein ISO-Datum. */
function sentenceDate(iso) {
  const days = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'];
  const date = new Date(`${iso}T12:00:00`);
  return `${days[date.getDay()]}, dem ${iso.slice(8, 10)}.${iso.slice(5, 7)}.${iso.slice(0, 4)}`;
}

/** Legt im Backend eine Gruppe an. */
async function createGroup(page, name, slug, eventsFrom = '') {
  await page.goto('admin/modul/termine?new_group=yes');
  await page.fill('#name', name);
  await page.fill('#slug', slug);
  if (eventsFrom !== '') {
    await page.selectOption('#events_from', { label: eventsFrom });
  }
  await submit(page, 'input[name="group"]');
  await expect(page.locator('table.data-table')).toContainText(`#probenplan_${slug}#`);
}

test('Mitglieder: Website filtert nach Chor und Stimme, Backend findet fehlende Angaben', async ({ page }) => {
  await enableModule(page, 'Mitglieder');
  exec(`INSERT INTO mod_mitglieder_option (id, grp, label, sort) VALUES (101, 'choir', 'Möckers', 1), (102, 'choir', 'Wernshausen', 2)`);
  const bass = sql("SELECT id FROM mod_mitglieder_option WHERE label = '2. Bass'");
  const tenor = sql("SELECT id FROM mod_mitglieder_option WHERE label = '1. Tenor'");
  exec(`INSERT INTO mod_mitglieder_member (lastname, firstname, birthday, joined, voice, choir, visible) VALUES
    ('Arnold', 'A', '1960-01-01', 1980, ${bass}, 101, 1),
    ('Bauer', 'B', '1961-01-01', 1981, ${tenor}, 101, 1),
    ('Claus', 'C', '1962-01-01', 0, ${bass}, 102, 1),
    ('Dietz', 'D', '', 1983, 0, 0, 1)`);
  exec("UPDATE item SET content = '#mitglieder#' WHERE id = 2");

  await page.goto('index.php?item=2');
  const filter = page.locator('.mitglieder-filter');
  await expect(filter).toBeVisible();
  await expect(filter.locator('.mitglieder-anzahl')).toHaveText('4 Sänger');
  await filter.getByRole('button', { name: 'Möckers' }).click();
  await expect(page.locator('.mitglied:visible')).toHaveCount(2);
  await filter.getByRole('button', { name: '2. Bass' }).click();
  await expect(page.locator('.mitglied:visible')).toHaveCount(1);
  await expect(page.locator('.mitglied:visible')).toContainText('Arnold');
  await expect(filter.locator('.mitglieder-anzahl')).toHaveText('1 Sänger');
  await filter.getByRole('button', { name: 'Alle Chöre' }).click();
  await expect(page.locator('.mitglied:visible')).toHaveCount(2);
  // Nur Stimmen, die vorkommen
  await expect(filter.getByRole('button', { name: '2. Tenor' })).toHaveCount(0);

  // Backend: leere Werte finden
  await page.goto('admin/modul/mitglieder?choir=-1');
  await expect(page.locator('table.data-table tbody tr')).toHaveCount(1);
  await expect(page.locator('table.data-table')).toContainText('Dietz');
  await page.goto('admin/modul/mitglieder?voice=-1');
  await expect(page.locator('table.data-table')).toContainText('Dietz');
  await page.goto('admin/modul/mitglieder?fehlt=beitritt');
  await expect(page.locator('table.data-table tbody tr')).toHaveCount(1);
  await expect(page.locator('table.data-table')).toContainText('Claus');
  await page.goto('admin/modul/mitglieder?fehlt=bild');
  await expect(page.locator('table.data-table tbody tr')).toHaveCount(4);
  // Ein gelöschter Chor zählt als "ohne Chor"
  exec('DELETE FROM mod_mitglieder_option WHERE id = 102');
  await page.goto('admin/modul/mitglieder?choir=-1');
  await expect(page.locator('table.data-table tbody tr')).toHaveCount(2);
  await expect(page.locator('#filter-choir')).toHaveValue('-1');
});

test('Termine: anlegen, Titel nur bei Veranstaltungen, Gruppen, duplizieren, löschen', async ({ page }) => {
  await enableModule(page, 'Termine');
  await createGroup(page, 'Chorgemeinschaft', 'chor');
  await createGroup(page, 'Bergfreunde', 'bergfreunde');

  await page.goto('admin/modul/termine?new=yes');
  await expect(page.locator('#titel')).toBeHidden();
  await page.selectOption('#typ', 'veranstaltung');
  await expect(page.locator('#titel')).toBeVisible();
  await page.fill('#datum', inDays(20));
  await page.fill('#ort', 'Kulturhalle Schmalkalden');
  await submit(page, 'input[name="event"]');
  await expect(page.locator('.field-error')).toContainText('Titel');
  expect(sql('SELECT COUNT(*) FROM mod_termine_event')).toBe('0');

  await page.fill('#titel', 'Adventskonzert');
  await page.fill('#uhrzeit', '19:00');
  await page.getByLabel('Chorgemeinschaft').check();
  await page.getByLabel('Bergfreunde').check();
  await submit(page, 'input[name="event"]');
  await expect(page.locator('table.data-table')).toContainText('Adventskonzert');
  // Gruppen mit gleicher Sortierzahl stehen alphabetisch
  await expect(page.locator('table.data-table')).toContainText('Bergfreunde, Chorgemeinschaft');

  // Eine Probe behält keinen Titel, auch wenn einer mitgeschickt wird
  await page.goto('admin/modul/termine?new=yes');
  await page.fill('#datum', inDays(3));
  await page.fill('#ort', 'Wernshausen');
  await page.getByLabel('Chorgemeinschaft').check();
  await page.evaluate(() => { document.getElementById('titel').value = 'heimlich'; });
  await submit(page, 'input[name="event"]');
  expect(sql("SELECT titel FROM mod_termine_event WHERE typ = 'probe'")).toBe('');

  await submit(page, page.locator('a[title="Duplizieren (+7 Tage)"]').first());
  expect(sql("SELECT COUNT(*) FROM mod_termine_event WHERE typ = 'probe'")).toBe('2');
  const copy = sql(`SELECT id FROM mod_termine_event WHERE datum = '${inDays(10)}'`);
  expect(sql(`SELECT COUNT(*) FROM mod_termine_event_group WHERE event = ${copy}`)).toBe('1');

  // Filter nach Gruppe
  await page.goto('admin/modul/termine');
  await page.selectOption('#filter-gruppe', { label: 'Bergfreunde' });
  await expect(page.locator('table.data-table tbody tr')).toHaveCount(1);

  await page.goto('admin/modul/termine');
  await submit(page, page.locator('a[title="Löschen"]').first());
  await submit(page, 'input[name="confirm_delete"]');
  expect(sql('SELECT COUNT(*) FROM mod_termine_event')).toBe('2');
  expect(sql('SELECT COUNT(*) FROM mod_termine_event_group WHERE event NOT IN (SELECT id FROM mod_termine_event)')).toBe('0');
});

test('Termine: Kennungen von Gruppen werden geprüft', async ({ page }) => {
  await enableModule(page, 'Termine');
  await createGroup(page, 'Chorgemeinschaft', 'chor');

  for (const slug of ['chor', 'liste', 'kalender_chor', 'Mit Leerzeichen']) {
    await page.goto('admin/modul/termine?new_group=yes');
    await page.fill('#name', 'Andere');
    await page.fill('#slug', slug);
    await submit(page, 'input[name="group"]');
    await expect(page.locator('.field-error'), slug).toBeVisible();
  }

  // Ohne Kennung entsteht sie aus dem Namen
  await page.goto('admin/modul/termine?new_group=yes');
  await page.fill('#name', 'Sängerkranz Möckers');
  await submit(page, 'input[name="group"]');
  expect(sql("SELECT slug FROM mod_termine_group WHERE name = 'Sängerkranz Möckers'")).toBe('saengerkranz_moeckers');
});

test('Termine: Liste, Kalender und Kurzfassung erben die Veranstaltungen der Elterngruppe', async ({ page }) => {
  await enableModule(page, 'Termine');
  exec(`INSERT INTO mod_termine_group (id, name, slug, sort, events_from) VALUES
    (1, 'Sängerkranz', 'saengerkranz', 10, 0), (2, 'Bergfreunde', 'bergfreunde', 20, 1)`);
  // Proben und Fest morgen; der Kalender wird auf diesen Monat gestellt
  const morgen = inDays(1);
  exec(`INSERT INTO mod_termine_event (id, typ, datum, uhrzeit, ort, titel) VALUES
    (1, 'probe', '${morgen}', '', 'Wernshausen', ''),
    (2, 'veranstaltung', '${morgen}', '16:00', '', 'Saengerkranz-Fest'),
    (3, 'probe', '${morgen}', '', 'Schmalkalden', ''),
    (4, 'veranstaltung', '${inDays(40)}', '18:00', '', 'Bergfreunde-Wanderung')`);
  exec('INSERT INTO mod_termine_event_group (event, grp) VALUES (1, 1), (2, 1), (3, 2), (4, 2)');
  exec(`UPDATE item SET content = '<div id="l">#termine_bergfreunde#</div><div id="k">#termine_kalender_bergfreunde#</div>'
    || '<div id="ks">#termine_kalender_saengerkranz#</div><div id="p">#probenplan_bergfreunde#</div><div id="x">#termine_kalender_gibtsnicht#</div>' WHERE id = 2`);

  await page.goto(`index.php?item=2&termine_monat=${morgen.slice(0, 7)}`);

  // Liste: eigene Probe und Veranstaltung, dazu das geerbte Fest - nicht die geerbte Probe
  const liste = page.locator('#l tbody');
  await expect(liste).toContainText('Schmalkalden');
  await expect(liste).toContainText('Bergfreunde-Wanderung');
  await expect(liste).toContainText('Saengerkranz-Fest');
  await expect(liste).not.toContainText('Wernshausen');

  // Kalender der Bergfreunde: dieselbe Menge
  const kalender = page.locator('#k .termine-kalender');
  await expect(kalender).toBeVisible();
  await expect(kalender).toContainText('Saengerkranz-Fest');
  await expect(kalender.locator('.termine-eintrag.termin-probe')).toHaveCount(1);

  // Kalender des Sängerkranzes: wird ersetzt und zeigt nur dessen Termine
  const kalenderSk = page.locator('#ks .termine-kalender');
  await expect(kalenderSk).toBeVisible();
  await expect(kalenderSk).toContainText('Saengerkranz-Fest');
  await expect(kalenderSk).not.toContainText('Bergfreunde-Wanderung');
  await expect(page.locator('body')).not.toContainText('#termine_kalender_saengerkranz#');

  // Kurzfassung: der früheste aus eigenen und geerbten Veranstaltungen
  await expect(page.locator('#p .probenplan-termin')).toContainText('16 Uhr: Saengerkranz-Fest');

  // Unbekannte Gruppe im Kalender-Platzhalter: Hinweis statt rohem Text
  await expect(page.locator('#x')).toContainText('Für #termine_kalender_gibtsnicht# gibt es keine Gruppe.');
  await expectNoPhpError(page);
});

test('Termine: Standard-Uhrzeit der Gruppe und Kalendereinträge zum Antippen', async ({ page }) => {
  await enableModule(page, 'Termine');
  await page.goto('admin/modul/termine?new_group=yes');
  await page.fill('#name', 'Chorgemeinschaft');
  await page.fill('#slug', 'chor');
  await page.fill('#probe_uhrzeit', '19:30');
  await submit(page, 'input[name="group"]');
  await expect(page.locator('table.data-table')).toContainText('19:30 Uhr');

  const tag = inDays(1);
  exec(`INSERT INTO mod_termine_event (id, typ, datum, uhrzeit, ort, titel) VALUES
    (1, 'probe', '${tag}', '', 'Wernshausen', ''),
    (2, 'veranstaltung', '${tag}', '16:00', 'Stadtkirche', 'Ein sehr langer Titel für ein Konzert mit vielen Worten'),
    (3, 'veranstaltung', '${inDays(-30)}', '18:00', '', 'Vergangenes Konzert')`);
  exec("INSERT INTO mod_termine_event_group (event, grp) SELECT id, (SELECT id FROM mod_termine_group) FROM mod_termine_event");
  exec("UPDATE item SET content = '#probenplan_chor##termine_chor##termine_kalender_chor#' WHERE id = 2");

  await page.goto(`index.php?item=2&termine_monat=${tag.slice(0, 7)}`);
  // Probe ohne eigene Uhrzeit: die der Gruppe
  await expect(page.locator('.probenplan-singstunde')).toContainText('in Wernshausen um 19:30 Uhr');
  await expect(page.locator('.mod-termine tbody tr').first()).toContainText('19:30 Uhr');

  // Die Liste der Gruppe zeigt vergangene Termine eingeklappt darunter
  const archiv = page.locator('.mod-termine .termine-archiv');
  await expect(archiv.locator('summary')).toHaveText('Vergangene Termine (1)');
  await expect(archiv.locator('tbody')).toBeHidden();
  await archiv.locator('summary').click();
  await expect(archiv.locator('tbody')).toContainText('Vergangenes Konzert');

  // Kalender: Antippen öffnet die vollständigen Angaben, nur einer bleibt offen
  const konzert = page.locator('.termine-eintrag', { hasText: 'Ein sehr langer Titel' });
  await konzert.locator('summary').click();
  await expect(konzert.locator('.termine-eintrag-info')).toContainText('Stadtkirche');
  await expect(konzert.locator('.termine-eintrag-info')).toContainText('16:00 Uhr');
  await page.locator('.termine-eintrag', { hasText: '19:30' }).locator('summary').click();
  await expect(page.locator('.termine-eintrag[open]')).toHaveCount(1);
  await page.keyboard.press('Escape');
  await expect(page.locator('.termine-eintrag[open]')).toHaveCount(0);
});

test('Termine: Ortsangaben aufräumen', async ({ page }) => {
  await enableModule(page, 'Termine');
  exec(`INSERT INTO mod_termine_event (typ, datum, uhrzeit, ort) VALUES
    ('probe', '${inDays(1)}', '', 'Mittelschmalkalden, 19:30 Uhr!!'),
    ('probe', '${inDays(2)}', '', 'Schmalkalden 19 Uhr'),
    ('probe', '${inDays(3)}', '20:00', 'Schmalkalden 19 Uhr'),
    ('probe', '${inDays(4)}', '', 'Möckers - mit Mittelschmalkalden'),
    ('probe', '${inDays(5)}', '', 'Möckers')`);

  await page.goto('admin/modul/termine?tab=places');
  await expect(page.locator('.module-section')).toContainText('2 Ortsangaben enthalten eine Uhrzeit');
  await submit(page, 'input[name="places_split"]');
  await expect(page.locator('body')).toContainText('2 Termine bereinigt. 1 Termine mit abweichender eigener Uhrzeit blieben unverändert.');
  expect(sql("SELECT ort || '|' || uhrzeit FROM mod_termine_event WHERE datum = '" + inDays(1) + "'")).toBe('Mittelschmalkalden|19:30');
  expect(sql("SELECT ort || '|' || uhrzeit FROM mod_termine_event WHERE datum = '" + inDays(3) + "'")).toBe('Schmalkalden 19 Uhr|20:00');

  // Schreibweisen zusammenführen
  await page.goto(`admin/modul/termine?tab=places&replace=${encodeURIComponent('Möckers - mit Mittelschmalkalden')}`);
  await page.fill('#to', 'Möckers');
  await submit(page, 'input[name="place_replace"]');
  expect(sql("SELECT COUNT(*) FROM mod_termine_event WHERE ort = 'Möckers'")).toBe('2');

  // Als Ort anlegen; danach schlägt das Formular nur noch angelegte Orte vor
  await submit(page, page.locator('tr', { hasText: 'Mittelschmalkalden' }).locator('input[name="place_adopt"]'));
  expect(sql("SELECT name FROM mod_termine_place")).toBe('Mittelschmalkalden');
  await page.goto('admin/modul/termine?new=yes');
  expect(await page.locator('#orte option').evaluateAll((o) => o.map((x) => x.value))).toEqual(['Mittelschmalkalden']);
});

test('Termine: XLSX-Import mit Zuordnung, Prüfung und Duplikaterkennung', async ({ page }) => {
  await enableModule(page, 'Termine');
  exec("INSERT INTO mod_termine_group (id, name, slug) VALUES (1, 'Chorgemeinschaft', 'chor'), (2, 'Bergfreunde', 'bergfreunde')");
  const d1 = inDays(3);
  const d2 = inDays(5);
  const d3 = inDays(9);
  const d4 = inDays(12);
  const d5 = inDays(14);
  // Schon gespeichert: d1 in Wernshausen (Duplikat), d5 in Schmalkalden (anderer Ort am selben Tag)
  exec(`INSERT INTO mod_termine_event (typ, datum, uhrzeit, ort) VALUES ('probe', '${d1}', '', 'Wernshausen'), ('probe', '${d5}', '', 'Schmalkalden')`);

  const tm = (iso) => `${iso.slice(8, 10)}.${iso.slice(5, 7)}.`;
  const file = writeXlsx([
    [{ col: 'A', value: 'Datum' }, { col: 'B', value: 'Uhrzeit' }, { col: 'C', value: 'Ort' }, { col: 'D', value: 'Titel' }, { col: 'E', value: 'Gruppe' }],
    [{ col: 'A', value: serial(d1), kind: 'date' }, { col: 'B', value: 20 / 24, kind: 'time' }, { col: 'C', value: 'wernshausen ' }, { col: 'E', value: 'Chorgemeinschaft' }],
    // Lücke: keine Spalte B, keine Gruppe - es gelten die voreingestellten Gruppen
    [{ col: 'A', value: `Freitag, ${tm(d2)}` }, { col: 'C', value: 'Möckers', kind: 'inline' }],
    [{ col: 'A', value: serial(d3), kind: 'date' }, { col: 'B', value: '16 Uhr' }, { col: 'D', value: 'Konzert' }, { col: 'E', value: 'Bergfreunde, chor' }],
    [{ col: 'A', value: serial(d3), kind: 'date' }, { col: 'D', value: 'Konzert' }],
    [{ col: 'A', value: 'kein Datum' }, { col: 'C', value: 'Irgendwo' }],
    [{ col: 'A', value: serial(d4), kind: 'date' }],
    [{ col: 'A', value: serial(d5), kind: 'date' }, { col: 'C', value: 'Möckers' }],
  ]);

  // Schritt 1: Datei
  await page.goto('admin/modul/termine?tab=xlsx');
  await page.setInputFiles('#xlsx_file', file);
  await submit(page, 'input[name="xlsx_upload"]');

  // Schritt 2: Zuordnung aus den Überschriften erraten
  await expect(page.locator('input[name="map_header"]')).toBeChecked();
  await expect(page.locator('#map_date')).toHaveValue('0');
  await expect(page.locator('#map_time')).toHaveValue('1');
  await expect(page.locator('#map_place')).toHaveValue('2');
  await expect(page.locator('#map_title')).toHaveValue('3');
  await expect(page.locator('#map_groups')).toHaveValue('4');
  await page.getByLabel('Chorgemeinschaft').check();
  await page.fill('#map_year', d2.slice(0, 4));
  await submit(page, 'input[name="xlsx_preview"]');

  // Schritt 3: Prüfung
  const zeile = (n) => page.locator('table.data-table tbody tr', { has: page.locator(`td:nth-child(2):text-is("${n}")`) });
  await expect(zeile(2)).toContainText('Schon vorhanden');
  await expect(zeile(2).locator('input[type=checkbox]')).not.toBeChecked();
  await expect(zeile(2)).toContainText('20:00');
  await expect(zeile(3)).toContainText('Neu');
  await expect(zeile(3).locator('input[type=checkbox]')).toBeChecked();
  await expect(zeile(3)).toContainText('Chorgemeinschaft');
  await expect(zeile(4)).toContainText('Veranstaltung');
  await expect(zeile(4)).toContainText('16:00');
  await expect(zeile(4)).toContainText('Bergfreunde, Chorgemeinschaft');
  await expect(zeile(5)).toContainText('Doppelt in der Datei (wie Zeile 4)');
  await expect(zeile(5).locator('input[type=checkbox]')).not.toBeChecked();
  await expect(zeile(6)).toContainText('Datum „kein Datum“ nicht erkannt');
  await expect(zeile(6).locator('input[type=checkbox]')).toHaveCount(0);
  await expect(zeile(7)).toContainText('Probe ohne Ort');
  await expect(zeile(8)).toContainText('Am selben Tag gibt es schon: Schmalkalden');
  await expect(zeile(8).locator('input[type=checkbox]')).toBeChecked();

  await submit(page, 'input[name="xlsx_import"]');
  await expect(page.locator('body')).toContainText('3 Termine importiert.');
  expect(sql('SELECT COUNT(*) FROM mod_termine_event')).toBe('5');
  expect(sql(`SELECT ort FROM mod_termine_event WHERE datum = '${d2}'`)).toBe('Möckers');
  expect(sql(`SELECT uhrzeit || '|' || titel FROM mod_termine_event WHERE datum = '${d3}'`)).toBe('16:00|Konzert');
  expect(sql(`SELECT COUNT(*) FROM mod_termine_event_group l JOIN mod_termine_event e ON e.id = l.event WHERE e.datum = '${d3}'`)).toBe('2');
  // Nach dem Import beginnt der Assistent wieder mit der Dateiauswahl
  await page.goto('admin/modul/termine?tab=xlsx');
  await expect(page.locator('#xlsx_file')).toBeVisible();
});

test('Termine: XLSX-Datei, die sich nach dem Auswählen ändert, kommt trotzdem an', async ({ page }) => {
  // Android-Chrome liest die Datei erst beim Absenden; hat die liefernde App
  // (WhatsApp, Drive) sie inzwischen geändert, bricht es mit
  // ERR_UPLOAD_FILE_CHANGED ab. Desktop-Chrome lässt das Absenden hier zwar
  // durch, kann eine so geänderte Datei aber ebenfalls nicht mehr lesen
  // (NotReadableError) - ohne Kopie im Speicher schlüge die Prüfung unten fehl.
  await enableModule(page, 'Termine');
  const file = writeXlsx([
    [{ col: 'A', value: 'Datum' }, { col: 'B', value: 'Ort' }],
    [{ col: 'A', value: serial(inDays(3)), kind: 'date' }, { col: 'B', value: 'Möckers' }],
  ]);
  await page.goto('admin/modul/termine?tab=xlsx');
  await page.setInputFiles('#xlsx_file', file);
  await expect(page.locator('#xlsx_file[data-buffered]')).toHaveCount(1);

  // The original changes after it was chosen
  fs.appendFileSync(file, Buffer.alloc(64));
  fs.utimesSync(file, new Date(), new Date(Date.now() + 60000));
  const size = await page.evaluate(() => document.getElementById('xlsx_file').files[0].arrayBuffer().then((b) => b.byteLength, (e) => e.name));
  expect(size).toBe(fs.statSync(file).size - 64);

  await submit(page, 'input[name="xlsx_upload"]');
  await expect(page.locator('#map_date')).toHaveValue('0');
});

test('Termine: Filter finden Einträge ohne Gruppe und mit fehlenden Angaben', async ({ page }) => {
  await enableModule(page, 'Termine');
  const d = inDays(5);
  exec("INSERT INTO mod_termine_group (id, name, slug, probe_uhrzeit) VALUES (1, 'Chorgemeinschaft', 'chor', '20:00'), (2, 'Alt', 'alt', '')");
  exec(`INSERT INTO mod_termine_event (id, typ, datum, uhrzeit, ort, titel) VALUES
    (1, 'probe', '${d}', '', 'Möckers', ''),
    (2, 'probe', '${d}', '', 'Wernshausen', ''),
    (3, 'probe', '${d}', '19:00', ' ', ''),
    (4, 'veranstaltung', '${d}', '16:00', 'Halle', ''),
    (5, 'veranstaltung', '${d}', '16:00', 'Kirche', 'Konzert')`);
  // 1: group with default time; 2: only a deleted group; 3: no group; 4/5: group 1
  exec('INSERT INTO mod_termine_event_group (event, grp) VALUES (1, 1), (2, 99), (4, 1), (5, 1)');

  const shown = () => page.locator('table.data-table tbody tr td:nth-child(5)').allTextContents();
  await page.goto('admin/modul/termine');

  await selectFilter(page, 'gruppe', '-1');
  expect((await shown()).map((t) => t.trim()).sort()).toEqual(['', 'Wernshausen']);
  await selectFilter(page, 'gruppe', '0');

  await selectFilter(page, 'fehlt', 'gruppe');
  expect((await shown()).map((t) => t.trim()).sort()).toEqual(['', 'Wernshausen']);
  await selectFilter(page, 'fehlt', 'ort');
  expect(await shown()).toHaveLength(1);
  await selectFilter(page, 'fehlt', 'uhrzeit');
  // Möckers has the group's default time, Wernshausen has none
  expect((await shown()).map((t) => t.trim())).toEqual(['Wernshausen']);
  await selectFilter(page, 'fehlt', 'titel');
  expect((await shown()).map((t) => t.trim())).toEqual(['Halle']);
  await expectNoPhpError(page);
});

test('Termine: Wiederholung legt nach Bestätigung jeden Termin einzeln an', async ({ page }) => {
  await enableModule(page, 'Termine');
  exec("INSERT INTO mod_termine_group (id, name, slug) VALUES (1, 'Chorgemeinschaft', 'chor')");
  const start = inDays(7);
  const iso = (days) => new Date(new Date(start + 'T12:00:00Z').getTime() + days * 864e5).toISOString().slice(0, 10);
  // Already there: the second date
  exec(`INSERT INTO mod_termine_event (typ, datum, uhrzeit, ort) VALUES ('probe', '${iso(14)}', '', 'Möckers')`);

  await page.goto('admin/modul/termine?new=yes');
  await page.fill('#datum', start);
  await page.fill('#uhrzeit', '19:30');
  await page.fill('#ort', 'Möckers');
  await page.getByLabel('Chorgemeinschaft').check();
  await page.selectOption('#wiederholung', 'wochen');
  await page.fill('#alle', '2');
  await page.fill('#bis', iso(56));
  await submit(page, 'input[name="event"]');

  // Every date, the existing one not ticked
  await expect(page.locator('h1, h2').first()).toContainText('Wiederholung prüfen');
  await expect(page.locator('body')).toContainText('Alle 2 Wochen');
  const rows = page.locator('table.data-table tbody tr');
  await expect(rows).toHaveCount(5);
  await expect(rows.nth(1)).toContainText('Schon vorhanden');
  await expect(rows.nth(1).locator('input[type=checkbox]')).not.toBeChecked();
  await expect(page.locator('[data-bulk-count]')).toHaveText('4 angehakt');
  expect(sql('SELECT COUNT(*) FROM mod_termine_event')).toBe('1');

  // Back into the form keeps the values
  await submit(page, 'input[name="series_edit"]');
  await expect(page.locator('#wiederholung')).toHaveValue('wochen');
  await expect(page.locator('#bis')).toHaveValue(iso(56));
  await submit(page, 'input[name="event"]');

  // One date unticked by hand
  await rows.nth(4).locator('input[type=checkbox]').uncheck();
  await submit(page, 'input[name="series_create"]');
  await expect(page.locator('body')).toContainText('3 Termine angelegt.');
  expect(sql("SELECT COUNT(*) FROM mod_termine_event WHERE uhrzeit = '19:30'")).toBe('3');
  expect(sql(`SELECT group_concat(datum) FROM (SELECT datum FROM mod_termine_event WHERE uhrzeit = '19:30' ORDER BY datum)`)).toBe([iso(0), iso(28), iso(42)].join(','));
  expect(sql("SELECT COUNT(*) FROM mod_termine_event_group WHERE grp = 1")).toBe('3');

  // An end date before the start is refused in the form
  await page.goto('admin/modul/termine?new=yes');
  await page.fill('#datum', start);
  await page.fill('#ort', 'Möckers');
  await page.selectOption('#wiederholung', 'wochen');
  await page.fill('#bis', iso(-7));
  await submit(page, 'input[name="event"]');
  await expect(page.locator('body')).toContainText('Das Ende der Wiederholung liegt vor dem ersten Termin.');
});

test('Termine: mehrere markieren und mit Rückfrage löschen', async ({ page }) => {
  await enableModule(page, 'Termine');
  const d = inDays(3);
  exec(`INSERT INTO mod_termine_event (id, typ, datum, ort) VALUES (1, 'probe', '${d}', 'A'), (2, 'probe', '${d}', 'B'), (3, 'probe', '${d}', 'C')`);
  exec("INSERT INTO mod_termine_group (id, name, slug) VALUES (1, 'Chor', 'chor')");
  exec('INSERT INTO mod_termine_event_group (event, grp) VALUES (1, 1), (2, 1)');

  await page.goto('admin/modul/termine');
  await submit(page, 'input[name="events_delete"]');
  await expect(page.locator('body')).toContainText('Bitte markieren Sie zuerst');

  await page.locator('[data-bulk-value="1"]').click();
  await page.locator('input[name="select[]"][value="3"]').uncheck();
  await expect(page.locator('[data-bulk-count]')).toHaveText('2 angehakt');
  await submit(page, 'input[name="events_delete"]');
  await expect(page.locator('body')).toContainText('Diese 2 Termine löschen?');
  expect(sql('SELECT COUNT(*) FROM mod_termine_event')).toBe('3');
  await submit(page, 'input[name="confirm_delete"]');
  await expect(page.locator('body')).toContainText('2 Termine gelöscht.');
  expect(sql('SELECT group_concat(ort) FROM mod_termine_event')).toBe('C');
  expect(sql('SELECT COUNT(*) FROM mod_termine_event_group')).toBe('0');
});

test('Termine: XLSX-Import weist ungültige Dateien ab', async ({ page }) => {
  await enableModule(page, 'Termine');
  await page.goto('admin/modul/termine?tab=xlsx');
  await page.setInputFiles('#xlsx_file', { name: 'termine.xlsx', mimeType: 'application/octet-stream', buffer: Buffer.from('kein zip') });
  await submit(page, 'input[name="xlsx_upload"]');
  await expect(page.locator('.notice-error, .flash-error, [class*=error]').first()).toContainText('keine gültige XLSX-Datei');
  await expect(page.locator('#xlsx_file')).toBeVisible();
});

test('Termine: auf dem Handy Karten statt Tabelle und ein kompakter Kalender', async ({ page }) => {
  await enableModule(page, 'Termine');
  exec("INSERT INTO mod_termine_group (id, name, slug) VALUES (1, 'Chorgemeinschaft', 'chor')");
  const tag = inDays(2);
  exec(`INSERT INTO mod_termine_event (id, typ, datum, uhrzeit, ort, titel) VALUES
    (1, 'probe', '${tag}', '20:00', 'Wernshausen', ''),
    (2, 'veranstaltung', '${tag}', '16:00', '', 'Konzert in der Stadtkirche')`);
  exec('INSERT INTO mod_termine_event_group (event, grp) VALUES (1, 1), (2, 1)');
  exec("UPDATE item SET content = '#termine_chor##termine_kalender_chor#' WHERE id = 2");

  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto(`index.php?item=2&termine_monat=${tag.slice(0, 7)}`);
  // Wie viele Templates: Tabellen im Inhalt werden auf dem Handy aufgelöst
  await page.addStyleTag({ content: '@media (max-width:600px){ table tr, table td { display:block; width:auto; } table { width:auto; } }' });

  const liste = page.locator('.mod-termine').first();
  await expect(liste.locator('.termine-tabelle')).toBeHidden();
  await expect(liste.locator('.termine-agenda li')).toHaveCount(2);
  await expect(liste.locator('.termine-agenda li').first()).toContainText('16:00 Konzert in der Stadtkirche');

  const kalender = page.locator('.termine-kalender');
  // Das Raster bleibt ein Raster und nutzt die Breite
  expect(await kalender.locator('tbody tr').first().evaluate((tr) => getComputedStyle(tr).display)).toBe('table-row');
  expect((await kalender.locator('table').boundingBox()).width).toBeGreaterThan(300);
  await expect(kalender.locator('.termine-eintrag').first()).toBeHidden();
  await expect(kalender.locator('.termine-hat-eintraege')).toHaveCount(1);
  await expect(kalender.locator('.termine-monatsliste li')).toHaveCount(2);

  // Antippen des Tages springt zu seinen Terminen in der Monatsliste
  await kalender.locator('a.termine-tag').click();
  await expect(page).toHaveURL(new RegExp(`#termine-kalender-chor-${tag}$`));
  await expect(kalender.locator('.termine-monatsliste li:target')).toContainText('Konzert');
});

test('Termine: duplizieren ohne Sicherheitstoken wird abgewiesen', async ({ page }) => {
  await enableModule(page, 'Termine');
  exec(`INSERT INTO mod_termine_event (typ, datum, uhrzeit, ort) VALUES ('probe', '${inDays(2)}', '20:00', 'Möckers')`);

  await page.goto('admin/modul/termine?duplicate=1');
  expect(sql('SELECT COUNT(*) FROM mod_termine_event')).toBe('1');
});

test('Termine: Website zeigt nächste Termine, Liste, Archiv, Kalender und Termine je Gruppe', async ({ page }) => {
  await enableModule(page, 'Termine');
  exec("INSERT INTO mod_termine_group (id, name, slug, color, sort) VALUES (1, 'Chorgemeinschaft', 'chor', '#1e8449', 10), (2, 'Bergfreunde', 'bergfreunde', '', 20)");
  exec(`INSERT INTO mod_termine_event (id, typ, datum, uhrzeit, ort, titel) VALUES
    (1, 'probe', '${inDays(2)}', '20:00', 'Wernshausen', ''),
    (2, 'probe', '${inDays(9)}', '', 'Möckers', ''),
    (3, 'veranstaltung', '${inDays(30)}', '19:00', '<b>Halle</b>', 'Sommer [php]echo 1;[/php]'),
    (4, 'probe', '${inDays(-5)}', '20:00', 'Schmalkalden', '')`);
  exec('INSERT INTO mod_termine_event_group (event, grp) VALUES (1, 1), (2, 2), (3, 1), (4, 1)');
  exec("INSERT INTO mod_termine_place (name, color) VALUES ('Wernshausen', '#ff0000')");
  exec("UPDATE item SET content = '#termine#<h2>Bergfreunde</h2>#termine_bergfreunde#<p>#termine_unbekannt#</p>' WHERE id = 2");

  await page.goto('index.php?item=2');
  const naechste = page.locator('.termine-naechste .termin-karte');
  await expect(naechste).toHaveCount(2);
  await expect(naechste.nth(0)).toContainText('Nächste Probe');
  await expect(naechste.nth(0)).toContainText('Wernshausen');
  await expect(naechste.nth(0).locator('.termin-gruppe')).toHaveText('Chorgemeinschaft');
  await expect(naechste.nth(0).locator('span.termin-ort')).toHaveAttribute('style', 'color:#ff0000');
  await expect(naechste.nth(1)).toContainText('Nächste Veranstaltung');
  // Gepflegter Text bleibt Text
  await expect(naechste.nth(1)).toContainText('<b>Halle</b>');
  await expect(naechste.nth(1)).toContainText('Sommer [php]echo 1;[/php]');

  await expect(page.locator('.termine-druckbereich tbody tr')).toHaveCount(3);
  await expect(page.locator('.termine-archiv summary')).toContainText('Vergangene Termine (1)');
  await expect(page.locator('.termine-kalender')).toBeVisible();
  await expect(page.locator('[data-termine-print]')).toBeVisible();

  // Der Platzhalter einer Gruppe zeigt nur deren Termine
  const bergfreunde = page.locator('.mod-termine').last().locator('tbody tr');
  await expect(bergfreunde).toHaveCount(1);
  await expect(bergfreunde).toContainText('Möckers');
  // Eine unbekannte Gruppe ergibt einen Hinweis statt des rohen Platzhalters
  await expect(page.locator('body')).toContainText('Für #termine_unbekannt# gibt es keine Gruppe.');

  await page.click('text=Nächster Monat');
  await expect(page).toHaveURL(/termine_monat=\d{4}-\d{2}/);
  await expect(page.locator('.termine-kalender')).toBeVisible();
  await expectNoPhpError(page);
});

test('Termine: Probenpläne aus Inhalten übernehmen, Kurzfassung je Gruppe', async ({ page }) => {
  await enableModule(page, 'Termine');
  await createGroup(page, 'Chorgemeinschaft', 'chor');
  // Die Bergfreunde haben in ihren Plänen keine eigenen weiteren Termine
  await createGroup(page, 'Bergfreunde', 'bergfreunde', 'Chorgemeinschaft');

  const past = inDays(-20);
  const chorProbe = inDays(5);
  const bergProbe = inDays(2);
  const fest = inDays(8);
  const year = past.slice(0, 4);
  exec("INSERT INTO subcat (id, cat, name, sort, available) VALUES (9, 1, 'Probenplaene Chor', 1, 1), (14, 1, 'Probenplaene Bergfreunde', 2, 1)");
  exec(`INSERT INTO item (cat, subcat, name, content, available, visible, sort) VALUES
    (1, 9, 'IV', '<p>${year}</p><p><br></p><p>${dayMonth(past)} Wernshausen</p><p>${dayMonth(chorProbe)}&nbsp;Moeckers</p><p><br></p><p>${dayMonth(fest)} 16 Uhr: Seniorenweihnachtsfeier in Möckers</p>', 1, 1, 1),
    (1, 14, 'IV', '<p>${year}</p><p>${dayMonth(past)} Schmalkalden</p><p>${dayMonth(bergProbe)} Schmalkalden</p>', 1, 1, 1)`);

  await page.goto('admin/modul/termine?tab=import');
  const chorId = sql("SELECT id FROM mod_termine_group WHERE slug = 'chor'");
  const bergId = sql("SELECT id FROM mod_termine_group WHERE slug = 'bergfreunde'");
  await page.selectOption(`#subcat_${chorId}`, '9');
  await page.selectOption(`#subcat_${bergId}`, '14');
  await submit(page, 'input[name="legacy_import"]');
  await expect(page.locator('body')).toContainText('2 Pläne gelesen');

  expect(sql("SELECT COUNT(*) FROM mod_termine_event WHERE typ = 'probe'")).toBe('4');
  expect(sql(`SELECT ort FROM mod_termine_event WHERE datum = '${chorProbe}'`)).toBe('Möckers');
  expect(sql("SELECT uhrzeit || '|' || titel FROM mod_termine_event WHERE typ = 'veranstaltung'"))
    .toBe('16:00|Seniorenweihnachtsfeier in Möckers');

  // Ein zweiter Lauf legt nichts doppelt an
  await page.goto('admin/modul/termine?tab=import');
  await page.selectOption(`#subcat_${chorId}`, '9');
  await page.selectOption(`#subcat_${bergId}`, '14');
  await submit(page, 'input[name="legacy_import"]');
  expect(sql('SELECT COUNT(*) FROM mod_termine_event')).toBe('5');

  exec("UPDATE item SET content = '<h2>Chor</h2>#probenplan_chor#<h2>Bergfreunde</h2>#probenplan_bergfreunde#' WHERE id = 2");
  await page.goto('index.php?item=2');
  const kurz = page.locator('.probenplan-kurz');
  await expect(kurz).toHaveCount(2);
  await expect(kurz.nth(0).locator('.probenplan-singstunde')).toHaveText(`Die nächste Singstunde ist am ${sentenceDate(chorProbe)} in Möckers`);
  await expect(kurz.nth(1).locator('.probenplan-singstunde')).toHaveText(`Die nächste Singstunde ist am ${sentenceDate(bergProbe)} in Schmalkalden`);
  // Die Bergfreunde zeigen über "Veranstaltungen von" den Termin der Chorgemeinschaft
  for (const index of [0, 1]) {
    await expect(kurz.nth(index).locator('.probenplan-termin'))
      .toHaveText(`Nächster Termin ist am ${sentenceDate(fest)}: 16 Uhr: Seniorenweihnachtsfeier in Möckers.`);
  }
  await expectNoPhpError(page);
});

test('Termine: ohne kommende Termine zeigt die Kurzfassung den Hinweis', async ({ page, request }) => {
  await enableModule(page, 'Termine');
  exec("INSERT INTO mod_termine_group (name, slug) VALUES ('Bergfreunde', 'bergfreunde')");
  exec("UPDATE item SET content = '#probenplan_bergfreunde#' WHERE id = 2");
  const html = await (await request.get('index.php?item=2')).text();
  expect(html).toContain('Der aktuelle Probenplan erscheint hier in Kürze.');
});

test('Termine: Daten der Version 1.0 werden zu Gruppen', async ({ page }) => {
  // Tabelle und Inhalt wie nach Version 1.0: feste Spalten chor und bergfreunde
  exec(`CREATE TABLE mod_termine_event (id INTEGER PRIMARY KEY AUTOINCREMENT, typ TEXT NOT NULL DEFAULT 'probe',
    datum TEXT NOT NULL, uhrzeit TEXT NOT NULL DEFAULT '20:00', ort TEXT NOT NULL DEFAULT '', titel TEXT NOT NULL DEFAULT '',
    chor INTEGER NOT NULL DEFAULT 1, bergfreunde INTEGER NOT NULL DEFAULT 0)`);
  // Gruppentabelle wie in 1.1/1.2, noch ohne die Spalte probe_uhrzeit
  exec(`CREATE TABLE mod_termine_group (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, slug TEXT NOT NULL UNIQUE,
    color TEXT NOT NULL DEFAULT '', sort INTEGER NOT NULL DEFAULT 1000, events_from INTEGER NOT NULL DEFAULT 0)`);
  exec(`INSERT INTO mod_termine_event (typ, datum, ort, chor, bergfreunde) VALUES
    ('probe', '${inDays(2)}', 'Wernshausen', 1, 0), ('probe', '${inDays(3)}', 'Schmalkalden', 0, 1), ('probe', '${inDays(4)}', 'Möckers', 1, 1)`);

  await enableModule(page, 'Termine');

  expect(sql("SELECT group_concat(slug) FROM (SELECT slug FROM mod_termine_group ORDER BY sort)")).toBe('chor,bergfreunde');
  // Die Spalte der Version 1.3 ist nachgezogen
  expect(sql("SELECT COUNT(*) FROM pragma_table_info('mod_termine_group') WHERE name = 'probe_uhrzeit'")).toBe('1');
  expect(sql("SELECT COUNT(*) FROM mod_termine_event_group l JOIN mod_termine_group g ON g.id = l.grp WHERE g.slug = 'chor'")).toBe('2');
  expect(sql("SELECT COUNT(*) FROM mod_termine_event_group l JOIN mod_termine_group g ON g.id = l.grp WHERE g.slug = 'bergfreunde'")).toBe('2');

  // Ein neuer Termin gehört nicht wegen des alten Standardwerts zur Chorgemeinschaft
  await page.goto('admin/modul/termine?new=yes');
  await page.fill('#datum', inDays(6));
  await page.fill('#ort', 'Möckers');
  await submit(page, 'input[name="event"]');
  await page.goto('admin/module');
  await submit(page, page.locator('tr', { hasText: 'Termine' }).locator('input[value="Ausschalten"]'));
  await submit(page, page.locator('tr', { hasText: 'Termine' }).locator('input[value="Einschalten"]'));
  expect(sql('SELECT COUNT(*) FROM mod_termine_event_group')).toBe('4');
});

test('Ein ausgeschaltetes Modul lässt seinen Platzhalter als Text stehen', async ({ page, request }) => {
  exec("UPDATE item SET content = 'Liste: #mitglieder#' WHERE id = 2");
  const html = await (await request.get('index.php?item=2')).text();
  expect(html).toContain('Liste: #mitglieder#');
});
