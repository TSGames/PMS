/**
 * Modul KI-Zugang (MCP): Token, JSON-RPC-Endpunkt, Inhalte lesen und
 * bearbeiten, Sicherung und Wiederherstellung, Schutz der [php]-Blöcke.
 */

const { test, expect } = require('@playwright/test');
const { execFileSync } = require('child_process');
const fs = require('fs');
const { login, logout, resetDatabase, submit } = require('../lib/admin');

function sql(query) {
  return execFileSync('php', ['-r', `
    $d = new SQLite3(getenv("PMS_MOCK_DB") ?: "/var/db/default.sqlite");
    $r = $d->querySingle($argv[1]);
    echo $r === null ? "" : $r;
  `, query], { encoding: 'utf8' });
}

function dbExec(query) {
  execFileSync('php', ['-r', `
    $d = new SQLite3(getenv("PMS_MOCK_DB") ?: "/var/db/default.sqlite");
    $d->exec($argv[1]);
  `, query]);
}

async function enableModule(page) {
  await page.goto('admin/module');
  const row = () => page.locator('tr', { hasText: 'KI-Zugang' });
  if (await row().locator('input[value="Installieren"]').count()) {
    await submit(page, row().locator('input[value="Installieren"]'));
  }
  await submit(page, row().locator('input[value="Einschalten"]'));
  await expect(row()).toContainText('Eingeschaltet');
}

/** Creates a token in the backend and returns its secret. */
async function createToken(page, name, level, design = false) {
  await page.goto('admin/modul/mcp');
  await page.fill('#name', name);
  await page.selectOption('#level', String(level));
  if (design) {
    await page.check('input[name="design"]');
  }
  await submit(page, 'input[name="token_create"]');
  const text = await page.locator('code', { hasText: /^pms_[0-9a-f]{40}$/ }).first().innerText();
  const match = text.match(/pms_[0-9a-f]{40}/);
  expect(match, 'the token is shown once').not.toBeNull();
  return match[0];
}

let nextId = 1;

/** One JSON-RPC call; returns the parsed answer. */
async function rpc(request, token, method, params = {}) {
  const response = await request.post('module.php?m=mcp&e=rpc', {
    headers: token ? { Authorization: `Bearer ${token}` } : {},
    data: { jsonrpc: '2.0', id: nextId++, method, params },
  });
  return { status: response.status(), body: response.status() === 200 ? await response.json() : await response.text() };
}

/** A tool call; returns the parsed result text and the error flag. */
async function tool(request, token, name, args = {}) {
  const { status, body } = await rpc(request, token, 'tools/call', { name, arguments: args });
  expect(status).toBe(200);
  const text = body.result.content[0].text;
  let data = text;
  try { data = JSON.parse(text); } catch (e) { /* message */ }
  return { error: body.result.isError === true, data };
}

test.beforeEach(async ({ page }) => {
  resetDatabase();
  await login(page, 'admin');
  await enableModule(page);
});

test('Ohne gültiges Token bleibt die Schnittstelle zu', async ({ request }) => {
  expect((await rpc(request, '', 'ping')).status).toBe(401);
  expect((await rpc(request, 'pms_' + '0'.repeat(40), 'ping')).status).toBe(401);
  expect((await rpc(request, 'abc', 'ping')).status).toBe(401);
  expect((await request.get('module.php?m=mcp&e=rpc')).status()).toBe(405);
});

test('Lese-Token: Handshake, nur Lese-Werkzeuge, Struktur und Inhalte', async ({ page, request }) => {
  const token = await createToken(page, 'Lesen', 1);

  const init = await rpc(request, token, 'initialize', { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'test', version: '1' } });
  expect(init.body.result.protocolVersion).toBe('2025-06-18');
  expect(init.body.result.capabilities.tools).toBeDefined();

  const notification = await request.post('module.php?m=mcp&e=rpc', {
    headers: { Authorization: `Bearer ${token}` },
    data: { jsonrpc: '2.0', method: 'notifications/initialized' },
  });
  expect(notification.status()).toBe(202);

  const names = (await rpc(request, token, 'tools/list')).body.result.tools.map((t) => t.name);
  expect(names).toContain('get_item');
  expect(names).not.toContain('update_item');

  const refused = await tool(request, token, 'update_item', { id: 1, name: 'x' });
  expect(refused.error).toBe(true);
  expect(refused.data).toContain('nur lesen');

  const structure = await tool(request, token, 'list_structure');
  expect(structure.data.categories.length).toBeGreaterThan(0);

  const list = await tool(request, token, 'list_items', { limit: 5 });
  expect(list.data.items.length).toBeGreaterThan(0);
  const first = await tool(request, token, 'get_item', { id: list.data.items[0].id });
  expect(first.data.name).toBe(list.data.items[0].name);
  expect(['quill', 'tinymce']).toContain(first.data.editor);

  expect((await tool(request, token, 'get_item', { id: 999999 })).error).toBe(true);
  expect((await rpc(request, token, 'nope')).body.error.code).toBe(-32601);
});

