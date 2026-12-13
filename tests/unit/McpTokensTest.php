<?php

declare(strict_types=1);

namespace Pms\Tests\Unit;

use Pms\Data\Db;
use Pms\Modules\Mcp\Tokens;

require_once dirname(__DIR__, 2) . '/modules/mcp/src/Tokens.php';

/**
 * Tokens of the MCP module, including a table of an earlier version.
 */
final class McpTokensTest extends DatabaseTestCase
{
    public function testATableWithoutTheDesignColumnIsUpgradedOnUse(): void
    {
        // As created by version 1.0 to 1.2
        $this->connection->exec(
            'CREATE TABLE pms_mod_mcp_token (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, hash TEXT NOT NULL UNIQUE,'
            . " hint TEXT NOT NULL DEFAULT '', level INTEGER NOT NULL DEFAULT 1, user INTEGER NOT NULL DEFAULT 0,"
            . ' created INTEGER NOT NULL DEFAULT 0, last_used INTEGER NOT NULL DEFAULT 0, revoked INTEGER NOT NULL DEFAULT 0)'
        );
        $this->connection->exec('CREATE TABLE pms_user (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, typ INTEGER)');
        $this->connection->exec("INSERT INTO pms_mod_mcp_token (name, hash, level, user) VALUES ('alt', 'x', 2, 1)");
        Db::insert('user', ['name' => 'admin', 'typ' => 2]);

        $plain = Tokens::create('neu', Tokens::WRITE, 1, true);

        $old = Db::first("SELECT * FROM pms_mod_mcp_token WHERE name = 'alt'");
        self::assertSame('0', (string)$old->design, 'Existing tokens get no Design right');
        $token = Tokens::find($plain);
        self::assertNotNull($token);
        self::assertSame(1, $token->design);
    }

    public function testDesignNeedsTheWriteRight(): void
    {
        $this->connection->exec(
            'CREATE TABLE pms_mod_mcp_token (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, hash TEXT NOT NULL UNIQUE,'
            . " hint TEXT NOT NULL DEFAULT '', level INTEGER NOT NULL DEFAULT 1, design INTEGER NOT NULL DEFAULT 0,"
            . ' user INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0, last_used INTEGER NOT NULL DEFAULT 0, revoked INTEGER NOT NULL DEFAULT 0)'
        );
        $this->connection->exec('CREATE TABLE pms_user (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, typ INTEGER)');
        Db::insert('user', ['name' => 'admin', 'typ' => 3]);

        $readOnly = Tokens::create('lesen', Tokens::READ, 1, true);
        self::assertSame(0, Tokens::find($readOnly)->design, 'A reading token cannot change the template');
    }
}
