/**
 * Modul Galerie: Alben, Hochladen mit Verkleinerung, Lightbox auf der
 * Website, interne Alben mit Zugangscode, Import der bisherigen Galerie.
 */

const { test, expect } = require('@playwright/test');
const { execFileSync } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');
const { login, logout, resetDatabase, submit, expectNoPhpError } = require('../lib/admin');

const REPO = path.resolve(__dirname, '../../..');
const IMPORT_DIR = path.join(REPO, 'src', 'galerie-import-test');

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

/** Writes a detailed test photo (noise on a gradient) as JPEG or PNG. */
function makeImage(file, width, height, seed = 1) {
  execFileSync('php', ['-r', `
    [$file, $w, $h, $seed] = [$argv[1], (int)$argv[2], (int)$argv[3], (int)$argv[4]];
    mt_srand($seed);
    $s = imagecreatetruecolor(intdiv($w, 4), intdiv($h, 4));
    for ($y = 0; $y < imagesy($s); $y++) for ($x = 0; $x < imagesx($s); $x++) {
      $n = mt_rand(0, 90);
      imagesetpixel($s, $x, $y, ($n + $x % 150) << 16 | ($n + $y % 120) << 8 | $n + 60);
    }
    $g = imagecreatetruecolor($w, $h);
    imagecopyresampled($g, $s, 0, 0, 0, 0, $w, $h, imagesx($s), imagesy($s));
    str_ends_with($file, '.png') ? imagepng($g, $file) : imagejpeg($g, $file, 92);
  `, file, String(width), String(height), String(seed)]);
  return file;
}

function tmpFile(name) {
  return path.join(fs.mkdtempSync(path.join(os.tmpdir(), 'pms-galerie-')), name);
}

async function enableGallery(page) {
  await page.goto('admin/module');
  const row = () => page.locator('tr', { hasText: 'Galerie' });
  if (await row().locator('input[value="Installieren"]').count()) {
    await submit(page, row().locator('input[value="Installieren"]'));
  }
  await submit(page, row().locator('input[value="Einschalten"]'));
  await expect(row()).toContainText('Eingeschaltet');
}

/** Creates an album in the backend and returns its id. */
async function createAlbum(page, title, date, intern = false) {
  await page.goto('admin/modul/galerie?new=yes');
  await page.fill('#title', title);
  await page.fill('#date', date);
  if (intern) {
    await page.check('input[name="intern"]');
  }
  await submit(page, 'input[name="album"]');
  await expect(page.locator('.galerie-upload')).toBeVisible();
  return Number(new URL(page.url()).searchParams.get('edit'));
}

async function upload(page, files) {
  await page.setInputFiles('.galerie-upload input[type=file]', files);
  await expect(page.locator('.galerie-progress li.ok')).toHaveCount(files.length, { timeout: 60000 });
  await page.waitForLoadState('load');
  await expect(page.locator('.galerie-admin-item')).toHaveCount(files.length, { timeout: 15000 });
}

/**
 * The mock template is not made for phones: no viewport meta tag and a
 * fixed table layout. Responsive templates such as the one of
 * maennerchor.net have the tag and turn table cells into blocks below
 * 600 px (the gallery must work inside that, so the rule is copied here).
 */
const PHONE_HEAD = '<meta name="viewport" content="width=device-width, initial-scale=1">'
  + '<style>@media (max-width: 600px) { table, tbody, tr, td { display: block; width: auto !important; } }</style>';

async function withViewportMeta(page) {
  await page.route(/index\.php/, async (route) => {
    const response = await route.fetch();
    const html = (await response.text()).replace('<head>', '<head>' + PHONE_HEAD);
    await route.fulfill({ response, body: html });
  });
}

test.beforeEach(async ({ page }) => {
  resetDatabase();
  await login(page, 'admin');
});

test.afterAll(() => {
  fs.rmSync(IMPORT_DIR, { recursive: true, force: true });
});

test('Hochgeladene Bilder werden auf höchstens 75 KB und 3 Megapixel verkleinert', async ({ page, request }) => {
  await enableGallery(page);
  const album = await createAlbum(page, 'Sommerfest', '2026-07-04');

  await upload(page, [makeImage(tmpFile('gross.jpg'), 4000, 3000, 1), makeImage(tmpFile('bild.png'), 1600, 1200, 2)]);
  await expectNoPhpError(page);

  expect(sql(`SELECT COUNT(*) FROM mod_galerie_picture WHERE album = ${album}`)).toBe('2');
  expect(Number(sql('SELECT MAX(bytes) FROM mod_galerie_picture'))).toBeLessThanOrEqual(76800);
  expect(Number(sql('SELECT MAX(width * height) FROM mod_galerie_picture'))).toBeLessThanOrEqual(3000000);
  expect(Number(sql('SELECT MAX(thumb_bytes) FROM mod_galerie_picture'))).toBeLessThanOrEqual(5120);
  expect(Number(sql('SELECT MAX(MAX(thumb_width, thumb_height)) FROM mod_galerie_picture'))).toBe(250);

  // Delivered as WebP through the endpoint, never from the webroot
  const id = sql('SELECT MIN(id) FROM mod_galerie_picture');
  const response = await request.get(`module.php?m=galerie&e=bild&id=${id}`);
  expect(response.status()).toBe(200);
  expect(response.headers()['content-type']).toBe('image/webp');
  expect(response.headers()['x-content-type-options']).toBe('nosniff');
  expect((await request.get(`module.php?m=galerie&e=bild&id=${id}&t=1`)).headers()['content-type']).toBe('image/webp');
});

