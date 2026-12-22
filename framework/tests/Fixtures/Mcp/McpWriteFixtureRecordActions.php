<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures\Mcp;

use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\Actions\Item\DbActions;

/**
 * @extends DbActions<McpWriteFixtureRecordItem, McpWriteFixtureRecordObject>
 * @property-read McpWriteFixtureRecordObject $object
 */
final class McpWriteFixtureRecordActions extends DbActions
{
    /** @param string $label New label */
    public function relabel(string $label): void
    {
        $this->ensureCanWrite();

        $this->object->changeLabel($label);
        $this->object->sync();
    }

    /** Deletes the row and forgets it in the collection that loaded it. */
    public function delete(): void
    {
        $this->ensureCanWrite(TruthSourceOperation::Remove);

        $id = $this->object->getIdString();
        $this->object->delete();
        unset($this->getObjectCollection()[$id]);
        $this->item->getCollection()?->forgetCachedItem($id);
    }
}
