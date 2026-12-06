/**
 * Modulrechte: Moderatoren, die nur bestimmte Module pflegen dürfen.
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

async function enableModule(page, name) {
  await page.goto('admin/module');
  const row = () => page.locator('tr', { hasText: name });
  if (await row().locator('input[value="Installieren"]').count()) {
    await submit(page, row().locator('input[value="Installieren"]'));
  }
  await submit(page, row().locator('input[value="Einschalten"]'));
  await expect(row()).toContainText('Eingeschaltet');
}

const moderatorId = () => sql("SELECT id FROM user WHERE name = 'moderator'");

test.beforeEach(async ({ page }) => {
  resetDatabase();
  await login(page, 'admin');
  await enableModule(page, 'Termine');
  await enableModule(page, 'Galerie');
});

test('Die Benutzerverwaltung bietet nur eingeschaltete Module an und erklärt, dass es nur für Moderatoren gilt', async ({ page }) => {
  await page.goto(`admin/benutzer?edit=${moderatorId()}`);
  const section = page.locator('.form-section', { hasText: 'Nur für Moderatoren' });
  await expect(section).toContainText('Administratoren sehen ohnehin alle Module');
  await expect(section.locator('input[name="module_access[]"]')).toHaveCount(2);
  await expect(section).toContainText('Darf „Termine“ pflegen');
  await expect(section).toContainText('Darf „Galerie“ pflegen');
  await expect(section).not.toContainText('Mitglieder');

  await section.locator('input[value="termine"]').check();
  await submit(page, 'input[name="user"]');
  expect(sql('SELECT group_concat(module) FROM module_access')).toBe('termine');
  await expect(page.locator('table.data-table tr', { hasText: 'moderator' })).toContainText('Module: Termine');

  // An administrator gets no module rights stored
  const redakteur = sql("SELECT id FROM user WHERE name = 'redakteur'");
  await page.goto(`admin/benutzer?edit=${redakteur}`);
  await page.locator('input[name="module_access[]"][value="galerie"]').check();
  await submit(page, 'input[name="user"]');
  expect(sql(`SELECT COUNT(*) FROM module_access WHERE user = ${redakteur}`)).toBe('0');
  await expectNoPhpError(page);
});

test('Ein Moderator mit Modulrecht sieht nur sein Modul, alles andere bleibt zu', async ({ page, request }) => {
  await page.goto(`admin/benutzer?edit=${moderatorId()}`);
  await page.locator('input[name="module_access[]"][value="termine"]').check();
  await submit(page, 'input[name="user"]');
  await logout(page);

  await login(page, 'moderator');
  await expect(page).toHaveURL(/admin\/modul\/termine/);
  await expect(page.locator('h1, h2').first()).toContainText('Termine');
  const nav = await page.locator('.sidebar-nav .nav-label').allTextContents();
  expect(nav.map((t) => t.trim())).toEqual(expect.arrayContaining(['Termine']));
  expect(nav.map((t) => t.trim())).not.toContain('Inhalte');
  expect(nav.map((t) => t.trim())).not.toContain('Galerie');
  expect(nav.map((t) => t.trim())).not.toContain('Benutzerverwaltung');

  // It can work there
  await page.goto('admin/modul/termine?new=yes');
  await page.fill('#datum', '2027-01-08');
  await page.fill('#ort', 'Möckers');
  await submit(page, 'input[name="event"]');
  expect(sql('SELECT COUNT(*) FROM mod_termine_event')).toBe('1');

  // Everything else leads back to its module or is refused
  for (const path of ['admin', 'admin/inhalte', 'admin/benutzer', 'admin/einstellungen', 'admin/modul/galerie', 'admin/module']) {
    await page.goto(path);
    await expect(page, path).toHaveURL(/admin\/modul\/termine/);
  }
  const api = page.request;
  expect((await api.get('admin/modul/galerie/offen')).status()).toBe(403);
  expect((await api.get('admin/api/bilder')).status()).not.toBe(200);
  await expectNoPhpError(page);
});

test('Ohne Modulrecht kommt ein Moderator nicht ins Backend', async ({ page }) => {
  await logout(page);
  await page.goto('admin');
  await page.fill('input[name="login_name"]', 'moderator');
  await page.fill('input[name="login_password"]', 'admin123');
  await submit(page, 'input[name="login"]');
  await expect(page.locator('body')).toContainText('Ihre Berechtigungen sind zu niedrig');
  await expect(page.locator('input[name="login_name"]')).toBeVisible();
});

test('Ein ausgeschaltetes Modul gibt kein Recht mehr', async ({ page }) => {
  await page.goto(`admin/benutzer?edit=${moderatorId()}`);
  await page.locator('input[name="module_access[]"][value="galerie"]').check();
  await submit(page, 'input[name="user"]');

  await page.goto('admin/module');
  await submit(page, page.locator('tr', { hasText: 'Galerie' }).locator('input[value="Ausschalten"]'));
  await logout(page);

  await page.goto('admin');
  await page.fill('input[name="login_name"]', 'moderator');
  await page.fill('input[name="login_password"]', 'admin123');
  await submit(page, 'input[name="login"]');
  await expect(page.locator('body')).toContainText('Ihre Berechtigungen sind zu niedrig');
});

test('Ein Moderator mit Galerie-Recht teilt Fotos vom Handy in die Galerie, nicht in Inhalte', async ({ page }) => {
  await page.goto(`admin/benutzer?edit=${moderatorId()}`);
  await page.locator('input[name="module_access[]"][value="galerie"]').check();
  await submit(page, 'input[name="user"]');
  await logout(page);
  await login(page, 'moderator');
  await expect(page).toHaveURL(/admin\/modul\/galerie/);

  await page.evaluate(() => navigator.serviceWorker.ready);
  await page.reload();
  await expect.poll(() => page.evaluate(() => !!navigator.serviceWorker.controller)).toBe(true);
  await page.evaluate(() => {
    const form = document.createElement('form');
    form.method = 'post';
    form.enctype = 'multipart/form-data';
    form.action = 'admin/teilen';
    form.id = 'share-test';
    form.innerHTML = '<input type="file" name="images[]" multiple>';
    document.body.appendChild(form);
  });
  await page.setInputFiles('#share-test input', { name: 'foto.png', mimeType: 'image/png', buffer: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64') });
  await Promise.all([page.waitForURL(/geteiltes-bild\?geteilt=/), page.evaluate(() => document.getElementById('share-test').submit())]);

  await expect(page.locator('[data-galerie-share]')).toBeVisible();
  await expect(page.locator('[data-share-content]')).toHaveCount(0);
  await expect(page.locator('body')).not.toContainText('In einen Inhalt einfügen');
});