test('Schreib-Token: anlegen bleibt unveröffentlicht, ändern sichert die alte Fassung, Wiederherstellen', async ({ page, request }) => {
  const token = await createToken(page, 'Schreiben', 2);
  const structure = (await tool(request, token, 'list_structure')).data.categories.find((c) => c.subcategories.length);
  const cat = structure.id;
  const subcat = structure.subcategories[0].id;

  // A subcategory of another category is refused
  const other = (await tool(request, token, 'list_structure')).data.categories.find((c) => c.id !== cat && c.subcategories.length);
  if (other) {
    expect((await tool(request, token, 'create_item', { name: 'Falsch', cat, subcat: other.subcategories[0].id })).error).toBe(true);
  }

  const created = await tool(request, token, 'create_item', {
    name: 'Per KI angelegt', cat, subcat, content: '<p>Erster Text</p>', available: true,
  });
  expect(created.error).toBe(false);
  const id = created.data.id;
  // available: true is ignored while creating
  expect(sql(`SELECT available FROM item WHERE id = ${id}`)).toBe('0');
  expect(sql(`SELECT user FROM item WHERE id = ${id}`)).toBe(sql("SELECT id FROM user WHERE name = 'admin'"));

  expect((await tool(request, token, 'publish_item', { id, published: true })).error).toBe(false);
  expect(sql(`SELECT available FROM item WHERE id = ${id}`)).toBe('1');
  const site = await request.get(`index.php?item=${id}`);
  expect(await site.text()).toContain('Erster Text');

  // Changing a published item: only the given fields, the old version is kept
  const changed = await tool(request, token, 'update_item', { id, content: '<p>Zweiter Text</p>', name: 'Neuer Titel' });
  expect(changed.data.changed.sort()).toEqual(['content', 'name']);
  expect(sql(`SELECT content FROM item WHERE id = ${id}`)).toBe('<p>Zweiter Text</p>');
  expect(sql(`SELECT description FROM item WHERE id = ${id}`)).toBe('');
  expect(await (await request.get(`index.php?item=${id}`)).text()).toContain('Zweiter Text');

  // Nothing to change: no log entry
  expect((await tool(request, token, 'update_item', { id, content: '<p>Zweiter Text</p>' })).data.changed).toEqual([]);

  const history = (await tool(request, token, 'item_history', { id })).data.history;
  const version = history.find((entry) => entry.tool === 'update_item' && entry.restorable);
  expect(version).toBeTruthy();

  const restored = await tool(request, token, 'restore_item', { version: version.version });
  expect(restored.error).toBe(false);
  expect(sql(`SELECT content FROM item WHERE id = ${id}`)).toBe('<p>Erster Text</p>');
  expect(sql(`SELECT name FROM item WHERE id = ${id}`)).toBe('Per KI angelegt');
  // The restore itself can be taken back
  expect(sql(`SELECT COUNT(*) FROM mod_mcp_log WHERE item = ${id} AND tool = 'restore_item' AND snapshot != ''`)).toBe('1');

  // Bad input
  expect((await tool(request, token, 'update_item', { id, name: '' })).error).toBe(true);
  expect((await tool(request, token, 'update_item', { id, link: 'javascript:alert(1)' })).error).toBe(true);
  expect((await tool(request, token, 'update_item', { id, available: 'ja' })).error).toBe(true);
  expect((await tool(request, token, 'update_item', { id, subcat: 999999 })).error).toBe(true);

  expect((await tool(request, token, 'publish_item', { id, published: false })).error).toBe(false);
  expect(sql(`SELECT available FROM item WHERE id = ${id}`)).toBe('0');
});