test('Die Größe je Bild ist einstellbar; weniger Platz kostet Auflösung, nicht Qualität', async ({ page }) => {
  await enableGallery(page);
  await page.goto('admin/modul/galerie?tab=access');
  await expect(page.locator('#max_kb')).toHaveValue('75');
  await page.fill('#max_kb', '5');
  await submit(page, 'input[name="access_settings"]');
  await expect(page.locator('#max_kb')).toHaveValue('20'); // clamped to the minimum
  await page.fill('#max_kb', '30');
  await submit(page, 'input[name="access_settings"]');
  await expect(page.locator('#max_kb')).toHaveValue('30');

  const album = await createAlbum(page, 'Klein', '2026-11-01');
  await expect(page.locator('.galerie-drop small')).toContainText('höchstens 30 KB');
  await upload(page, [makeImage(tmpFile('gross.jpg'), 4000, 3000, 80)]);
  const [bytes, width] = sql(`SELECT bytes || ',' || width FROM mod_galerie_picture WHERE album = ${album}`).split(',').map(Number);
  expect(bytes).toBeLessThanOrEqual(30 * 1024);
  expect(width).toBeLessThan(2000);
  expect(Number(sql(`SELECT width FROM mod_galerie_picture WHERE album = ${album}`))).toBeGreaterThan(200);
});

test('Bildunterschrift, Titelbild, Reihenfolge und Löschen mit Rückfrage', async ({ page }) => {
  await enableGallery(page);
  const album = await createAlbum(page, 'Konzert', '2026-05-01');
  await upload(page, [makeImage(tmpFile('a.jpg'), 800, 600, 3), makeImage(tmpFile('b.jpg'), 800, 600, 4), makeImage(tmpFile('c.jpg'), 800, 600, 5)]);

  const [first, second] = sql(`SELECT group_concat(id) FROM (SELECT id FROM mod_galerie_picture WHERE album = ${album} ORDER BY sort, id)`).split(',');
  await page.fill(`input[name="caption[${second}]"]`, 'Der Chor auf der Bühne');
  await page.check(`input[name="cover"][value="${second}"]`);
  await submit(page, 'input[name="pictures"]');
  expect(sql(`SELECT caption FROM mod_galerie_picture WHERE id = ${second}`)).toBe('Der Chor auf der Bühne');
  expect(sql(`SELECT cover FROM mod_galerie_album WHERE id = ${album}`)).toBe(second);

  await submit(page, `button[name="move"][value="${second}:-1"]`);
  expect(sql(`SELECT id FROM mod_galerie_picture WHERE album = ${album} ORDER BY sort, id LIMIT 1`)).toBe(second);

  await page.check(`input[name="select[]"][value="${first}"]`);
  await submit(page, 'input[name="pictures_delete"]');
  await expect(page.locator('body')).toContainText('1 Bild aus „Konzert“ löschen?');
  expect(sql(`SELECT COUNT(*) FROM mod_galerie_picture WHERE album = ${album}`)).toBe('3');
  await submit(page, 'input[name="confirm_delete"]');
  expect(sql(`SELECT COUNT(*) FROM mod_galerie_picture WHERE album = ${album}`)).toBe('2');
});

test('Website: Alben nach Jahr, Album öffnet sich, Lightbox mit Wischen und Zurück-Taste', async ({ page }) => {
  await enableGallery(page);
  await createAlbum(page, 'Weihnachtsfeier', '2025-12-14');
  await upload(page, [makeImage(tmpFile('a.jpg'), 800, 600, 6), makeImage(tmpFile('b.jpg'), 800, 600, 7)]);
  const album = await createAlbum(page, 'Sommerfest', '2026-07-04');
  await upload(page, [makeImage(tmpFile('c.jpg'), 1200, 900, 8), makeImage(tmpFile('d.jpg'), 900, 1200, 9)]);
  exec(`UPDATE mod_galerie_picture SET caption = 'Am Grill' WHERE album = ${album}`);
  await createAlbum(page, 'Leeres Album', '2026-08-01');
  exec("UPDATE item SET content = '#galerie#' WHERE id = 2");

  await logout(page);
  await page.goto('index.php?item=2');
  await expect(page.locator('.galerie-years a')).toHaveText(['2026', '2025']);
  // One year per page, the newest first; the empty album stays hidden
  await expect(page.locator('.galerie-years a.is-active')).toHaveText('2026');
  await expect(page.locator('.galerie-card')).toHaveCount(1);
  await page.locator('.galerie-pager a', { hasText: '2025' }).click();
  await expect(page).toHaveURL(/jahr=2025/);
  await expect(page.locator('.galerie-card')).toHaveCount(1);
  await expect(page.locator('.galerie-card')).toContainText('Weihnachtsfeier');
  await page.locator('.galerie-years a', { hasText: '2026' }).click();
  await expect(page.locator('#galerie-2026 .galerie-card')).toContainText('Sommerfest');
  await expect(page.locator('#galerie-2026 .galerie-card')).toContainText('04.07.2026 · 2 Bilder');
  await expectNoPhpError(page);

  await page.locator('.galerie-card', { hasText: 'Sommerfest' }).click();
  await expect(page).toHaveURL(/album=2026_07_04_sommerfest/);
  await expect(page.locator('.galerie-title')).toHaveText('Sommerfest');
  await expect(page.locator('.galerie-grid a')).toHaveCount(2);

  await page.locator('.galerie-grid a').first().click();
  const lightbox = page.locator('.pswp');
  await expect(lightbox).toBeVisible();
  await expect(page.locator('.pswp__caption')).toHaveText('Am Grill');
  await expect(page.locator('.pswp__counter')).toHaveText('1 / 2');
  await expect(page.locator('html[data-galerie-lightbox=open]')).toHaveCount(1);
  await page.keyboard.press('ArrowRight');
  await expect(page.locator('.pswp__counter')).toHaveText('2 / 2');

  // Back button closes the lightbox, the album stays open
  await page.goBack();
  await expect(lightbox).toHaveCount(0);
  await expect(page).toHaveURL(/album=2026_07_04_sommerfest/);

  await page.locator('.galerie-grid a').first().click();
  await expect(page.locator('html[data-galerie-lightbox=open]')).toHaveCount(1);
  await page.keyboard.press('Escape');
  await expect(lightbox).toHaveCount(0);

  await page.locator('.galerie-back a').click();
  await expect(page.locator('.galerie-years a.is-active')).toHaveText('2026');
  await expect(page.locator('.galerie-card')).toHaveCount(1);
});

