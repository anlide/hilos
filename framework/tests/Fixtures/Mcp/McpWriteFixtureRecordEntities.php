<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures\Mcp;

use Hilos\Database\Entity\Collection\EntityCollection;

/** @extends EntityCollection<McpWriteFixtureRecordEntity> */
final class McpWriteFixtureRecordEntities extends EntityCollection
{
    public const string ENTITY_CLASS = McpWriteFixtureRecordEntity::class;
}