test('[php] und [code]: ohne Code-Recht gesperrt, mit Recht byte-genau gespeichert', async ({ page, request }) => {
  const write = await createToken(page, 'Schreiben', 2);
  const code = await createToken(page, 'Code', 3);
  const structure = (await tool(request, write, 'list_structure')).data.categories.find((c) => c.subcategories.length);
  const place = { cat: structure.id, subcat: structure.subcategories[0].id };

  const script = '<p>Zahl:</p>\n[php]\nfor ($i = 0; $i<count($a); $i++) { echo $i . "<b>"; }\n[/php]\n[code]<div>$x</div>[/code]';

  // Creating with code needs the code right
  const refused = await tool(request, write, 'create_item', { name: 'Mit Code', ...place, content: script });
  expect(refused.error).toBe(true);
  expect(refused.data).toContain('Schreiben mit Code');
  expect(sql("SELECT COUNT(*) FROM item WHERE name = 'Mit Code'")).toBe('0');

  const created = await tool(request, code, 'create_item', { name: 'Mit Code', ...place, content: script });
  expect(created.error).toBe(false);
  const id = created.data.id;
  // Stored exactly as sent, and read back exactly
  expect(sql(`SELECT content FROM item WHERE id = ${id}`)).toBe(script);
  const read = await tool(request, write, 'get_item', { id });
  expect(read.data.content).toBe(script);
  expect(read.data.has_code).toBe(true);
  expect(read.data.editor).toBe('tinymce');

  // An item that has code is closed to a plain write token, even for another field
  const blocked = await tool(request, write, 'update_item', { id, name: 'Umbenannt' });
  expect(blocked.error).toBe(true);
  expect(sql(`SELECT name FROM item WHERE id = ${id}`)).toBe('Mit Code');
  expect((await tool(request, write, 'publish_item', { id, published: true })).error).toBe(true);
  // ... and writing code into a plain item is refused as well
  const plain = (await tool(request, write, 'create_item', { name: 'Schlicht', ...place, content: '<p>x</p>' })).data.id;
  expect((await tool(request, write, 'update_item', { id: plain, content: '[PHP]echo 1;[/PHP]' })).error).toBe(true);
  expect(sql(`SELECT content FROM item WHERE id = ${plain}`)).toBe('<p>x</p>');

  // The code token may, and the old version is kept
  const edited = await tool(request, code, 'update_item', { id, content: script.replace('echo $i', 'echo $i + 1') });
  expect(edited.error).toBe(false);
  expect(sql(`SELECT content FROM item WHERE id = ${id}`)).toContain('$i + 1');
  const version = (await tool(request, code, 'item_history', { id })).data.history.find((e) => e.tool === 'update_item');
  expect(version.has_code).toBe(true);
  expect((await tool(request, write, 'restore_item', { version: version.version })).error).toBe(true);
  expect((await tool(request, code, 'restore_item', { version: version.version })).error).toBe(false);
  expect(sql(`SELECT content FROM item WHERE id = ${id}`)).toBe(script);

  // Refusals are logged
  expect(sql("SELECT COUNT(*) FROM mod_mcp_log WHERE ok = 0 AND code = 1")).not.toBe('0');
});

test('Bilder: hochladen wird neu kodiert und verkleinert, Titelbild und Einfügen', async ({ page, request }) => {
  const write = await createToken(page, 'Schreiben', 2);
  const read = await createToken(page, 'Lesen', 1);
  const code = await createToken(page, 'Code', 3);
  const structure = (await tool(request, write, 'list_structure')).data.categories.find((c) => c.subcategories.length);
  const place = { cat: structure.id, subcat: structure.subcategories[0].id };

  // A big picture with EXIF-like extras: only pixels may survive
  const big = execFileSync('php', ['-r', `
    $g = imagecreatetruecolor(3200, 2000);
    imagefill($g, 0, 0, imagecolorallocate($g, 200, 40, 40));
    ob_start(); imagepng($g); echo base64_encode(ob_get_clean());
  `], { encoding: 'utf8' });

  expect((await tool(request, read, 'upload_image', { filename: 'x.png', data: big })).error).toBe(true);
  expect((await tool(request, write, 'upload_image', { filename: 'x.png', data: 'kein base64!' })).error).toBe(true);
  const text = Buffer.from('<?php echo 1;').toString('base64');
  expect((await tool(request, write, 'upload_image', { filename: 'x.jpg', data: text })).error).toBe(true);

  const first = await tool(request, write, 'upload_image', { filename: 'Konzert Foto (1).PNG', data: big });
  expect(first.error).toBe(false);
  expect(first.data.name).toMatch(/^Konzert_Foto_1\.jpg$/);
  expect(first.data.width).toBe(1600);
  expect(first.data.height).toBe(1000);
  expect(first.data.html).toBe('<img src="images/uploads/Konzert_Foto_1.jpg" alt="">');
  const served = await request.get(first.data.path);
  expect(served.status()).toBe(200);
  expect(served.headers()['content-type']).toContain('image/jpeg');

  // The same name again never overwrites
  const second = await tool(request, write, 'upload_image', { filename: 'Konzert Foto (1).png', data: 'data:image/png;base64,' + big });
  expect(second.data.name).toBe('Konzert_Foto_1_1.jpg');

  const listed = await tool(request, read, 'list_images', { query: 'konzert' });
  expect(listed.data.images.map((i) => i.name).sort()).toEqual(['Konzert_Foto_1.jpg', 'Konzert_Foto_1_1.jpg']);

  const item = (await tool(request, write, 'create_item', { name: 'Mit Bild', ...place, content: '<p>Text</p>' })).data.id;
  expect((await tool(request, write, 'set_item_image', { id: item, image: '../config.php' })).error).toBe(true);
  expect((await tool(request, write, 'set_item_image', { id: item, image: 'gibt-es-nicht.jpg' })).error).toBe(true);
  expect((await tool(request, read, 'set_item_image', { id: item, image: first.data.name })).error).toBe(true);
  const set = await tool(request, write, 'set_item_image', { id: item, image: first.data.name });
  expect(set.error).toBe(false);
  expect(sql(`SELECT image FROM item WHERE id = ${item}`)).toBe('jpg');
  expect((await request.get(`images/item/${item}.jpg`)).status()).toBe(200);
  expect((await request.get(`images/item/${item}_large.jpg`)).status()).toBe(200);

  // Pictures go into the text as plain HTML
  expect((await tool(request, write, 'update_item', { id: item, content: first.data.html })).error).toBe(false);

  // An item with code is closed to a plain write token here as well
  const scripted = (await tool(request, code, 'create_item', { name: 'Skript', ...place, content: '[php]echo 1;[/php]' })).data.id;
  expect((await tool(request, write, 'set_item_image', { id: scripted, image: first.data.name })).error).toBe(true);
  expect((await tool(request, code, 'set_item_image', { id: scripted, image: first.data.name })).error).toBe(false);
});