test('Handy: drei Spalten, Wischen blättert, nach unten wischen schließt', async ({ browser }) => {
  const admin = await browser.newPage();
  await login(admin, 'admin');
  await enableGallery(admin);
  await createAlbum(admin, 'Ausflug', '2026-06-01');
  await upload(admin, [1, 2, 3, 4].map((n) => makeImage(tmpFile(`p${n}.jpg`), 800, 600, 10 + n)));
  exec("UPDATE item SET content = '#galerie_2026_06_01_ausflug#' WHERE id = 2");
  await admin.close();

  const context = await browser.newContext({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true, deviceScaleFactor: 1 });
  const page = await context.newPage();
  await withViewportMeta(page);
  await page.goto('index.php?item=2');
  const tiles = page.locator('.galerie-grid a');
  await expect(tiles).toHaveCount(4);
  const boxes = await Promise.all([0, 1, 2, 3].map((i) => tiles.nth(i).boundingBox()));
  expect(Math.abs(boxes[0].y - boxes[2].y)).toBeLessThan(2); // three in a row
  expect(boxes[3].y).toBeGreaterThan(boxes[0].y + boxes[0].height - 2);
  expect(Math.abs(boxes[0].width - boxes[0].height)).toBeLessThan(2); // square tiles

  await tiles.nth(1).tap();
  await expect(page.locator('.pswp__counter')).toHaveText('2 / 4');
  await expect(page.locator('html[data-galerie-lightbox=open]')).toHaveCount(1);

  const swipe = async (fromX, fromY, toX, toY) => {
    const cdp = await context.newCDPSession(page);
    const points = (x, y) => [{ x, y, id: 1 }];
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: points(fromX, fromY) });
    for (let i = 1; i <= 8; i++) {
      await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: points(fromX + (toX - fromX) * i / 8, fromY + (toY - fromY) * i / 8) });
    }
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
  };

  await swipe(320, 420, 60, 420);
  await expect(page.locator('.pswp__counter')).toHaveText('3 / 4');
  await swipe(195, 300, 195, 700);
  await expect(page.locator('.pswp')).toHaveCount(0);
  await context.close();
});

test('Interne Alben sind ohne Zugang unsichtbar, der QR-Link schaltet sie frei', async ({ page, browser }) => {
  await enableGallery(page);
  await createAlbum(page, 'Öffentlich', '2026-01-10');
  await upload(page, [makeImage(tmpFile('o.jpg'), 800, 600, 20)]);
  const album = await createAlbum(page, 'Trauerfeier', '2026-02-10', true);
  await upload(page, [makeImage(tmpFile('i.jpg'), 800, 600, 21)]);
  exec("UPDATE item SET content = '#galerie# #galerie_2026_02_10_trauerfeier#' WHERE id = 2");
  const picture = sql(`SELECT id FROM mod_galerie_picture WHERE album = ${album}`);

  // Logged in: visible with a badge
  await page.goto('index.php?item=2');
  await expect(page.locator('.galerie-card')).toHaveCount(2);
  await expect(page.locator('.galerie-card', { hasText: 'Trauerfeier' }).locator('.galerie-badge')).toHaveText('intern');

  // Set a code; the backend shows link and QR code
  await page.goto('admin/modul/galerie?tab=access');
  await page.fill('#code', 'abc');
  await submit(page, 'button[name="access_code"][value="own"]');
  await expect(page.locator('body')).toContainText('Der Code braucht');
  await page.fill('#code', 'chor-2026');
  await submit(page, 'button[name="access_code"][value="own"]');
  await expect(page.locator('.galerie-code')).toHaveText('chor-2026');
  await expect(page.locator('.galerie-qr svg')).toBeVisible();
  const link = await page.locator('.galerie-access-card a').getAttribute('href');
  expect(link).toContain('module.php?m=galerie&e=zugang&code=chor-2026');

  // A visitor sees nothing of it
  const visitor = await browser.newContext();
  const guest = await visitor.newPage();
  await guest.goto('index.php?item=2');
  await expect(guest.locator('.galerie-card')).toHaveCount(1);
  await expect(guest.locator('body')).not.toContainText('Trauerfeier');
  expect((await guest.request.get(`module.php?m=galerie&e=bild&id=${picture}`)).status()).toBe(404);
  await guest.goto('index.php?item=2&album=2026_02_10_trauerfeier');
  await expect(guest.locator('body')).not.toContainText('Trauerfeier');

  // A link to the internal album asks for the code and opens the album afterwards
  const linked = await browser.newContext();
  const guestLink = await linked.newPage();
  await guestLink.goto('index.php?item=2&album=2026_02_10_trauerfeier');
  await expect(guestLink.locator('.galerie-locked')).toBeVisible();
  await expect(guestLink.locator('body')).not.toContainText('Trauerfeier');
  await guestLink.fill('.galerie-access input[name="code"]', 'chor-2026');
  await guestLink.locator('.galerie-access button[type=submit]').click();
  await expect(guestLink).toHaveURL(/album=2026_02_10_trauerfeier$/);
  await expect(guestLink.locator('.galerie-locked')).toHaveCount(0);
  await expect(guestLink.locator('body')).toContainText('Trauerfeier');
  await linked.close();

  // Wrong code: message; right code via the form opens it
  await guest.goto('index.php?item=2');
  await guest.locator('.galerie-access summary').click();
  await guest.fill('.galerie-access input[name="code"]', 'falsch');
  await guest.locator('.galerie-access button[type=submit]').click();
  await expect(guest.locator('.galerie-error')).toBeVisible();
  await guest.fill('.galerie-access input[name="code"]', ' CHOR-2026 ');
  await guest.locator('.galerie-access button[type=submit]').click();
  await expect(guest).not.toHaveURL(/zugang=/);
  await expect(guest.locator('.galerie-card')).toHaveCount(2);

  // QR link in a fresh browser: access, then the gallery page without the code
  const scanner = await browser.newContext();
  const phone = await scanner.newPage();
  await phone.goto(new URL(link).pathname + new URL(link).search);
  await expect(phone).toHaveURL(/index\.php\?item=2$/);
  await expect(phone.locator('.galerie-card')).toHaveCount(2);
  expect((await phone.request.get(`module.php?m=galerie&e=bild&id=${picture}`)).status()).toBe(200);

  // The browser keeps the access: if the cookie is gone, the next visit gets it back without scanning again
  expect(await phone.evaluate(() => window.localStorage.getItem('pms-galerie-zugang'))).toMatch(/^[0-9a-f]{64}$/);
  await scanner.clearCookies();
  const again = await scanner.newPage();
  await again.goto('index.php?item=2');
  await expect(again.locator('.galerie-card')).toHaveCount(2);
  await expect(again).not.toHaveURL(/zugang=/);
  expect((await again.request.get(`module.php?m=galerie&e=bild&id=${picture}`)).status()).toBe(200);

  // A new code ends every access granted so far, kept ones included
  await page.goto('admin/modul/galerie?tab=access');
  await submit(page, 'button[name="access_code"][value="generate"]');
  await phone.reload();
  await expect(phone.locator('.galerie-card')).toHaveCount(1);
  expect((await phone.request.get(`module.php?m=galerie&e=bild&id=${picture}`)).status()).toBe(404);
  await scanner.clearCookies();
  const stale = await scanner.newPage();
  await stale.goto('index.php?item=2');
  await expect(stale.locator('.galerie-card')).toHaveCount(1);
  await expect.poll(() => stale.evaluate(() => window.localStorage.getItem('pms-galerie-zugang'))).toBeNull();

  await visitor.close();
  await scanner.close();
});

