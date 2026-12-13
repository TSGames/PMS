<?php

declare(strict_types=1);

namespace Pms\Tests\Unit;

use Pms\Data\Db;
use Pms\Support\ItemWriter;

require_once dirname(__DIR__, 2) . '/modules/mcp/src/ToolError.php';
require_once dirname(__DIR__, 2) . '/modules/mcp/src/Tools.php';

/**
 * The rules for storing an item, shared by the backend form and the MCP module.
 */
final class ItemWriterTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->connection->exec('CREATE TABLE pms_subcat (id INTEGER PRIMARY KEY AUTOINCREMENT, cat INTEGER, name TEXT)');
        $this->connection->exec(
            'CREATE TABLE pms_item (id INTEGER PRIMARY KEY AUTOINCREMENT, cat INTEGER, subcat INTEGER, name TEXT, typ INTEGER,'
            . ' special INTEGER, content TEXT, image TEXT, time INTEGER, time_changed INTEGER)'
        );
        Db::insert('subcat', ['cat' => 1, 'name' => 'Eins']);
        Db::insert('subcat', ['cat' => 2, 'name' => 'Zwei']);
    }

    public function testThePlacementMustMatch(): void
    {
        self::assertTrue(ItemWriter::placementIsValid(1, 1));
        self::assertFalse(ItemWriter::placementIsValid(1, 2), 'A subcategory of another category');
        self::assertFalse(ItemWriter::placementIsValid(0, 1));
        self::assertFalse(ItemWriter::placementIsValid(1, 0));
    }

    public function testValidateAsksForWhatTheTypeNeeds(): void
    {
        self::assertSame([], ItemWriter::validate(0, 0, 1, 1));
        self::assertArrayHasKey('subcat', ItemWriter::validate(0, 0, 1, 2));
        self::assertSame([], ItemWriter::validate(ItemWriter::TYPE_SPECIAL, 4, 0, 0), 'Special pages have no category');
        self::assertArrayHasKey('typ2', ItemWriter::validate(ItemWriter::TYPE_SPECIAL, 0, 0, 0));
    }

    public function testTheFormerNewsTypeCountsAsStandard(): void
    {
        self::assertSame(0, ItemWriter::normalizeType(ItemWriter::TYPE_NEWS_ALT));
        self::assertSame(2, ItemWriter::normalizeType(2));
    }

    public function testSaveInsertsAndUpdatesWithTheTimes(): void
    {
        $id = ItemWriter::save(0, ['cat' => 1, 'subcat' => 1, 'name' => 'A', 'typ' => 0, 'special' => 0, 'content' => 'x']);
        self::assertGreaterThan(0, $id);
        $row = Db::first('SELECT * FROM pms_item WHERE id = :id', ['id' => $id]);
        self::assertGreaterThan(0, (int)$row->time);
        self::assertSame('', (string)$row->image);

        self::assertSame($id, ItemWriter::save($id, ['name' => 'B'], 1000000));
        $row = Db::first('SELECT * FROM pms_item WHERE id = :id', ['id' => $id]);
        self::assertSame('B', (string)$row->name);
        self::assertSame('x', (string)$row->content, 'Fields that are not given stay');
        self::assertSame(1000000, (int)$row->time);
        self::assertGreaterThan(0, (int)$row->time_changed);
    }

    public function testThereIsOneSpecialPageOfEachKind(): void
    {
        $first = ItemWriter::save(0, ['cat' => 0, 'subcat' => 0, 'name' => 'Gästebuch', 'typ' => 3, 'special' => 4]);
        $second = ItemWriter::save(0, ['cat' => 1, 'subcat' => 1, 'name' => 'Neu', 'typ' => 3, 'special' => 4]);

        self::assertSame('0', (string)Db::value('SELECT special FROM pms_item WHERE id = :id', ['id' => $first]));
        self::assertSame('4', (string)Db::value('SELECT special FROM pms_item WHERE id = :id', ['id' => $second]));
        self::assertSame('0', (string)Db::value('SELECT cat FROM pms_item WHERE id = :id', ['id' => $second]), 'No category for a special page');

        // Saving the holder again keeps it
        ItemWriter::save($second, ['name' => 'Neu 2', 'typ' => 3, 'special' => 4]);
        self::assertSame('4', (string)Db::value('SELECT special FROM pms_item WHERE id = :id', ['id' => $second]));
    }

    public function testCodeBlocksAreRecognisedInAnyCase(): void
    {
        $tools = \Pms\Modules\Mcp\Tools::class;
        self::assertTrue($tools::hasCode('a [php]echo 1;[/php]'));
        self::assertTrue($tools::hasCode('[CODE]x[/CODE]'));
        self::assertFalse($tools::hasCode('<p>[Hinweis] php und code</p>'));
    }
}
