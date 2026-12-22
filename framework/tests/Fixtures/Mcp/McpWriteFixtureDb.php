<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures\Mcp;

use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Object\Objects;

/** @property-read McpWriteFixtureRecordCollection $mcpFixtureRecords Fixture records */
final class McpWriteFixtureDb extends HilosDbContext
{
    /** Mounts the fixture record beside the framework's own collections. */
    public function configure(): void
    {
        parent::configure();
        $this->mountObjectCollection(McpWriteFixtureRecords::class, Objects::LAZY_STRATEGY_KEY);
        $this->setRepresent(
            McpWriteFixtureRecords::COLLECTION_KEY,
            McpWriteFixtureRecordCollection::class,
            McpWriteFixtureRecordsActions::class,
            McpWriteFixtureRecordActions::class,
        );
    }
}