test('Zu viele falsche Codes sperren die Adresse für eine Stunde', async ({ page, request }) => {
  await enableGallery(page);
  await page.goto('admin/modul/galerie?tab=access');
  await submit(page, 'button[name="access_code"][value="generate"]');
  const code = await page.locator('.galerie-code').textContent();
  await logout(page);

  for (let i = 0; i < 10; i++) {
    await request.post('module.php?m=galerie&e=zugang', { form: { code: 'falsch' }, maxRedirects: 0 });
  }
  const blocked = await request.post('module.php?m=galerie&e=zugang', { form: { code }, maxRedirects: 0 });
  expect(blocked.headers()['location']).toContain('zugang=fehler');
  expect(blocked.headers()['set-cookie'] || '').not.toContain('pms_galerie');
});

test('Die Schnittstellen verlangen Anmeldung und Token, Weiterleitungen bleiben auf der Seite', async ({ page, request }) => {
  await enableGallery(page);
  const album = await createAlbum(page, 'Test', '2026-03-01');
  const file = makeImage(tmpFile('x.jpg'), 400, 300, 30);
  const multipart = { album: String(album), bild: { name: 'x.jpg', mimeType: 'image/jpeg', buffer: fs.readFileSync(file) } };

  // Logged in (the page's cookies) but without token
  const noToken = await page.request.post('admin/modul/galerie/upload', { multipart });
  expect(noToken.status()).toBe(403);
  expect((await noToken.json()).error).toContain('Sicherheitstoken');

  // Not logged in at all
  const anonymous = await request.post('admin/modul/galerie/upload', { multipart });
  expect(anonymous.status()).toBe(401);

  expect((await request.get('admin/modul/galerie/gibtsnicht')).status()).toBe(401);
  expect((await page.request.get('admin/modul/galerie/gibtsnicht')).status()).toBe(404);
  expect((await request.get('module.php?m=galerie&e=gibtsnicht')).status()).toBe(404);
  expect((await request.get('module.php?m=termine&e=bild')).status()).toBe(404);

  // A non-image is refused by the server
  const token = await page.evaluate(() => window.PMS_TOKEN);
  const text = await page.request.post('admin/modul/galerie/upload', {
    multipart: { pms_token: token, album: String(album), bild: { name: 'x.jpg', mimeType: 'image/jpeg', buffer: Buffer.from('<?php echo 1;') } },
  });
  expect(text.status()).toBe(422);
  expect(sql('SELECT COUNT(*) FROM mod_galerie_picture')).toBe('0');

  // The access endpoint only redirects to paths on this site
  for (const target of ['//evil.example/x', 'https://evil.example/', '/\\evil.example']) {
    const response = await request.post('module.php?m=galerie&e=zugang', { form: { code: 'x', ziel: target }, maxRedirects: 0 });
    expect(response.headers()['location'], target).toMatch(/^\/[^/\\]/);
  }
});