test('Bilder als Datei per HTTP hochladen (curl)', async ({ page, request }) => {
  const write = await createToken(page, 'Schreiben', 2);
  const read = await createToken(page, 'Lesen', 1);
  const png = Buffer.from(execFileSync('php', ['-r', `
    $g = imagecreatetruecolor(2400, 1200);
    imagefill($g, 0, 0, imagecolorallocate($g, 20, 80, 200));
    ob_start(); imagepng($g); echo base64_encode(ob_get_clean());
  `], { encoding: 'utf8' }), 'base64');
  const url = 'module.php?m=mcp&e=upload';
  const send = (token, buffer, name = 'Chor Foto.png', fields = {}) => request.post(url, {
    headers: token ? { Authorization: `Bearer ${token}` } : {},
    multipart: { image: { name, mimeType: 'image/png', buffer }, ...fields },
  });

  expect((await request.get(url)).status()).toBe(405);
  expect((await send('', png)).status()).toBe(401);
  expect((await send(read, png)).status()).toBe(403);
  expect((await send(write, Buffer.from('<?php echo 1;'), 'x.jpg')).status()).toBe(422);
  expect((await request.post(url, { headers: { Authorization: `Bearer ${write}` }, multipart: { other: 'x' } })).status()).toBe(400);

  const ok = await send(write, png);
  expect(ok.status()).toBe(200);
  const body = await ok.json();
  expect(body.name).toBe('Chor_Foto.jpg');
  expect(body.width).toBe(1600);
  expect(body.html).toBe('<img src="images/uploads/Chor_Foto.jpg" alt="">');
  expect((await request.get(body.path)).headers()['content-type']).toContain('image/jpeg');

  // A name given as form field wins, and nothing is overwritten
  const named = await (await send(write, png, 'egal.png', { filename: 'Chor Foto.png' })).json();
  expect(named.name).toBe('Chor_Foto_1.jpg');
  expect(sql("SELECT COUNT(*) FROM mod_mcp_log WHERE tool = 'upload_image'")).toBe('2');
});

