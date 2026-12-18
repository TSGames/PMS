# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

PMS is a German-language PHP content management system (categories → subcategories → content items, users, comments, polls, menus, a template engine). It ships as a Docker image (`php:8.5-apache`). The codebase is mid-refactor: `src/backend/` (the admin area) has been rewritten with modern patterns; the frontend (`index.php` and the `functions_*.php` files it shares with the backend) is legacy procedural code not yet touched by that refactor. Know which world you're in before changing something — the rules below differ sharply between them.

## Who it is for

Clubs and associations (Vereine), run by volunteers, often from a phone: originally a men's choir. Keep that audience in mind - simple to operate (one container, SQLite, no third-party requests), forgiving (versions, confirmations, backups), mobile first. The optional modules carry what such clubs need beyond articles: schedule and rehearsal plans (`termine`), members with voice and choir (`mitglieder`), photo albums with internal access (`galerie`). The user-facing pitch lives in `README.md` (German, like the rest of the end-user docs in `docs/`).

## Commands

```bash
# PHP dependencies + static analysis + unit tests
composer install
vendor/bin/psalm                              # static analysis (errorLevel 5)
vendor/bin/phpunit                             # unit tests (src/backend/ only)
vendor/bin/phpunit tests/unit/SomeTest.php     # single test file
vendor/bin/phpunit --filter testMethodName     # single test method

# JS dependencies vendored locally (no CDN, ever — see "No CDN" below)
npm install
npm run vendor          # builds src/js/vendor/{editor,quill}.js + copies CSS

# Local mock system (SQLite DB, template, PHP dev server)
php tests/mock/setup.php               # (re)creates DB + mock data; --keep-db to preserve DB
php src/cron.php --force               # send the weekly report now (needs the mock DB)
tests/mock/server.sh start|stop|status|logs   # http://127.0.0.1:8099/admin

# End-to-end tests (Playwright, drives the mock server)
cd tests/e2e && npm install
npm test                                       # everything
npx playwright test --project=tests specs/items.spec.js   # single spec
npm run screenshots                            # regenerate tests/screenshots/
```

Full setup/architecture detail for tests lives in `tests/README.md` — read it before writing new tests. `src/backend/README.md` is the canonical architecture doc for the backend — read it before touching `src/backend/`.

## Architecture

### Two codebases in one repo