test('Altbestand: Ordner der bisherigen Galerie werden übernommen, ein zweiter Lauf legt nichts doppelt an', async ({ page }) => {
  fs.rmSync(IMPORT_DIR, { recursive: true, force: true });
  const gero = path.join(IMPORT_DIR, '2013-11-02-Gero-70');
  const trauer = path.join(IMPORT_DIR, '2018-01-05-Trauerfeier-Martin');
  const sub = path.join(IMPORT_DIR, '2010-Chorreise', '2010-06-12-Wien');
  for (const dir of [gero, path.join(gero, 'thumb'), trauer, sub]) {
    fs.mkdirSync(dir, { recursive: true });
  }
  makeImage(path.join(gero, '01.jpg'), 800, 600, 40);
  makeImage(path.join(gero, '02.jpg'), 800, 600, 41);
  makeImage(path.join(gero, 'thumb', '01.jpg'), 160, 120, 42);
  fs.writeFileSync(path.join(gero, 'info'), 'Feier im &lt;Saal&gt;<br>mit Musik\n02.jpg');
  makeImage(path.join(trauer, 'IMG_1.JPG'), 640, 480, 43);
  makeImage(path.join(sub, 'a.jpg'), 640, 480, 44);
  fs.writeFileSync(path.join(sub, 'notiz.txt'), 'kein Bild');

  await enableGallery(page);
  await page.goto('admin/modul/galerie?tab=import&pfad=galerie-import-test');
  const rows = page.locator('table.data-table tbody tr');
  await expect(rows).toHaveCount(3);
  await expect(page.locator('.notice')).toContainText('3 Alben mit 4 Bildern');
  await expect(rows.filter({ hasText: 'Trauerfeier' }).locator('input[name^="intern"]')).toBeChecked();
  await expect(rows.filter({ hasText: 'Gero' }).locator('input[name^="intern"]')).not.toBeChecked();

  // All / none for both columns; "none" leaves nothing to import
  const checks = page.locator('[data-galerie-checks]');
  await expect(checks.locator('[data-check-count]')).toHaveText('3 Alben gewählt');
  await checks.locator('[data-check="import"][data-value="0"]').click();
  await expect(page.locator('input[name^="import"]:checked')).toHaveCount(0);
  await expect(checks.locator('[data-check-count]')).toHaveText('0 Alben gewählt');
  await submit(page, 'input[name="legacy_import"]');
  await expect(page.locator('body')).toContainText('Bitte mindestens ein Album markieren');
  expect(sql('SELECT COUNT(*) FROM mod_galerie_album')).toBe('0');
  await checks.locator('[data-check="intern"][data-value="1"]').click();
  await expect(page.locator('input[name^="intern"]:checked')).toHaveCount(3);
  await checks.locator('[data-check="intern"][data-value="0"]').click();
  await rows.filter({ hasText: 'Trauerfeier' }).locator('input[name^="intern"]').check();
  await checks.locator('[data-check="import"][data-value="1"]').click();
  await expect(page.locator('input[name^="import"]:checked')).toHaveCount(3);

  await submit(page, 'input[name="legacy_import"]');
  await expect(page.locator('body')).toContainText('3 Alben angelegt, 4 Bilder übernommen');
  await expectNoPhpError(page);

  expect(sql("SELECT title || '|' || date || '|' || intern FROM mod_galerie_album WHERE legacy_key = '2013-11-02-Gero-70'")).toBe('Gero 70|2013-11-02|0');
  expect(sql("SELECT description FROM mod_galerie_album WHERE legacy_key = '2013-11-02-Gero-70'")).toBe('Feier im <Saal>\nmit Musik');
  expect(sql("SELECT intern FROM mod_galerie_album WHERE title = 'Trauerfeier Martin'")).toBe('1');
  expect(sql("SELECT date FROM mod_galerie_album WHERE title = 'Wien'")).toBe('2010-06-12');
  expect(sql("SELECT p.legacy_key FROM mod_galerie_album a JOIN mod_galerie_picture p ON p.id = a.cover WHERE a.title = 'Gero 70'")).toBe('02.jpg');
  expect(Number(sql('SELECT MAX(bytes) FROM mod_galerie_picture'))).toBeLessThanOrEqual(76800);

  await expect(rows.filter({ hasText: 'Gero' })).toContainText('Fertig');
  await expect(page.locator('input[name="legacy_import"]')).toBeDisabled();

  // Paths outside the webroot are refused
  await page.goto('admin/modul/galerie?tab=import&pfad=../tests');
  await expect(page.locator('body')).toContainText('Ordner nicht gefunden');
});

/** Shares files like the phone's share menu: a navigation POST to /admin/teilen. */
async function shareFromPhone(page, files) {
  await page.goto('admin');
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
  await page.setInputFiles('#share-test input', files);
  await Promise.all([page.waitForURL(/geteiltes-bild\?geteilt=/), page.evaluate(() => document.getElementById('share-test').submit())]);
}

test('Teilen vom Handy: viele große Fotos landen verkleinert in einem neuen Album', async ({ page }) => {
  await enableGallery(page);
  const files = [makeImage(tmpFile('handy1.jpg'), 4000, 3000, 50), makeImage(tmpFile('handy2.jpg'), 3000, 4000, 51), makeImage(tmpFile('handy3.png'), 1600, 1200, 52)];
  await shareFromPhone(page, files);

  await expect(page.locator('[data-share-previews] figure')).toHaveCount(3);
  await expect(page.locator('[data-share-count]')).toHaveText('3 Bilder');
  await expect(page.locator('[data-share-missing]')).toBeHidden();
  await expectNoPhpError(page);

  const target = page.locator('[data-galerie-share]');
  await expect(target.locator('[data-new-album]')).toBeVisible();
  // Without a title the album is refused and nothing is lost
  await target.locator('[data-start]').click();
  await expect(target.locator('.galerie-progress li.error').first()).toContainText('Titel');
  await target.locator('[data-title]').fill('Vom Handy');
  await target.locator('[data-date]').fill('2026-09-12');
  await target.locator('[data-start]').click();
  await expect(target.locator('.galerie-progress li.ok')).toHaveCount(3, { timeout: 60000 });
  await expect(target.locator('a', { hasText: 'Zum Album' })).toBeVisible();

  expect(sql("SELECT COUNT(*) FROM mod_galerie_album WHERE title = 'Vom Handy' AND date = '2026-09-12'")).toBe('1');
  expect(sql("SELECT COUNT(*) FROM mod_galerie_picture p JOIN mod_galerie_album a ON a.id = p.album WHERE a.title = 'Vom Handy'")).toBe('3');
  expect(Number(sql('SELECT MAX(bytes) FROM mod_galerie_picture'))).toBeLessThanOrEqual(76800);

  await target.locator('a', { hasText: 'Zum Album' }).click();
  await expect(page.locator('.galerie-admin-item')).toHaveCount(3);

  // Taken over: the shared files are gone from the browser
  await page.goBack();
  await expect(page.locator('[data-share-missing]')).toBeVisible();
  await expect(page.locator('[data-galerie-share]')).toBeHidden();
});

test('Teilen vom Handy: in einen Inhalt einfügen läuft wie bisher über den Server', async ({ page }) => {
  await enableGallery(page);
  await shareFromPhone(page, [makeImage(tmpFile('inhalt.jpg'), 1200, 900, 60)]);
  await expect(page.locator('[data-share-previews] figure')).toHaveCount(1);
  await expect(page.locator('[data-share-missing]')).toBeHidden();

  await page.locator('[data-share-content]').click();
  await page.waitForURL(/geteiltes-bild$/);
  await expect(page.locator('.share-image-row')).toHaveCount(1);
  await expect(page.locator('.share-image-name')).toContainText('inhalt');
});

