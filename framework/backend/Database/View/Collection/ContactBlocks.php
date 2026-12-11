<?php

declare(strict_types=1);

namespace Hilos\Database\View\Collection;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\Actions\Collection\ContactBlocksActions;
use Hilos\Database\DatabaseException;
use Hilos\Database\Exception\View\CollectionNotManualException;
use Hilos\Database\Object\Collection\ContactBlocks as ObjectContactBlocks;
use Hilos\Database\Object\Exception\ObjectGetIdStringNotImplementedException;
use Hilos\Database\View\Item\ContactBlock;

/**
 * Contact blocks addressed by primary id.
 *
 * @extends DbCollection<ContactBlock, ObjectContactBlocks>
 * @method ObjectContactBlocks|null getObjectCollection()
 * @method ContactBlock|null first()
 * @method ContactBlock|null last()
 * @method ContactBlock offsetGet(mixed $offset)
 * @property-read ContactBlocksActions $actions Actions for write operations
 */
class ContactBlocks extends DbCollection
{
    public const string DB_ITEM_CLASS = ContactBlock::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectContactBlocks::class;

    /**
     * Returns all contact blocks sorted by display position and primary id.
     *
     * @return static Manual collection of contact blocks in (position ASC, id ASC) order
     * @throws LogicException When collection class constants are not configured
     * @throws InvalidArgumentException When a loaded object does not match the collection
     * @throws DatabaseException When loading the contact blocks fails
     * @throws ObjectGetIdStringNotImplementedException When a block has no object key contract
     * @throws CollectionNotManualException When the manual collection refuses an item
     */
    public function ordered(): static
    {
        $blocks = [];
        foreach ($this->getIterator() as $block) {
            $blocks[] = $block;
        }
        usort(
            $blocks,
            static fn (ContactBlock $a, ContactBlock $b): int => ($a->position <=> $b->position) ?: ($a->id <=> $b->id),
        );

        $ordered = static::initEmpty();
        foreach ($blocks as $block) {
            $ordered->add($block);
        }

        return $ordered;
    }
}
