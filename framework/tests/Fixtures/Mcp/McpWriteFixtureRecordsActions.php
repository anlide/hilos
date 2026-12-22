<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures\Mcp;

use Hilos\Database\Actions\Collection\DbActions;

/**
 * @extends DbActions<McpWriteFixtureRecordItem, McpWriteFixtureRecords>
 * @property-read McpWriteFixtureRecords $objectCollection
 */
final class McpWriteFixtureRecordsActions extends DbActions
{
    /**
     * @param string $label Label of the new record
     * @return McpWriteFixtureRecordItem Saved record
     */
    public function create(string $label): McpWriteFixtureRecordItem
    {
        $this->ensureCanCreate();

        $record = McpWriteFixtureRecordObject::create();
        $record->changeLabel($label);
        $record->sync();
        $this->addObjectToCollection($record);

        return $this->createDbItemFromObject($record);
    }
}