test('Backup: Modul-Daten immer, Galerie-Bilder nur mit Haken', async ({ page }) => {
  await enableGallery(page);
  await createAlbum(page, 'Sicherung', '2026-10-01');
  await upload(page, [makeImage(tmpFile('s.jpg'), 800, 600, 70)]);

  const root = '/var/db';
  const folders = () => fs.readdirSync(root).filter((name) => /^backup/.test(name))
    .flatMap((dir) => fs.readdirSync(path.join(root, dir)).filter((name) => !name.includes('.')).map((name) => path.join(root, dir, name)));
  const before = new Set(folders());
  const created = () => folders().filter((folder) => !before.has(folder));

  try {
    await page.goto('admin/sicherungen');
    const option = page.locator('input[name="with_files"]');
    await expect(option).not.toBeChecked();
    await expect(page.locator('.backup-files-option')).toContainText('Galerie-Bilder');

    await submit(page, 'input[name="backup"]');
    expect(created()).toHaveLength(1);
    const plain = created()[0];
    const dump = fs.readFileSync(path.join(plain, 'Database.sql'), 'utf8');
    expect(dump).toContain('INSERT INTO mod_galerie_album');
    expect(dump).toContain('INSERT INTO modules');
    expect(fs.existsSync(path.join(plain, 'files'))).toBe(false);

    await page.check('input[name="with_files"]');
    await submit(page, 'input[name="backup"]');
    const withFiles = created().find((folder) => folder !== plain);
    const album = sql("SELECT id FROM mod_galerie_album WHERE title = 'Sicherung'");
    const pictures = fs.readdirSync(path.join(withFiles, 'files', 'galerie', album));
    expect(pictures.filter((name) => name.endsWith('.webp'))).toHaveLength(1);
    expect(fs.readdirSync(path.join(withFiles, 'files', 'galerie', album, 'thumb'))).toHaveLength(1);
  } finally {
    for (const folder of created()) {
      fs.rmSync(folder, { recursive: true, force: true });
    }
  }
});

test('Highlights: Bilder werden im Browser bewertet, je Jahr ausgewählt und lassen sich übersteuern', async ({ page, browser }) => {
  test.setTimeout(180000);
  await enableGallery(page);
  const fest = await createAlbum(page, 'Sommerfest', '2026-07-04');
  await upload(page, [1, 2, 3, 4, 5].map((n) => makeImage(tmpFile(`f${n}.jpg`), 800, 600, 100 + n)));
  // "Personen gleich mit erkennen" (on by default) counts faces before each upload
  await expect.poll(() => sql('SELECT COUNT(*) FROM mod_galerie_picture WHERE faces = -1'), { timeout: 120000 }).toBe('0');
  await page.waitForLoadState('load');
  await expect(page.locator('[data-rate-status]')).toHaveText('Alle Bilder sind bewertet.', { timeout: 15000 });
  expect(Number(sql('SELECT MIN(score) FROM mod_galerie_picture'))).toBeGreaterThanOrEqual(0);
  await expect(page.locator('.galerie-rating').first()).toContainText('Punkte');
  await expect(page.locator('.galerie-rating', { hasText: 'Highlight' })).toHaveCount(5);

  const intern = await createAlbum(page, 'Interne Feier', '2026-09-01', true);
  await upload(page, [makeImage(tmpFile('i.jpg'), 800, 600, 120)]);
  await expect.poll(() => sql('SELECT COUNT(*) FROM mod_galerie_picture WHERE faces = -1'), { timeout: 120000 }).toBe('0');

  // A picture from before version 1.3 gets its pixels measured when rated
  exec(`UPDATE mod_galerie_picture SET sharpness = -1, score = -1, faces = -1 WHERE album = ${fest} AND id = (SELECT MIN(id) FROM mod_galerie_picture)`);
  await page.goto('admin/modul/galerie?tab=highlights');
  await expect(page.locator('[data-rate-status]')).toHaveText('1 Bilder noch ohne Bewertung.');
  await page.locator('[data-rate-start]').click();
  await expect.poll(() => sql('SELECT MIN(sharpness) FROM mod_galerie_picture'), { timeout: 120000 }).not.toBe('-1');
  // The page reloads by itself once done; navigating earlier gets interrupted
  await expect(page.locator('[data-rate-status]')).toHaveText('Alle Bilder sind bewertet.', { timeout: 15000 });

  // Filters: features, minimum score, the selection itself
  await page.goto('admin/modul/galerie?tab=highlights&jahr=2026&merkmal=ohne');
  await expect(page.locator('.galerie-admin-item')).toHaveCount(6);
  await page.goto('admin/modul/galerie?tab=highlights&jahr=2026&merkmal=offen');
  await expect(page.locator('body')).toContainText('Kein Bild passt zum Filter.');
  await page.goto('admin/modul/galerie?tab=highlights&jahr=2026&min=101');
  await expect(page.locator('body')).toContainText('Kein Bild passt zum Filter.');
  await page.goto('admin/modul/galerie?tab=highlights&jahr=2026&merkmal=auswahl');
  await expect(page.locator('.galerie-admin-item')).toHaveCount(6);

  // Website: a row of highlights above the albums; internal pictures only with access
  exec("UPDATE item SET content = '#galerie#' WHERE id = 2");
  const visitor = await browser.newPage();
  await visitor.goto('index.php?item=2');
  await expect(visitor.locator('#galerie-2026 .galerie-highlights a')).toHaveCount(5);
  await expect(visitor.locator('#galerie-2026 h3')).toHaveText(['Highlights 2026', 'Alben 2026']);
  await visitor.locator('#galerie-2026 .galerie-highlights a').first().click();
  await expect(visitor.locator('.pswp__caption')).toContainText('Sommerfest (04.07.2026)');
  await visitor.keyboard.press('Escape');

  // "Never" takes a picture out
  const never = sql(`SELECT MIN(id) FROM mod_galerie_picture WHERE album = ${fest}`);
  await page.goto(`admin/modul/galerie?edit=${fest}`);
  await page.selectOption(`select[name="highlight[${never}]"]`, '-1');
  await submit(page, 'input[name="pictures"]');
  await visitor.reload();
  await expect(visitor.locator('#galerie-2026 .galerie-highlights a')).toHaveCount(4);
  await expect(visitor.locator(`#galerie-2026 .galerie-highlights a[href$="id=${never}"]`)).toHaveCount(0);

  // Placeholder for the start page
  exec("UPDATE item SET content = '#galerie_highlights# #galerie_highlights_2025#' WHERE id = 2");
  await visitor.goto('index.php?item=2');
  await expect(visitor.locator('.galerie-highlights-title')).toHaveText('Highlights 2026');
  await expect(visitor.locator('.galerie-highlights a')).toHaveCount(4);
  expect(intern).toBeGreaterThan(0);
  await visitor.close();
});

