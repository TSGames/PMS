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
const { login, logout, resetDatabase, submit, expectNoPhpError } = require('../lib/admin');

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

test('Termine: anlegen, Titel nur bei Veranstaltungen, duplizieren, löschen', async ({ page }) => {
  await enableModule(page, 'Termine');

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
  await submit(page, 'input[name="event"]');
  await expect(page.locator('table.data-table')).toContainText('Adventskonzert');

  // Eine Probe behält keinen Titel, auch wenn einer mitgeschickt wird
  await page.goto('admin/modul/termine?new=yes');
  await page.fill('#datum', inDays(3));
  await page.fill('#ort', 'Wernshausen');
  await page.evaluate(() => { document.getElementById('titel').value = 'heimlich'; });
  await submit(page, 'input[name="event"]');
  expect(sql("SELECT titel FROM mod_termine_event WHERE typ = 'probe'")).toBe('');

  await submit(page, page.locator('a[title="Duplizieren (+7 Tage)"]').first());
  expect(sql("SELECT COUNT(*) FROM mod_termine_event WHERE typ = 'probe'")).toBe('2');
  expect(sql(`SELECT COUNT(*) FROM mod_termine_event WHERE datum = '${inDays(10)}'`)).toBe('1');

  await submit(page, page.locator('a[title="Löschen"]').first());
  await submit(page, 'input[name="confirm_delete"]');
  expect(sql('SELECT COUNT(*) FROM mod_termine_event')).toBe('2');
});

test('Termine: duplizieren ohne Sicherheitstoken wird abgewiesen', async ({ page }) => {
  await enableModule(page, 'Termine');
  exec(`INSERT INTO mod_termine_event (typ, datum, uhrzeit, ort) VALUES ('probe', '${inDays(2)}', '20:00', 'Möckers')`);

  await page.goto('admin/modul/termine?duplicate=1');
  expect(sql('SELECT COUNT(*) FROM mod_termine_event')).toBe('1');
});

test('Termine: Website zeigt nächste Termine, Liste, Archiv und Kalender', async ({ page }) => {
  await enableModule(page, 'Termine');
  exec(`INSERT INTO mod_termine_event (typ, datum, uhrzeit, ort, titel, chor, bergfreunde) VALUES
    ('probe', '${inDays(2)}', '20:00', 'Wernshausen', '', 1, 0),
    ('probe', '${inDays(9)}', '20:00', 'Möckers', '', 0, 1),
    ('veranstaltung', '${inDays(30)}', '19:00', '<b>Halle</b>', 'Sommer [php]echo 1;[/php]', 1, 0),
    ('probe', '${inDays(-5)}', '20:00', 'Schmalkalden', '', 1, 0)`);
  exec("UPDATE item SET content = '#termine#<h2>Bergfreunde</h2>#termine_bergfreunde#' WHERE id = 2");

  await page.goto('index.php?item=2');
  const naechste = page.locator('.termine-naechste .termin-karte');
  await expect(naechste).toHaveCount(2);
  await expect(naechste.nth(0)).toContainText('Nächste Probe');
  await expect(naechste.nth(0)).toContainText('Wernshausen');
  await expect(naechste.nth(1)).toContainText('Nächste Veranstaltung');
  // Gepflegter Text bleibt Text
  await expect(naechste.nth(1)).toContainText('<b>Halle</b>');
  await expect(naechste.nth(1)).toContainText('Sommer [php]echo 1;[/php]');

  await expect(page.locator('.termine-druckbereich tbody tr')).toHaveCount(3);
  await expect(page.locator('.termine-archiv summary')).toContainText('Vergangene Termine (1)');
  await expect(page.locator('.termine-kalender')).toBeVisible();
  await expect(page.locator('[data-termine-print]')).toBeVisible();

  // Der zweite Platzhalter zeigt nur die Gruppe
  const bergfreunde = page.locator('.mod-termine').last().locator('tbody tr');
  await expect(bergfreunde).toHaveCount(1);
  await expect(bergfreunde).toContainText('Möckers');

  await page.click('text=Nächster Monat');
  await expect(page).toHaveURL(/termine_monat=\d{4}-\d{2}/);
  await expect(page.locator('.termine-kalender')).toBeVisible();
  await expectNoPhpError(page);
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

test('Termine: Probenpläne aus Inhalten übernehmen, Kurzfassung je Gruppe', async ({ page }) => {
  await enableModule(page, 'Termine');

  // Wie bisher: je Gruppe eine Unterkategorie, ein Inhalt je Plan. Der Plan
  // der Bergfreunde hat keine eigenen weiteren Termine und übernimmt die
  // des gleichnamigen Plans der Chorgemeinschaft.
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
  await expect(page.locator('#choir_subcat')).toHaveValue('9');
  await expect(page.locator('#bergfreunde_subcat')).toHaveValue('14');
  await submit(page, 'input[name="legacy_import"]');
  await expect(page.locator('body')).toContainText('2 Pläne gelesen');

  expect(sql("SELECT COUNT(*) FROM mod_termine_event WHERE typ = 'probe'")).toBe('4');
  expect(sql(`SELECT ort FROM mod_termine_event WHERE datum = '${chorProbe}'`)).toBe('Möckers');
  expect(sql("SELECT uhrzeit || '|' || titel || '|' || chor || bergfreunde FROM mod_termine_event WHERE typ = 'veranstaltung'"))
    .toBe('16:00|Seniorenweihnachtsfeier in Möckers|11');

  // Ein zweiter Lauf legt nichts doppelt an
  await page.goto('admin/modul/termine?tab=import');
  await submit(page, 'input[name="legacy_import"]');
  expect(sql('SELECT COUNT(*) FROM mod_termine_event')).toBe('5');

  exec("UPDATE item SET content = '<h2>Chor</h2>#probenplan_chor#<h2>Bergfreunde</h2>#probenplan_bergfreunde#' WHERE id = 2");
  await page.goto('index.php?item=2');
  const kurz = page.locator('.probenplan-kurz');
  await expect(kurz).toHaveCount(2);
  await expect(kurz.nth(0).locator('.probenplan-singstunde')).toHaveText(`Die nächste Singstunde ist am ${sentenceDate(chorProbe)} in Möckers`);
  await expect(kurz.nth(1).locator('.probenplan-singstunde')).toHaveText(`Die nächste Singstunde ist am ${sentenceDate(bergProbe)} in Schmalkalden`);
  for (const index of [0, 1]) {
    await expect(kurz.nth(index).locator('.probenplan-termin'))
      .toHaveText(`Nächster Termin ist am ${sentenceDate(fest)}: 16 Uhr: Seniorenweihnachtsfeier in Möckers.`);
  }
  await expectNoPhpError(page);
});

test('Termine: ohne kommende Termine zeigt die Kurzfassung den Hinweis', async ({ page, request }) => {
  await enableModule(page, 'Termine');
  exec("UPDATE item SET content = '#probenplan_bergfreunde#' WHERE id = 2");
  const html = await (await request.get('index.php?item=2')).text();
  expect(html).toContain('Der aktuelle Probenplan erscheint hier in Kürze.');
});

test('Ein ausgeschaltetes Modul lässt seinen Platzhalter als Text stehen', async ({ page, request }) => {
  exec("UPDATE item SET content = 'Liste: #mitglieder#' WHERE id = 2");
  const html = await (await request.get('index.php?item=2')).text();
  expect(html).toContain('Liste: #mitglieder#');
});
