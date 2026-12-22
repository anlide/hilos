<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures\Mcp;

use Hilos\Database\Object\Item\Object_;

/**
 * @extends Object_<McpWriteFixtureRecordEntity>
 * @property-read ?int $id
 * @property-read string $label
 */
final class McpWriteFixtureRecordObject extends Object_
{
    public const string ENTITY_CLASS = McpWriteFixtureRecordEntity::class;
    public const string OBJECT_COLLECTION_CLASS = McpWriteFixtureRecords::class;

    /**
     * @param string $property Record column or inherited property
     * @return mixed Current value
     */
    public function __get(string $property): mixed
    {
        return match ($property) {
            McpWriteFixtureRecordEntity::id => $this->entity->id,
            McpWriteFixtureRecordEntity::label => $this->entity->label,
            default => parent::__get($property),
        };
    }

    /** @param string $label Draft label, saved by sync() */
    public function changeLabel(string $label): void
    {
        $this->entity->label = $label;
    }
}