- **`src/backend/`** (namespace `Pms\Backend\*`) — the admin area, entry point `src/admin.php`. Fully refactored: one `Controller` per section, `Http\Router`/`Http\Routes` for dispatch, `View\Layout`/`View\Components`/`View\Form` for output. Every controller follows the same shape (process input → handle confirmations → render); see `src/backend/README.md` for the exact pattern, the CSRF/delete-confirmation/redirect rules, and how to add a new section.
- **`src/lib/`** (namespace `Pms\*`, no `Backend`) — shared between frontend and backend: `Support\` (Request, Auth, Csrf, Html, Listing, Errors, …) and `Data\` (Db, EventFeed). Dependency direction is one-way: `Pms\Backend\*` may use `Pms\Support`/`Pms\Data`, never the reverse.
- **`src/index.php`** + **`src/functions_*.php`** — the frontend (public site) and code shared with it. This is old-style procedural code with global state (`$pms_db_connection`, globals like `$cat`/`$subcat`/`$item`), not part of the backend refactor. `tests/e2e/specs/frontend/` pins its current behavior so future changes don't regress it silently — it is not a spec of how things *should* work.
- Both entry points (`admin.php`, `index.php`) define `PMS_BACKEND`/`PMS_FRONTEND` and then load `src/bootstrap.php`, which registers the Composer autoloader. Besides them only `rss.php` and `module.php` (public module endpoints) include it; nothing else may.

### Database is SQLite, not MySQL — despite the API

`pms_db_class` (in `functions_global.php`) wraps `SQLite3` behind a mysqli-shaped API (`$pms_db_connection`, `mysqli_fetch_object()`-style calls appear in stored content and legacy code). One `.sqlite` file per site under `/var/db`, schema in `src/.db_layout.sql`. Legacy code builds SQL with `make_sql($table, $exp, ...)` (string-concatenated WHERE clauses — callers are responsible for safety). New backend code goes through `Data\Db` instead, which binds parameters; never introduce new string-concatenated SQL.

### The graphical content editor: two engines, switchable per session

`src/functions_editor.php` + `Pms\Support\Editor` pick between **Quill** (default — small, touch-friendly) and **TinyMCE** (optional — has tables/media embedding Quill doesn't). The session key `editorengine` (`quill`|`tinymce`) is toggled via `?editorengine=`, independent of the on/off flag (`richeditor` session key, `?editor=0|1`). `get_editor()` dispatches to `get_quill()` or `get_tinymce()`. Anything that inserts content into "whichever editor is active" (image dialog, crop modal, xlsx import) must check `window.tinyMCE.activeEditor` first, then `window.PMS_ACTIVE_EDITOR` (Quill) — see `src/js/admin-image-dialog.js` for the pattern. Quill is only used for content it keeps intact; everything else gets TinyMCE regardless of the session (`Editor::needsTinymce()`, called via `requireTinymceFor()`): a whitelist of tags (p, br, strong/b, em/i, u, s, a, img, lists, h2/h3, blockquote, span), attributes and style properties (text-align, color, background-color), plus `[php]`/`[code]` blocks and HTML comments always forcing TinyMCE. Quill silently drops what it does not know on save - divs with placeholders, `[php]` blocks (it parses `$i<count(...)` as an element and loses everything after it), font sizes - and cuts tables apart; this destroyed the start page once. TinyMCE's `protect` option passes `[php]`/`[code]` through untouched. When extending Quill's toolbar, extend the whitelist too. Quill's init must wait for `DOMContentLoaded`: its script sits in `<head>`, but the textarea it attaches to is in the body (TinyMCE handles this internally; Quill doesn't).

### No CDN, ever

Everything the browser loads ships with the project — the backend must work with zero internet access. JS dependencies are pinned in the root `package.json`, built by esbuild from `build/*.js` into `src/js/vendor/*.js` (+ matching CSS under `src/css/`), and the **built output is committed to git** (so Docker builds don't need npm). TinyMCE is the one exception: it comes via Composer (`tinymce/tinymce`) and is copied into the webroot by the Dockerfile / symlinked by `tests/mock/setup.php` for local dev. When adding a JS dependency, add a `build/<name>.js` entry file, a `vendor:<name>` npm script, wire it into `npm run vendor`, and commit the built files.

### Schema changes reach running installs only through `init()`

There is no migration system. `entrypoint.sh` runs `init.php` → `pms_db_class::init()` on every container start; it creates the full schema from `.db_layout.sql` only for a brand-new DB. For an **existing** DB, a table added later must also be created with `CREATE TABLE IF NOT EXISTS` in the `else` branch of `init()` (see `item_views`, `push_subscriptions`, `weekly_reports`) — adding it to `.db_layout.sql` alone never reaches deployed sites.

### PWA, push and scheduled tasks

- Backend is an installable PWA: `manifest.php` (dynamic, respects subdirectory installs), `sw.js` (scope `/admin` — without trailing slash, otherwise the manifest's `start_url` isn't covered), `js/admin-pwa-install.js` (install banner). App icons live in `src/app-icons/`, **never `/icons/`**: Debian's Apache in `php:*-apache` aliases `/icons/` to its own directory, so files there 404 in production while working fine on the PHP dev server.
- Web Push (weekly report) uses `minishlink/web-push`: `Backend\Push\PushService` (VAPID keys generated once into `/var/db/vapid.json` — regenerating invalidates every subscription), `Http\PushEndpoint`, `js/admin-push.js`, push handlers in `sw.js`.
- The container has no cron: `entrypoint.sh` loops `php cron.php` every 15 minutes; `cron.php` decides itself whether something is due (`Report\WeeklyReport::isDue()`: Mondays from 08:00 Europe/Berlin, once per week). `php src/cron.php --force` sends last week's report immediately. On the CLI `SCRIPT_NAME` is a filesystem path, so don't build URLs with `Routes::path()` there.
- `item_views` logs every frontend content view (filled in `counter.php`); `visitors_counter` is only "who's online now" and gets pruned — don't use it for history.

### Modules: optional features fetched from git

`modules/<id>/` in this repo holds optional features (currently `mitglieder`, `termine`, `galerie`). They are **not** part of the image: the backend (`/admin/module`, super admins only) fetches them from the repo's `modules/` directory on GitHub via `Pms\Module\Installer` and stores them under `/var/db/modules` (outside the webroot, on the DB volume). `modules/index.json` lists every module with a SHA-256 per file; the installer refuses anything that does not match. **After every change to a module run `php build/modules-index.php` and commit the result** - `tests/unit/ModulesTest.php` fails otherwise. Bump `version` in `module.php` so installs see an update. Modules and core ship separately (git vs. Docker image), so a module can meet an older core: list the core classes/methods a module version needs under `requires` in its manifest (`Class::method` or `Class`); `Installer::install()` refuses that version on a core lacking them and keeps the old one. Galerie 1.5.2 called `Auth::mayUseModule()` on an older image and every page with internal albums died - fall back with `method_exists()` where possible.

- A module is `module.php` (manifest, see `Pms\Module\Manifest`), `schema.sql` (repeatable statements only, `{prefix}` placeholder, tables named `mod_<id>_…`), classes under `src/` in `Pms\Modules\<Id>\`, and browser files under `public/` (served by `src/module_asset.php`).
- Enabling is per site (table `modules`). An enabled module gets one backend controller at `/admin/modul/<id>` (action `mod_<id>`, extends the normal backend `Controller`) and its placeholders such as `#mitglieder#` (fixed) or `#probenplan_<group>#` (`placeholder_patterns`: prefix → method called with the suffix, `null` keeps the text), which `replace_dynamic()` fills via `Registry::replacePlaceholders()`.
- Placeholder output passes through `make_dynamic()` afterwards, so the registry encodes every `[`; module views must still HTML-escape everything themselves.
- Module rights: a moderator (type 1) with rows in `module_access` (`Module\Access`, only enabled modules count) gets into the backend as a "module user". `Auth::isLoggedIn()` stays administrator-only on purpose - core endpoints (images, crop, push ...) keep checking it; `Auth::hasBackendAccess()` admits module users to `Kernel::page()`/module endpoints, which then send them to their first module unless the action is their module or `share_landing`. `Controller::permissionError()` answers for module areas via `Auth::mayUseModule()`; use that (not `isLoggedIn()`) wherever a module checks "may maintain".
- Output without page frame goes through manifest `endpoints` (public, `src/module.php?m=<id>&e=<name>`, the endpoint checks access itself) or `admin_endpoints` (`/admin/modul/<id>/<name>`, `Http\Kernel::moduleEndpoint()` checks login, the module controller's permission and the CSRF token on POST, then exits so Slim cannot overwrite the status). A module's per-site files go to `Registry::filesDirectory($id)` (`/var/db/files/<db><prefix>/<id>`, `PMS_FILES_DIR` in tests), never into the webroot.
- `galerie` highlights: `Quality` measures sharpness/exposure/difference hash on the server; faces are counted in the backend browser by face-api (SSD MobileNet, vendored by `npm run vendor:faceapi` into `modules/galerie/public/`, weights decoded from `faces-model.json/.bin` because assets are served through `module_asset.php?f=`, not as a directory). `Highlights::select()` spreads picks over days (round robin per album date, near duplicates out, ties to unseen months). Module files may therefore be up to 8 MB and `.bin`/`.json` are servable assets.
- `galerie` internal access: the cookie `pms_galerie` is the HMAC token; the page also hands it to the browser (`data-galerie-keep`, localStorage `pms-galerie-zugang`) and `galerie.js` posts it back to the `zugang` endpoint when the cookie is gone (installed web app, cleaned-up browser), so members scan the QR code once. A new code makes every kept token invalid (the page then clears it; one attempt per tab, no loops).
- `galerie` stores pictures through `Pms\Support\ImageShrink` (re-encode always; 3 MP and a per-site byte limit, setting `max_kb`, default 75 KB; thumbnails 250 px aiming at 3 KB, max 5 KB). Its browser libraries (PhotoSwipe, qrcode-generator) are built by `npm run vendor:photoswipe` / `vendor:qrcode` straight into `modules/galerie/public/` - rerun `php build/modules-index.php` afterwards.
- `termine` reminders (off by default: setting `push_enabled` in `mod_termine_setting`, switched in the backend tab; off = no menu, endpoints answer 404, cron sends nothing): anonymous Web Push subscriptions (`mod_termine_push`: push address plus lead time in minutes per kind, optional groups, `page` to open; no member behind them), menu `#termine_erinnerung#` (also in `#termine#`, hidden until `termine-push.js` finds Push support), public endpoints `push` (JSON) and `sw` (the service worker, root scope, comes from `module.php` so no core file), sending from the manifest hook `cron` (`Registry::runCron()`, called by `cron.php`; `Reminders::run()` marks `mod_termine_push_sent` before sending). The server posts to the stored address, so only the push services' hosts are accepted (SSRF) and keys are validated with `PushService::validKeys()` (a malformed key makes the library throw for the whole batch; `PushService::sendToRows()` also drops such rows). Rate limit per keyed IP hash, one hour, never the raw address (galerie does the same).
- `mcp` is an MCP server for content (Streamable HTTP, JSON-RPC at `module.php?m=mcp&e=rpc`, `docs/MCP.md`). It stores through `Pms\Support\ItemWriter` (shared with `ItemController::save()`; the module lists it under `requires`). Tokens are SHA-256 hashed in `mod_mcp_token`, level 1 read / 2 write / 3 write with `[php]`/`[code]`; a token never exceeds its user (level 3 only for a super administrator, dropped when the user stops being an administrator). Every write keeps the old row as JSON in `mod_mcp_log.snapshot` (restore_item). Without level 3 an item that holds `[php]`/`[code]` before or after the change is refused: whoever can write `[php]` can run code on the server. The backend area is administrators only, not module users. Nothing deletes through it. A token can also carry the Design right (column `design`, added to old tables by `Tokens::migrate()` because schema.sql cannot ALTER; only with level >= 2): it may read/replace `html/css/js/txt` files directly in `/var/template` (`Design`, logged with the old content, atomic write, `template.html` keeps `#content`, `[php]` needs level 3).
- The source is fixed in code (`Installer::DEFAULT_SOURCE`) and only overridable through the environment (`PMS_MODULES_SOURCE`, `PMS_MODULES_DIR`); the mock server and Playwright point both at the working tree and `tests/.runtime/modules`. Never make the source configurable through a form.

### Routing

`.htaccess` rewrites `/admin(/.*)?` to `admin.php`; pretty URLs (`/content/...`, `/action/...`, `/rss/...`) rewrite to `index.php`/`rss.php` with query params. `tests/mock/router.php` reproduces these rules for the PHP dev server. Inside the backend, `Http\Routes::PATHS` maps a symbolic action name (e.g. `item`) to its path (`/admin/inhalte`); `Http\Kernel::CONTROLLERS` maps actions to controller classes.

### Field-level help text

`src/help/<area>/<field>.md` (first line = heading, rest = Markdown) backs the "?" tooltip next to config/form fields, wired via the `help` option on `Form::field()`. `Support\Help` resolves `config/<field>` automatically for the configurator; other areas pass the path explicitly. `tests/unit/HelpTest.php` cross-checks every `help` reference against the files on disk and asserts every configurator setting has one — a typo in a help path fails there, not silently in the browser. Misc reference material that isn't tied to a specific field (template placeholders, CSS classes, the `[php]`/`[code]` scripting reference) lives in `docs/REFERENZ.md` instead.

### Historical context worth knowing before "fixing" something

`tests/BEFUNDE.md` documents defects found and fixed during the backend refactor (e.g. B9: unauthenticated requests could mutate data; B4: delete-by-GET with no confirmation or token) — each is now covered by a regression test (`tests/e2e/specs/known-defects.spec.js`, `security.spec.js`). If something looks like a historical bug, check there first before re-fixing it or reverting the fix.