test('Template und Stylesheet: nur mit Design, gesichert, #content bleibt, Code nur mit Code-Recht', async ({ page, request }) => {
  const plain = await createToken(page, 'Schreiben', 2);
  const design = await createToken(page, 'Design', 2, true);
  const both = await createToken(page, 'Beides', 3, true);
  const dir = '/var/template/';
  const originalCss = fs.readFileSync(dir + 'style.css', 'utf8');
  const originalTemplate = fs.readFileSync(dir + 'template.html', 'utf8');

  try {
    // Without the Design right the tools do not even show up
    const names = (await rpc(request, plain, 'tools/list')).body.result.tools.map((t) => t.name);
    expect(names).toContain('get_template_file');
    expect(names).not.toContain('update_template_file');
    const refused = await tool(request, plain, 'update_template_file', { name: 'style.css', content: 'x' });
    expect(refused.error).toBe(true);
    expect(refused.data).toContain('Design');
    expect(fs.readFileSync(dir + 'style.css', 'utf8')).toBe(originalCss);

    // Reading
    const files = (await tool(request, plain, 'list_template_files')).data.files;
    expect(files.find((f) => f.name === 'style.css').editable).toBe(true);
    expect((await tool(request, plain, 'get_template_file', { name: 'style.css' })).data.content).toBe(originalCss);
    for (const bad of ['../config.php', 'sub/style.css', '.htaccess', 'x.php', '']) {
      expect((await tool(request, plain, 'get_template_file', { name: bad })).error, bad).toBe(true);
    }

    // Changing: replaced, served, old version kept
    const css = originalCss + '\n/* mcp-test */\n';
    const changed = await tool(request, design, 'update_template_file', { name: 'style.css', content: css });
    expect(changed.error).toBe(false);
    expect(fs.readFileSync(dir + 'style.css', 'utf8')).toBe(css);
    expect(await (await request.get('template_files/style.css')).text()).toContain('mcp-test');
    expect(fs.readdirSync(dir).filter((f) => f.startsWith('.style.css.'))).toEqual([]);

    const history = (await tool(request, design, 'template_history', { name: 'style.css' })).data.history;
    expect(history[0].restorable).toBe(true);
    expect((await tool(request, plain, 'restore_template_file', { version: history[0].version })).error).toBe(true);
    expect((await tool(request, design, 'restore_template_file', { version: history[0].version })).error).toBe(false);
    expect(fs.readFileSync(dir + 'style.css', 'utf8')).toBe(originalCss);

    // The template keeps its content placeholder
    const broken = await tool(request, design, 'update_template_file', { name: 'template.html', content: '<html><body>leer</body></html>' });
    expect(broken.error).toBe(true);
    expect(fs.readFileSync(dir + 'template.html', 'utf8')).toBe(originalTemplate);

    // Code in a file needs the code right as well (a .txt is never run)
    const withCode = '[php]echo 1;[/php]';
    expect((await tool(request, design, 'update_template_file', { name: 'mcp-test.txt', content: withCode })).error).toBe(true);
    expect(fs.existsSync(dir + 'mcp-test.txt')).toBe(false);
    expect((await tool(request, both, 'update_template_file', { name: 'mcp-test.txt', content: withCode })).error).toBe(false);
    expect(fs.readFileSync(dir + 'mcp-test.txt', 'utf8')).toBe(withCode);
    // A file created by a change has no earlier state to go back to
    const created = (await tool(request, both, 'template_history', { name: 'mcp-test.txt' })).data.history[0];
    expect((await tool(request, both, 'restore_template_file', { version: created.version })).error).toBe(true);
    expect((await tool(request, design, 'update_template_file', { name: 'mcp-test.txt', content: 'harmlos' })).error).toBe(true);
  } finally {
    fs.writeFileSync(dir + 'style.css', originalCss);
    fs.writeFileSync(dir + 'template.html', originalTemplate);
    fs.rmSync(dir + 'mcp-test.txt', { force: true });
  }
});

test('Gesperrte Tokens, abgestufte Rechte und das Backend', async ({ page, request, browser }) => {
  const token = await createToken(page, 'Laptop', 2);
  expect((await rpc(request, token, 'ping')).status).toBe(200);
  expect(sql("SELECT hash FROM mod_mcp_token LIMIT 1")).not.toContain('pms_');
  expect(sql("SELECT COUNT(*) FROM mod_mcp_token WHERE hash = '" + token + "'")).toBe('0');

  await expect(page.locator('body')).toContainText('Laptop');
  page.once('dialog', (dialog) => dialog.accept());
  await submit(page, 'button[name="token_revoke"]');
  expect((await rpc(request, token, 'ping')).status).toBe(401);

  // A token whose user is no longer an administrator stops working
  const second = await createToken(page, 'Zweites', 2);
  expect((await rpc(request, second, 'ping')).status).toBe(200);
  dbExec("UPDATE user SET typ = 1 WHERE name = 'admin'");
  expect((await rpc(request, second, 'ping')).status).toBe(401);
  dbExec("UPDATE user SET typ = 3 WHERE name = 'admin'");

  // Only a super administrator may hand out the code level
  await logout(page);
  await login(page, 'redakteur');
  await page.goto('admin/modul/mcp');
  await expect(page.locator('#level option[value="3"]')).toHaveCount(0);
  await expect(page.locator('body')).not.toContainText('Fatal error');
});
