<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Collection;

use Hilos\Core\Exception\ValidationException;
use Hilos\Database\Object\Collection\ContactBlocks as ObjectContactBlocks;
use Hilos\Database\Object\Item\ContactBlock as ObjectContactBlock;
use Hilos\Database\View\Collection\ContactBlocks as DbCollectionContactBlocks;
use Hilos\Database\View\Item\ContactBlock;
use Hilos\HilosException;

/**
 * @extends DbActions<ContactBlock, ObjectContactBlocks>
 * @property-read DbCollectionContactBlocks $collection
 * @property-read ObjectContactBlocks $objectCollection
 */
class ContactBlocksActions extends DbActions
{
    /**
     * Creates a contact block, placing it at the end when no explicit position is given.
     *
     * @param string $title Required single-line heading
     * @param ?string $description Optional single-line description
     * @param ?int $position Optional explicit display position (>= 1); appends after the current max when null
     * @return ContactBlock Persisted contact block
     * @throws ValidationException When title, description, or explicit position violates validation rules
     * @throws HilosException When ownership, the database, or the collection refuses creation
     */
    public function create(string $title, ?string $description = null, ?int $position = null): ContactBlock
    {
        $this->ensureCanCreate();

        $normalizedTitle = ObjectContactBlock::assertValidTitle($title);
        $normalizedDescription = ObjectContactBlock::normalizeDescription($description);
        if ($position !== null) {
            ObjectContactBlock::assertValidPosition($position);
            $resolvedPosition = $position;
        } else {
            $maxPosition = 0;
            foreach ($this->collection->getIterator() as $existing) {
                if ($existing->position > $maxPosition) {
                    $maxPosition = $existing->position;
                }
            }
            $resolvedPosition = $maxPosition + 1;
        }

        $objectClass = $this->objectCollection::OBJECT_CLASS;
        $block = $objectClass::create();
        $block->title = $normalizedTitle;
        $block->description = $normalizedDescription;
        $block->position = $resolvedPosition;
        $block->sync();
        $this->addObjectToCollection($block);

        return $this->createDbItemFromObject($block);
    }
}
