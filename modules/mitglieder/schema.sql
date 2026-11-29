-- Members module. Only statements that are safe to repeat: this file runs
-- on every activation and after every update.

CREATE TABLE IF NOT EXISTS {prefix}mod_mitglieder_member (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  lastname TEXT NOT NULL DEFAULT '',
  firstname TEXT NOT NULL DEFAULT '',
  birthday TEXT NOT NULL DEFAULT '',
  wedding TEXT NOT NULL DEFAULT '',
  joined INTEGER NOT NULL DEFAULT 0,
  voice INTEGER NOT NULL DEFAULT 0,
  choir INTEGER NOT NULL DEFAULT 0,
  image TEXT NOT NULL DEFAULT '',
  visible INTEGER NOT NULL DEFAULT 1,
  legacy_key TEXT NOT NULL DEFAULT ''
);

-- Selectable values: grp is 'voice' or 'choir'
CREATE TABLE IF NOT EXISTS {prefix}mod_mitglieder_option (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  grp TEXT NOT NULL,
  label TEXT NOT NULL,
  color TEXT NOT NULL DEFAULT '',
  sort INTEGER NOT NULL DEFAULT 1000
);

-- Default voices, only while the table is still empty
INSERT INTO {prefix}mod_mitglieder_option (grp, label, sort)
SELECT * FROM (VALUES ('voice', '1. Tenor', 10), ('voice', '2. Tenor', 20), ('voice', '1. Bass', 30), ('voice', '2. Bass', 40))
WHERE NOT EXISTS (SELECT 1 FROM {prefix}mod_mitglieder_option);
