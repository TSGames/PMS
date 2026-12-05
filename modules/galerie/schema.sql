-- Gallery module. Only statements that are safe to repeat: this file runs
-- on every activation and after every update.

-- slug names the album in addresses (?album=<slug>) and in the placeholder
-- #galerie_<slug>#, so it only holds a-z, 0-9 and "_". date is an ISO date
-- or empty. intern = 1: only visible with the access code or when logged
-- in. cover = picture id, 0 = the first picture. legacy_key: folder name of
-- the former gallery, keeps a second import from creating duplicates.
CREATE TABLE IF NOT EXISTS {prefix}mod_galerie_album (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  slug TEXT NOT NULL UNIQUE,
  title TEXT NOT NULL,
  date TEXT NOT NULL DEFAULT '',
  description TEXT NOT NULL DEFAULT '',
  intern INTEGER NOT NULL DEFAULT 0,
  cover INTEGER NOT NULL DEFAULT 0,
  created INTEGER NOT NULL DEFAULT 0,
  legacy_key TEXT NOT NULL DEFAULT ''
);

CREATE INDEX IF NOT EXISTS {prefix}idx_mod_galerie_album_date ON {prefix}mod_galerie_album(date);

-- file: random name of the stored picture (without extension) below the
-- module's files directory: <album>/<file>.<ext> and <album>/thumb/<file>.<ext>.
-- color: average colour, shown while the thumbnail loads.
CREATE TABLE IF NOT EXISTS {prefix}mod_galerie_picture (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  album INTEGER NOT NULL,
  file TEXT NOT NULL,
  ext TEXT NOT NULL DEFAULT 'webp',
  width INTEGER NOT NULL DEFAULT 0,
  height INTEGER NOT NULL DEFAULT 0,
  bytes INTEGER NOT NULL DEFAULT 0,
  thumb_width INTEGER NOT NULL DEFAULT 0,
  thumb_height INTEGER NOT NULL DEFAULT 0,
  thumb_bytes INTEGER NOT NULL DEFAULT 0,
  color TEXT NOT NULL DEFAULT '',
  caption TEXT NOT NULL DEFAULT '',
  sort INTEGER NOT NULL DEFAULT 0,
  created INTEGER NOT NULL DEFAULT 0,
  legacy_key TEXT NOT NULL DEFAULT ''
);

CREATE INDEX IF NOT EXISTS {prefix}idx_mod_galerie_picture_album ON {prefix}mod_galerie_picture(album, sort, id);

-- code_hash (password_hash of the access code), secret (key of the access
-- cookie, replaced when the code changes), quota_mb, page (item id of the
-- page showing #galerie#)
CREATE TABLE IF NOT EXISTS {prefix}mod_galerie_setting (
  name TEXT PRIMARY KEY,
  value TEXT NOT NULL DEFAULT ''
);

-- Failed access code entries, for the limit per address and hour
CREATE TABLE IF NOT EXISTS {prefix}mod_galerie_attempt (
  ip TEXT NOT NULL,
  time INTEGER NOT NULL
);

-- 1.3: quality of each picture for the highlights (see Quality, Highlights).
-- -1 = not measured yet. sharpness: variance of the Laplacian at 400 px
-- width; brightness: mean 0-255; clipped: per mille of pixels almost black
-- or white; hash: 64-bit difference hash as 0/1 text (near duplicates);
-- faces: counted in the browser, -1 open, -2 failed; score 0-100;
-- highlight: 0 automatic, 1 always, -1 never.
ALTER TABLE {prefix}mod_galerie_picture ADD COLUMN sharpness INTEGER NOT NULL DEFAULT -1;
ALTER TABLE {prefix}mod_galerie_picture ADD COLUMN brightness INTEGER NOT NULL DEFAULT -1;
ALTER TABLE {prefix}mod_galerie_picture ADD COLUMN clipped INTEGER NOT NULL DEFAULT -1;
ALTER TABLE {prefix}mod_galerie_picture ADD COLUMN hash TEXT NOT NULL DEFAULT '';
ALTER TABLE {prefix}mod_galerie_picture ADD COLUMN faces INTEGER NOT NULL DEFAULT -1;
ALTER TABLE {prefix}mod_galerie_picture ADD COLUMN score INTEGER NOT NULL DEFAULT -1;
ALTER TABLE {prefix}mod_galerie_picture ADD COLUMN highlight INTEGER NOT NULL DEFAULT 0;
