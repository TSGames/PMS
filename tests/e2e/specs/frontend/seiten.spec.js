/**
 * Frontend: Startseite, Navigation, Kategorien und Inhalte.
 *
 * Das Frontend (index.php) ist nicht Teil des Backend-Refactorings. Diese
 * Tests halten fest, wie es sich heute verhält, damit ein späterer Umbau
 * abgesichert ist.
 */

const { test, expect } = require('@playwright/test');
const { expectNoPhpError, resetDatabase } = require('../../lib/admin');

test.beforeAll(() => {
  resetDatabase();
});

test('Die Startseite zeigt den Spezialinhalt "Startseite"', async ({ page }) => {
  await page.goto('index.php');

  await expect(page).toHaveTitle(/PMS Mock-Website/);
  await expect(page.locator('body')).toContainText('Willkommen');
  await expectNoPhpError(page);
});

test('Das Menü führt die sichtbaren Einträge', async ({ page }) => {
  await page.goto('index.php');
  const body = page.locator('body');

  for (const entry of ['Startseite', 'Aktuelles', 'Termine', 'Satzung', 'Gästebuch', 'Registrieren']) {
    await expect(body).toContainText(entry);
  }
  // "Intern" ist im Mock-Bestand unsichtbar geschaltet
  await expect(body).not.toContainText('Intern');
});

test('Eine Kategorie listet ihre Unterkategorien', async ({ page }) => {
  await page.goto('index.php?cat=1');

  await expect(page).toHaveTitle(/Aktuelles/);
  await expect(page.locator('body')).toContainText('Neuigkeiten');
  await expect(page.locator('body')).toContainText('Termine');
  await expectNoPhpError(page);
});

test('Eine Unterkategorie listet ihre Inhalte', async ({ page }) => {
  await page.goto('index.php?subcat=1');

  await expect(page).toHaveTitle(/Neuigkeiten/);
  await expect(page.locator('body')).toContainText('Sommerfest 2024');
  await expectNoPhpError(page);
});

test('Ein Inhalt zeigt Titel, Autor und Text', async ({ page }) => {
  await page.goto('index.php?item=2');

  await expect(page).toHaveTitle(/Sommerfest 2024/);
  const body = page.locator('body');
  await expect(body).toContainText('Geschrieben von redakteur');
  await expect(body).toContainText('Am 21. Juni feiern wir das Sommerfest.');
  await expectNoPhpError(page);
});

test('Ein Inhalt zeigt seine Kommentare', async ({ page }) => {
  await page.goto('index.php?item=2');

  await expect(page.locator('body')).toContainText('Freue mich');
  await expect(page.locator('body')).toContainText('Rückfrage');
});

test('Ein Inhalt zeigt seine Bewertung', async ({ page }) => {
  await page.goto('index.php?item=2');

  await expect(page.locator('body')).toContainText('Bewertungen');
});

test('Ein nicht verfügbarer Inhalt führt zur Fehlerseite', async ({ page }) => {
  await page.goto('index.php?item=9');

  await expect(page.locator('body')).toContainText('nicht verfügbar');
  await expectNoPhpError(page);
});

test('Ein unbekannter Inhalt führt zur Fehlerseite', async ({ page }) => {
  await page.goto('index.php?item=9999');

  await expect(page.locator('body')).toContainText('nicht verfügbar');
  await expectNoPhpError(page);
});

test('Die Brotkrume nennt den Weg zur Seite', async ({ page }) => {
  await page.goto('index.php?cat=1');

  await expect(page.locator('body')).toContainText('Sie sind hier: Home -> Aktuelles');
});

test('Sprechende Adressen führen zum selben Inhalt', async ({ page }) => {
  await page.goto('content/Satzung-7.html');

  await expect(page).toHaveTitle(/Satzung/);
  await expectNoPhpError(page);
});

test('Die Umfrage steht mit ihren Antworten in der Seitenleiste', async ({ page }) => {
  await page.goto('index.php');
  const body = page.locator('body');

  await expect(body).toContainText('Wie gefällt Ihnen die neue Website?');
  await expect(body).toContainText('Sehr gut');
  await expect(page.locator('input[name="answer"]').first()).toBeVisible();
});

