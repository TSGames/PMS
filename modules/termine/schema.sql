-- Schedule module. Only statements that are safe to repeat: this file runs
-- on every activation and after every update.

-- typ is 'probe' or 'veranstaltung'; datum is an ISO date, uhrzeit HH:MM or
-- empty. titel is only set for events. The columns chor and bergfreunde
-- belong to version 1.0 and are migrated to groups below; new code writes 0.
CREATE TABLE IF NOT EXISTS {prefix}mod_termine_event (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  typ TEXT NOT NULL DEFAULT 'probe',
  datum TEXT NOT NULL,
  uhrzeit TEXT NOT NULL DEFAULT '',
  ort TEXT NOT NULL DEFAULT '',
  titel TEXT NOT NULL DEFAULT '',
  chor INTEGER NOT NULL DEFAULT 0,
  bergfreunde INTEGER NOT NULL DEFAULT 0
);

CREATE INDEX IF NOT EXISTS {prefix}idx_mod_termine_event_datum ON {prefix}mod_termine_event(datum, uhrzeit);

-- Groups (choirs, ensembles) an entry can concern. slug names the
-- placeholders #termine_<slug># and #probenplan_<slug>#. events_from: a
-- group without an upcoming event of its own shows that group's next event.
CREATE TABLE IF NOT EXISTS {prefix}mod_termine_group (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  name TEXT NOT NULL,
  slug TEXT NOT NULL UNIQUE,
  color TEXT NOT NULL DEFAULT '',
  sort INTEGER NOT NULL DEFAULT 1000,
  events_from INTEGER NOT NULL DEFAULT 0,
  probe_uhrzeit TEXT NOT NULL DEFAULT ''
);

-- 1.3: default time for the group's rehearsals, used when an entry has none
ALTER TABLE {prefix}mod_termine_group ADD COLUMN probe_uhrzeit TEXT NOT NULL DEFAULT '';

CREATE TABLE IF NOT EXISTS {prefix}mod_termine_event_group (
  event INTEGER NOT NULL,
  grp INTEGER NOT NULL,
  PRIMARY KEY (event, grp)
);

-- Places offered in the form; color highlights the place on the website
CREATE TABLE IF NOT EXISTS {prefix}mod_termine_place (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  name TEXT NOT NULL UNIQUE,
  color TEXT NOT NULL DEFAULT ''
);

-- Migration from 1.0: the fixed flags become the groups "chor" and "bergfreunde"
INSERT INTO {prefix}mod_termine_group (name, slug, color, sort)
SELECT 'Chorgemeinschaft', 'chor', '#1e8449', 10
WHERE EXISTS (SELECT 1 FROM {prefix}mod_termine_event WHERE chor = 1)
  AND NOT EXISTS (SELECT 1 FROM {prefix}mod_termine_group WHERE slug = 'chor');

INSERT INTO {prefix}mod_termine_group (name, slug, color, sort)
SELECT 'Bergfreunde', 'bergfreunde', '#af601a', 20
WHERE EXISTS (SELECT 1 FROM {prefix}mod_termine_event WHERE bergfreunde = 1)
  AND NOT EXISTS (SELECT 1 FROM {prefix}mod_termine_group WHERE slug = 'bergfreunde');

INSERT OR IGNORE INTO {prefix}mod_termine_event_group (event, grp)
SELECT e.id, g.id FROM {prefix}mod_termine_event e JOIN {prefix}mod_termine_group g ON g.slug = 'chor' WHERE e.chor = 1;

INSERT OR IGNORE INTO {prefix}mod_termine_event_group (event, grp)
SELECT e.id, g.id FROM {prefix}mod_termine_event e JOIN {prefix}mod_termine_group g ON g.slug = 'bergfreunde' WHERE e.bergfreunde = 1;

UPDATE {prefix}mod_termine_event SET chor = 0, bergfreunde = 0 WHERE chor != 0 OR bergfreunde != 0;

-- 1.9: reminders by Web Push. Subscriptions are anonymous (no member, no
-- login): the push address of a browser plus what it wants. probe_lead and
-- veranstaltung_lead are the minutes before the start (0 = no reminder for
-- that kind), grp_ids the chosen groups as "1,3" (empty = all). page is the
-- site path the notification opens; changed starts the clock for new
-- settings, so a change never fires reminders that were due before it.
CREATE TABLE IF NOT EXISTS {prefix}mod_termine_push (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  endpoint TEXT NOT NULL UNIQUE,
  p256dh TEXT NOT NULL,
  auth TEXT NOT NULL,
  probe_lead INTEGER NOT NULL DEFAULT 0,
  veranstaltung_lead INTEGER NOT NULL DEFAULT 0,
  grp_ids TEXT NOT NULL DEFAULT '',
  page TEXT NOT NULL DEFAULT '/',
  created INTEGER NOT NULL DEFAULT 0,
  changed INTEGER NOT NULL DEFAULT 0
);

-- Which reminder went to which subscription; stamp is "date time" of the
-- entry, so a rescheduled entry is reminded again
CREATE TABLE IF NOT EXISTS {prefix}mod_termine_push_sent (
  sub INTEGER NOT NULL,
  event INTEGER NOT NULL,
  lead INTEGER NOT NULL,
  stamp TEXT NOT NULL,
  PRIMARY KEY (sub, event, lead, stamp)
);

-- Requests per hour against abuse: a keyed hash of the address, never the
-- address itself; the cron job deletes rows after an hour
CREATE TABLE IF NOT EXISTS {prefix}mod_termine_push_attempt (
  ip TEXT NOT NULL,
  time INTEGER NOT NULL
);

-- 1.9: settings of the module; "push_enabled" = 1 offers the reminders (off
-- by default, a site has to decide on it, see the privacy notice)
CREATE TABLE IF NOT EXISTS {prefix}mod_termine_setting (
  name TEXT PRIMARY KEY,
  value TEXT NOT NULL DEFAULT ''
);
