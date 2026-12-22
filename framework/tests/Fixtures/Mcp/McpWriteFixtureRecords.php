<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures\Mcp;

use Hilos\Database\Object\Objects;

/** @extends Objects<McpWriteFixtureRecordObject> */
final class McpWriteFixtureRecords extends Objects
{
    public const string OBJECT_CLASS = McpWriteFixtureRecordObject::class;
    public const string ENTITY_COLLECTION_CLASS = McpWriteFixtureRecordEntities::class;
    public const string COLLECTION_KEY = 'mcpFixtureRecords';
}
