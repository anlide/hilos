<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Item;

use Hilos\Core\Exception\ItemNotFoundForDeleteException;
use Hilos\Core\Exception\ItemNotFoundForUpdateException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\Actions\Exception\ObjectCollectionNullException;
use Hilos\Database\Database;
use Hilos\Database\DatabaseNames;
use Hilos\Database\Object\Item\ContactBlock as ObjectContactBlock;
use Hilos\Database\View\Item\ContactBlock;
use Hilos\Hilos;
use Hilos\HilosException;
use Throwable;

/**
 * @extends DbActions<ContactBlock, ObjectContactBlock>
 * @property-read ObjectContactBlock $object
 */
class ContactBlockActions extends DbActions
{
    /**
     * Updates the contact block heading and optional description.
     *
     * @param string $title Required single-line heading
     * @param ?string $description Optional single-line description
     * @throws ItemNotFoundForUpdateException When the row has no persisted id
     * @throws ValidationException When title or description violates validation rules
     * @throws HilosException When ownership or persistence refuses the write
     */
    public function update(string $title, ?string $description = null): void
    {
        $this->ensureCanWrite();
        if ($this->object->id === null) {
            throw new ItemNotFoundForUpdateException('Contact block not found for update (id is null)');
        }

        $normalizedTitle = ObjectContactBlock::assertValidTitle($title);
        $normalizedDescription = ObjectContactBlock::normalizeDescription($description);

        $this->object->title = $normalizedTitle;
        $this->object->description = $normalizedDescription;
        $this->object->sync();
    }

    /**
     * Sets the display position of the contact block.
     *
     * @param int $position Display position (>= 1)
     * @throws ItemNotFoundForUpdateException When the row has no persisted id
     * @throws ValidationException When the position is less than 1
     * @throws HilosException When ownership or persistence refuses the write
     */
    public function setPosition(int $position): void
    {
        $this->ensureCanWrite();
        if ($this->object->id === null) {
            throw new ItemNotFoundForUpdateException('Contact block not found for update (id is null)');
        }
        ObjectContactBlock::assertValidPosition($position);

        $this->object->position = $position;
        $this->object->sync();
    }

    /**
     * Removes the contact block and all of its contacts in a single transaction.
     *
     * @throws ItemNotFoundForDeleteException When the row has no persisted id
     * @throws ObjectCollectionNullException When the item is detached from its collection
     * @throws HilosException When ownership, the database, or the collection refuses removal
     * @throws Throwable When the transaction callback raises an unexpected failure
     */
    public function delete(): void
    {
        $this->ensureCanWrite(TruthSourceOperation::Remove);
        if ($this->object->id === null) {
            throw new ItemNotFoundForDeleteException('Contact block not found for delete (id is null)');
        }

        Database::transaction(DatabaseNames::PRIMARY, function (): void {
            $this->deleteInTransaction();
        });
    }

    /**
     * Joins the caller's open transaction to remove every contact in this block and then the block itself.
     *
     * @throws ItemNotFoundForDeleteException When the row has no persisted id
     * @throws ObjectCollectionNullException When the item is detached from its collection
     * @throws HilosException When ownership, lookup, or removal fails
     */
    public function deleteInTransaction(): void
    {
        $this->ensureCanWrite(TruthSourceOperation::Remove);
        $blockId = $this->object->id;
        if ($blockId === null) {
            throw new ItemNotFoundForDeleteException('Contact block not found for delete (id is null)');
        }

        $objectCollection = $this->getObjectCollection()
            ?? throw new ObjectCollectionNullException('Object collection is null');
        $idString = $this->object->getIdString();

        foreach (Hilos::$db->contacts->forBlock($blockId) as $contact) {
            $contact->actions->delete();
        }

        $this->object->delete();
        unset($objectCollection[$idString]);
        $this->item->getCollection()?->forgetCachedItem($idString);
    }
}
