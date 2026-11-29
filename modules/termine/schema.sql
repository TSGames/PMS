-- Schedule module. Only statements that are safe to repeat: this file runs
-- on every activation and after every update.

-- typ is 'probe' or 'veranstaltung'; datum is an ISO date, uhrzeit HH:MM.
-- titel is only set for events. chor and bergfreunde say which group the
-- entry concerns.
CREATE TABLE IF NOT EXISTS {prefix}mod_termine_event (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  typ TEXT NOT NULL DEFAULT 'probe',
  datum TEXT NOT NULL,
  uhrzeit TEXT NOT NULL DEFAULT '20:00',
  ort TEXT NOT NULL DEFAULT '',
  titel TEXT NOT NULL DEFAULT '',
  chor INTEGER NOT NULL DEFAULT 1,
  bergfreunde INTEGER NOT NULL DEFAULT 0
);

CREATE INDEX IF NOT EXISTS {prefix}idx_mod_termine_event_datum ON {prefix}mod_termine_event(datum, uhrzeit);