test('Altbestand: ein großer Ordner läuft in Schritten mit sichtbarem Fortschritt durch', async ({ page }) => {
  test.setTimeout(240000);
  fs.rmSync(IMPORT_DIR, { recursive: true, force: true });
  const folder = path.join(IMPORT_DIR, '2012-07-21-Sommerfest');
  fs.mkdirSync(folder, { recursive: true });
  for (let n = 1; n <= 60; n++) {
    makeImage(path.join(folder, String(n).padStart(2, '0') + '.jpg'), 1600, 1200, 200 + n);
  }

  await enableGallery(page);
  await page.goto('admin/modul/galerie?tab=import&pfad=galerie-import-test');
  await submit(page, 'input[name="legacy_import"]');

  // At least one intermediate page with the progress
  await expect(page.locator('.galerie-import-progress progress')).toBeVisible();
  const firstValue = Number(await page.locator('.galerie-import-progress progress').getAttribute('value'));
  expect(firstValue).toBeGreaterThan(0);
  expect(firstValue).toBeLessThan(60);
  await expect(page.locator('.galerie-import-progress')).toContainText('von 60 Bildern übernommen');

  // It continues by itself until done
  await expect(page.locator('body')).toContainText('1 Alben angelegt, 60 Bilder übernommen', { timeout: 200000 });
  expect(sql('SELECT COUNT(*) FROM mod_galerie_picture')).toBe('60');
});

/** Names and first bytes of the entries of a ZIP file. */
function zipEntries(file) {
  return JSON.parse(execFileSync('php', ['-r', `
    $z = new ZipArchive(); $z->open($argv[1]); $out = [];
    for ($i = 0; $i < $z->numFiles; $i++) {
      $s = $z->statIndex($i); $data = $z->getFromIndex($i); $info = getimagesizefromstring($data);
      $out[] = ['name' => $s['name'], 'mime' => $info['mime'] ?? '', 'size' => strlen($data), 'stored' => $s['comp_method'] === 0];
    }
    echo json_encode($out);
  `, file], { encoding: 'utf8' }));
}

test('Album oder Auswahl als ZIP mit JPG-Dateien herunterladen', async ({ page, request }) => {
  await enableGallery(page);
  const album = await createAlbum(page, 'Konzert: Stadtkirche', '2026-05-01');
  await upload(page, [1, 2, 3].map((n) => makeImage(tmpFile(`z${n}.jpg`), 800, 600, 300 + n)));
  const ids = sql(`SELECT group_concat(id) FROM (SELECT id FROM mod_galerie_picture WHERE album = ${album} ORDER BY sort, id)`).split(',');
  exec(`UPDATE mod_galerie_picture SET caption = 'Der Chor / Altarraum' WHERE id = ${ids[0]}`);
  await page.reload();

  // Whole album
  const [whole] = await Promise.all([page.waitForEvent('download'), page.locator('a', { hasText: 'Album als ZIP' }).click()]);
  expect(whole.suggestedFilename()).toBe('Konzert Stadtkirche.zip');
  const entries = zipEntries(await whole.path());
  expect(entries.map((e) => e.name)).toEqual(['01 Der Chor Altarraum.jpg', '02.jpg', '03.jpg']);
  expect(entries.every((e) => e.mime === 'image/jpeg' && e.stored)).toBe(true);
  // High quality: larger than the stored WebP
  const webp = Number(sql(`SELECT bytes FROM mod_galerie_picture WHERE id = ${ids[1]}`));
  expect(entries[1].size).toBeGreaterThan(webp);

  // Ticked pictures only
  await page.check(`input[name="select[]"][value="${ids[0]}"]`);
  await page.check(`input[name="select[]"][value="${ids[2]}"]`);
  const [chosen] = await Promise.all([page.waitForEvent('download'), page.locator('button', { hasText: 'Markierte als ZIP' }).click()]);
  expect(chosen.suggestedFilename()).toBe('Konzert Stadtkirche-auswahl.zip');
  expect(zipEntries(await chosen.path()).map((e) => e.name)).toEqual(['01 Der Chor Altarraum.jpg', '02.jpg']);

  // Not for visitors
  expect((await request.get(`admin/modul/galerie/zip?album=${album}`)).status()).toBe(401);
});

test('Handy: wischbare Reihen machen eine Tabellen-Vorlage nicht breiter als den Bildschirm', async ({ browser }) => {
  test.setTimeout(180000);
  // Templates such as maennerchor.net keep the content in a table on phones;
  // the scroll rows (years, highlights) once widened that table to 713 px.
  const admin = await browser.newPage();
  await login(admin, 'admin');
  await enableGallery(admin);
  await createAlbum(admin, 'Konzert', '2026-05-01');
  await upload(admin, [1, 2, 3, 4, 5].map((n) => makeImage(tmpFile(`w${n}.jpg`), 1600, 1200, 400 + n)));
  for (const year of ['2025', '2024', '2023']) {
    await createAlbum(admin, 'Fest ' + year, year + '-06-01');
    await upload(admin, [makeImage(tmpFile(`y${year}.jpg`), 800, 600, Number(year))]);
  }
  exec("UPDATE item SET content = '<table class=\"content_table\"><tr><td>#galerie#</td></tr></table>' WHERE id = 2");
  await admin.close();

  const context = await browser.newContext({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });
  const page = await context.newPage();
  await page.route(/index\.php/, async (route) => {
    const response = await route.fetch();
    await route.fulfill({ response, body: (await response.text()).replace('<head>', '<head><meta name="viewport" content="width=device-width, initial-scale=1">') });
  });
  await page.goto('index.php?item=2');
  await expect(page.locator('.galerie-highlights a').first()).toBeVisible();
  const width = await page.evaluate(() => document.querySelector('table.content_table').getBoundingClientRect().width);
  const content = await page.evaluate(() => document.querySelector('table.content_table').parentElement.getBoundingClientRect().width);
  expect(width).toBeLessThanOrEqual(content + 1);
  await context.close();
});

