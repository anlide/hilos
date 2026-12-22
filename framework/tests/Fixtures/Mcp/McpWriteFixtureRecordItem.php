<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures\Mcp;

use Hilos\Database\View\Item\DbItem;

/**
 * @extends DbItem<McpWriteFixtureRecordObject>
 * @property-read ?int $id
 * @property-read string $label
 * @property-read McpWriteFixtureRecordActions $actions
 */
final class McpWriteFixtureRecordItem extends DbItem
{
    /**
     * @param string $name Record column or inherited member
     * @return mixed Current value
     */
    public function __get(string $name): mixed
    {
        return match ($name) {
            McpWriteFixtureRecordEntity::id => $this->_object->id,
            McpWriteFixtureRecordEntity::label => $this->_object->label,
            default => parent::__get($name),
        };
    }
}