test('Die Besucherzahlen stehen in der Seitenleiste', async ({ page }) => {
  await page.goto('index.php');

  await expect(page.locator('body')).toContainText('Besucher Gesamt');
  // Die Zahl steht nicht fest: Wer Testdaten ergänzt, soll nicht diesen
  // Test anfassen müssen.
  await expect(page.locator('body')).toContainText(/Anzahl Artikel: \d+/);
});

test('Die Sitemap listet Kategorien, Unterkategorien und Inhalte', async ({ page }) => {
  // Brach mit einem TypeError ab, weil mysqli_num_rows() ein SQLite-Ergebnis
  // bekam (BEFUNDE B18)
  await page.goto('action/sitemap.html');

  await expect(page).toHaveTitle(/Sitemap/);
  await expect(page.locator('body')).toContainText('Aktuelles');
  await expect(page.locator('body')).toContainText('Termine');
  await expectNoPhpError(page);
});

test('Eine Unterkategorie mit wenigen Inhalten wird vollständig gelistet', async ({ page }) => {
  // Derselbe Fehler traf jede Liste, die auf eine Seite passt (BEFUNDE B18)
  await page.goto('index.php?subcat=2');

  await expect(page).toHaveTitle(/Termine/);
  await expectNoPhpError(page);
});

test('Ein Inhalt mit [php]-Block wird ausgeführt', async ({ page }) => {
  // PMS lief früher auf MySQL. Gewachsene Installationen haben deshalb
  // Inhalte, deren [php]-Blöcke die mysqli_*-Funktionen rufen —
  // make_dynamic() führt sie per eval() aus. Diese Aufrufe stehen in der
  // Datenbank und sind in keiner Suche über den Quelltext zu finden.
  // Genau daran ist der Umbau einmal gescheitert (BEFUNDE B19).
  await page.goto('index.php?item=13');

  await expect(page.locator('body')).toContainText(/Der Verein hat \d+ Mitglieder/);
  await expect(page.locator('body')).toContainText(/Inhalte insgesamt: \d+/);
  await expect(page.locator('body')).not.toContainText('ParseError');
  await expectNoPhpError(page);
});

test('B34: Ein fehlerhafter [php]-Block legt nicht die ganze Seite lahm', async ({ page, request }) => {
  // Wie auf einer laufenden Website: Die Mitgliederliste rief members() auf,
  // nachdem die Variablen, die sie las, entfernt waren - count(null) wirft
  // unter PHP 8 einen TypeError, und den fing make_dynamic() nicht ab.
  require('child_process').execFileSync('php', ['-r', `
    $d = new SQLite3(getenv("PMS_MOCK_DB") ?: "/var/db/default.sqlite");
    $s = $d->prepare("UPDATE item SET content = :c WHERE id = 2");
    $s->bindValue(":c", "Davor [php]echo count(null);[/php] [php]undefinierte_funktion();[/php] Danach");
    $s->execute();
  `]);

  const antwort = await request.get('index.php?item=2');
  expect(antwort.status()).toBe(200);
  const html = await antwort.text();
  expect(html).toContain('Davor');
  expect(html).toContain('Danach');
  // Besucher sehen weder Fehlertext noch Pfade
  expect(html).not.toContain('TypeError');
  expect(html).not.toContain('functions_content.php');
  expect(html).not.toContain('php_block_error');

  // Redakteure sehen beim Bearbeiten auf der Seite, was schiefging
  await page.goto('index.php');
  await page.fill('input[name="name"]', 'redakteur');
  await page.fill('input[name="password"]', 'admin123');
  await page.click('input[name="user_login"]');
  await page.goto('index.php?item=2');
  await expect(page.locator('.php_block_error')).toHaveCount(2);
  await expect(page.locator('.php_block_error').first()).toContainText('TypeError');
  await expect(page.locator('body')).toContainText('Danach');
});
