-- MCP module. Only statements that are safe to repeat: this file runs on
-- every activation and after every update.

-- One row per access token. Only the SHA-256 of the token is stored; the
-- token itself is shown once, when it is created. level: 1 read, 2 write,
-- 3 write including [php]/[code] blocks. design: 1 may also change the
-- template files (Design; the column is added to older tables by Tokens). user: the administrator whose name
-- the changes are made in.
CREATE TABLE IF NOT EXISTS {prefix}mod_mcp_token (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  name TEXT NOT NULL,
  hash TEXT NOT NULL UNIQUE,
  hint TEXT NOT NULL DEFAULT '',
  level INTEGER NOT NULL DEFAULT 1,
  design INTEGER NOT NULL DEFAULT 0,
  user INTEGER NOT NULL DEFAULT 0,
  created INTEGER NOT NULL DEFAULT 0,
  last_used INTEGER NOT NULL DEFAULT 0,
  revoked INTEGER NOT NULL DEFAULT 0
);

-- Every call that changed something (and every refused attempt to).
-- snapshot holds the item as it was, as JSON: item_history and restore_item read it.
CREATE TABLE IF NOT EXISTS {prefix}mod_mcp_log (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  time INTEGER NOT NULL,
  token INTEGER NOT NULL DEFAULT 0,
  tool TEXT NOT NULL,
  item INTEGER NOT NULL DEFAULT 0,
  ok INTEGER NOT NULL DEFAULT 1,
  code INTEGER NOT NULL DEFAULT 0,
  message TEXT NOT NULL DEFAULT '',
  snapshot TEXT NOT NULL DEFAULT ''
);

CREATE INDEX IF NOT EXISTS {prefix}idx_mod_mcp_log_item ON {prefix}mod_mcp_log(item, time);
