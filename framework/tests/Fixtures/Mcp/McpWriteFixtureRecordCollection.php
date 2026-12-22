<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures\Mcp;

use Hilos\Database\View\Collection\DbCollection;

/**
 * Fixture records, addressed by row id.
 *
 * @extends DbCollection<McpWriteFixtureRecordItem, McpWriteFixtureRecords>
 * @method McpWriteFixtureRecordItem offsetGet(mixed $offset)
 * @property-read McpWriteFixtureRecordsActions $actions
 */
final class McpWriteFixtureRecordCollection extends DbCollection
{
    public const string DB_ITEM_CLASS = McpWriteFixtureRecordItem::class;
    public const string OBJECT_COLLECTION_CLASS = McpWriteFixtureRecords::class;
}
