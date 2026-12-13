<?php

namespace Pms\Modules\Mcp;

use Pms\Data\Db;
use Pms\Support\Auth;

/**
 * Access tokens of the MCP endpoint, and the log of what they changed.
 *
 * A token is "pms_" and 40 hex characters (160 bit of randomness), so
 * guessing is out of the question and a plain SHA-256 is enough to store
 * it. Only the hash is kept: a lost token cannot be shown again, only
 * replaced. A token acts in the name of an administrator and loses its
 * power when that user is no longer one.
 */
final class Tokens
{
    public const TOKEN = 'mod_mcp_token';
    public const LOG = 'mod_mcp_log';

    public const READ = 1;
    public const WRITE = 2;
    public const CODE = 3;

    public const LEVELS = [
        self::READ => 'Lesen',
        self::WRITE => 'Schreiben',
        self::CODE => 'Schreiben mit Code',
    ];

    /** Days a log entry (and with it the saved earlier version) is kept. */
    private const KEEP_DAYS = 365;

    private static bool $migrated = false;

    /**
     * Tables of version 1.0 to 1.2 lack the column "design". schema.sql
     * only holds repeatable statements (no ALTER), so it is added here.
     */
    private static function migrate(): void
    {
        if (self::$migrated) {
            return;
        }
        self::$migrated = true;
        foreach (Db::select('PRAGMA table_info(' . Db::table(self::TOKEN) . ')') as $column) {
            if ((string)$column->name === 'design') {
                return;
            }
        }
        Db::execute('ALTER TABLE ' . Db::table(self::TOKEN) . ' ADD COLUMN design INTEGER NOT NULL DEFAULT 0');
    }

    /** @return string The new token, to be shown once */
    public static function create(string $name, int $level, int $user, bool $design = false): string
    {
        self::migrate();
        $plain = 'pms_' . bin2hex(random_bytes(20));
        Db::insert(self::TOKEN, [
            'name' => $name,
            'hash' => self::hash($plain),
            'hint' => substr($plain, 0, 8) . '…' . substr($plain, -4),
            'level' => $level,
            'design' => $design && $level >= self::WRITE ? 1 : 0,
            'user' => $user,
            'created' => time(),
        ]);
        return $plain;
    }

    /**
     * The token behind the secret of a request, with the level it really
     * has: a token never has more power than its user.
     */
    public static function find(string $plain): ?object
    {
        if (preg_match('/^pms_[0-9a-f]{40}$/', $plain) !== 1) {
            return null;
        }
        self::migrate();
        $token = Db::first(
            'SELECT * FROM ' . Db::table(self::TOKEN) . ' WHERE hash = :hash AND revoked = 0',
            ['hash' => self::hash($plain)]
        );
        if ($token === null) {
            return null;
        }
        $user = Db::first('SELECT typ FROM ' . Db::table('user') . ' WHERE id = :id', ['id' => (int)$token->user]);
        $type = $user === null ? -1 : (int)$user->typ;
        if ($type < Auth::TYPE_ADMIN) {
            return null;
        }
        // [php] blocks run code on the server: only for a super administrator
        $token->level = $type >= Auth::TYPE_SUPERADMIN ? (int)$token->level : min((int)$token->level, self::WRITE);
        // Template files are for tokens that may write at all
        $token->design = (int)$token->design === 1 && (int)$token->level >= self::WRITE ? 1 : 0;

        if ((int)$token->last_used < time() - 60) {
            Db::update(self::TOKEN, (int)$token->id, ['last_used' => time()]);
        }
        return $token;
    }

    /** @return list<object> */
    public static function all(): array
    {
        self::migrate();
        return Db::select(
            'SELECT t.*, u.name AS user_name FROM ' . Db::table(self::TOKEN) . ' t LEFT JOIN ' . Db::table('user')
            . ' u ON u.id = t.user ORDER BY t.revoked, t.id DESC'
        );
    }

    public static function revoke(int $id): void
    {
        Db::update(self::TOKEN, $id, ['revoked' => 1]);
    }

    /**
     * Notes a change (or a refusal). $before: the item as it was.
     *
     * @param array<string, mixed>|null $before
     * @return int Id of the entry
     */
    public static function log(object $token, string $tool, int $item, bool $ok, string $message, bool $code, ?array $before = null): int
    {
        Db::execute(
            'DELETE FROM ' . Db::table(self::LOG) . ' WHERE time < :time',
            ['time' => time() - self::KEEP_DAYS * 86400]
        );
        return Db::insert(self::LOG, [
            'time' => time(),
            'token' => (int)$token->id,
            'tool' => $tool,
            'item' => $item,
            'ok' => $ok ? 1 : 0,
            'code' => $code ? 1 : 0,
            'message' => mb_substr($message, 0, 500),
            'snapshot' => $before === null ? '' : (string)json_encode($before, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
        ]);
    }

    /** @return list<object> */
    public static function history(int $item, int $limit = 30): array
    {
        return Db::select(
            'SELECT l.id, l.time, l.tool, l.ok, l.code, l.message, l.snapshot != \'\' AS restorable, t.name AS token'
            . ' FROM ' . Db::table(self::LOG) . ' l LEFT JOIN ' . Db::table(self::TOKEN) . ' t ON t.id = l.token'
            . ' WHERE l.item = :item ORDER BY l.id DESC LIMIT ' . max(1, min(200, $limit)),
            ['item' => $item]
        );
    }

    /** @return list<object> */
    public static function recent(int $limit = 50): array
    {
        return Db::select(
            'SELECT l.*, t.name AS token_name FROM ' . Db::table(self::LOG) . ' l LEFT JOIN ' . Db::table(self::TOKEN)
            . ' t ON t.id = l.token ORDER BY l.id DESC LIMIT ' . max(1, min(200, $limit))
        );
    }

    private static function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }
}