test('Ohne Häkchen „Personen gleich mit erkennen“ wird erst später bewertet, die Wahl bleibt gespeichert', async ({ page }) => {
  test.setTimeout(180000);
  await enableGallery(page);
  const album = await createAlbum(page, 'Ohne Erkennung', '2026-03-03');
  await expect(page.locator('[data-detect]')).toBeChecked();
  await page.uncheck('[data-detect]');
  await upload(page, [makeImage(tmpFile('n1.jpg'), 800, 600, 500), makeImage(tmpFile('n2.jpg'), 800, 600, 501)]);
  expect(sql(`SELECT COUNT(*) FROM mod_galerie_picture WHERE album = ${album} AND faces = -1`)).toBe('2');
  // No automatic start any more: the button does it
  await expect(page.locator('[data-rate-status]')).toHaveText('2 Bilder noch ohne Bewertung.');
  await expect(page.locator('[data-detect]')).not.toBeChecked();
  await page.locator('[data-rate-start]').click();
  await expect.poll(() => sql(`SELECT COUNT(*) FROM mod_galerie_picture WHERE album = ${album} AND faces = -1`), { timeout: 120000 }).toBe('0');
});

test('Fehlende Vorschaubilder werden neu erzeugt, Einträge ohne Bilddatei nach Rückfrage gelöscht', async ({ page, request }) => {
  test.setTimeout(120000);
  await enableGallery(page);
  const album = await createAlbum(page, 'Reparatur', '2026-04-04');
  await upload(page, [1, 2, 3].map((n) => makeImage(tmpFile(`r${n}.jpg`), 800, 600, 600 + n)));
  const rows = sql(`SELECT group_concat(id || ':' || file || '.' || ext) FROM mod_galerie_picture WHERE album = ${album}`).split(',');
  const dir = path.join(REPO, 'tests', '.runtime', 'files', 'default', 'galerie', String(album));
  const [thumbId, thumbFile] = rows[0].split(':');
  const [goneId, goneFile] = rows[1].split(':');
  fs.rmSync(path.join(dir, 'thumb', thumbFile));
  // A thumbnail that is there but no picture (an empty or broken file)
  const [brokenId, brokenFile] = rows[2].split(':');
  fs.writeFileSync(path.join(dir, 'thumb', brokenFile), '');
  fs.rmSync(path.join(dir, goneFile));
  fs.rmSync(path.join(dir, 'thumb', goneFile));
  expect((await page.request.get(`module.php?m=galerie&e=bild&id=${thumbId}&t=1`)).status()).toBe(404);

  await page.goto('admin/modul/galerie');
  const notice = page.locator('.galerie-repair');
  await expect(notice).toContainText('2 Vorschaubilder fehlen oder sind kaputt, 1 Eintrag hat keine Bilddatei mehr');

  await submit(page, 'button[name="repair_thumbs"]');
  await expect(page.locator('body')).toContainText('2 Vorschaubilder neu erzeugt.');
  expect(fs.existsSync(path.join(dir, 'thumb', thumbFile))).toBe(true);
  expect(fs.statSync(path.join(dir, 'thumb', brokenFile)).size).toBeGreaterThan(100);
  expect(brokenId).not.toBe(thumbId);
  expect((await page.request.get(`module.php?m=galerie&e=bild&id=${thumbId}&t=1`)).headers()['content-type']).toBe('image/webp');

  await submit(page, 'button[name="repair_rows"]');
  await expect(page.locator('body')).toContainText('1 Eintrag ohne Bilddatei löschen?');
  expect(sql(`SELECT COUNT(*) FROM mod_galerie_picture WHERE id = ${goneId}`)).toBe('1');
  await submit(page, 'input[name="confirm_delete"]');
  await expect(page.locator('body')).toContainText('1 Eintrag ohne Bilddatei gelöscht.');
  expect(sql(`SELECT COUNT(*) FROM mod_galerie_picture WHERE album = ${album}`)).toBe('2');
  await expect(page.locator('.galerie-repair')).toHaveCount(0);
});

test('Fehlgeschlagene Gesichtserkennung lässt sich erneut anstoßen', async ({ page }) => {
  test.setTimeout(120000);
  await enableGallery(page);
  const album = await createAlbum(page, 'Erkennung Fehler', '2026-05-05');
  await page.uncheck('[data-detect]');
  await upload(page, [makeImage(tmpFile('f1.jpg'), 800, 600, 700), makeImage(tmpFile('f2.jpg'), 800, 600, 701)]);
  // As when the pictures could not be loaded at rating time (server error)
  exec(`UPDATE mod_galerie_picture SET faces = -2 WHERE album = ${album}`);

  await page.goto(`admin/modul/galerie?edit=${album}`);
  await expect(page.locator('.galerie-rate')).toContainText('Bei 2 Bildern schlug die Erkennung fehl.');
  await submit(page, 'button[name="rate_retry"]');
  await expect(page.locator('body')).toContainText('2 Bilder werden erneut bewertet.');
  await expect(page.locator('[data-rate-status]')).toHaveText('2 Bilder noch ohne Bewertung.');
  await expect(page.locator('button[name="rate_retry"]')).toHaveCount(0);
  expect(sql(`SELECT COUNT(*) FROM mod_galerie_picture WHERE album = ${album} AND faces = -1`)).toBe('2');
});
