<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Item;

use Hilos\Contacts\ContactsMoveDirection;
use Hilos\Contacts\ContactsOrder;
use Hilos\Contacts\ContactType;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\ItemNotFoundForDeleteException;
use Hilos\Core\Exception\ItemNotFoundForUpdateException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\Actions\Exception\ObjectCollectionNullException;
use Hilos\Database\Database;
use Hilos\Database\DatabaseNames;
use Hilos\Database\Object\Item\Contact as ObjectContact;
use Hilos\Database\View\Item\Contact;
use Hilos\Hilos;
use Hilos\HilosException;
use Throwable;

/**
 * @extends DbActions<Contact, ObjectContact>
 * @property-read ObjectContact $object
 */
class ContactActions extends DbActions
{
    /**
     * Updates the contact's block, type, value, and optional label.
     * Changing the block appends the contact to the end of the target block.
     *
     * @param int $blockId Owning contact block primary id
     * @param ContactType|string $type Contact type enum case or stored key
     * @param string $value Raw contact value to validate and normalize
     * @param ?string $label Optional single-line label
     * @throws ItemNotFoundForUpdateException When the row has no persisted id
     * @throws ValidationException When the block does not exist or type, value, or label violates rules
     * @throws HilosException When ownership or persistence refuses the write
     */
    public function update(int $blockId, ContactType|string $type, string $value, ?string $label = null): void
    {
        $this->ensureCanWrite();
        if ($this->object->id === null) {
            throw new ItemNotFoundForUpdateException('Contact not found for update (id is null)');
        }
        if ($blockId < 1 || !isset(Hilos::$db->contactBlocks[$blockId])) {
            throw new ValidationException('Contact block does not exist.');
        }

        $contactType = $type instanceof ContactType ? $type : ContactType::fromKey($type);
        $normalizedValue = $contactType->normalizeValue($value);
        $normalizedLabel = ObjectContact::normalizeLabel($label);

        $nextPosition = null;
        if ($blockId !== $this->object->blockId) {
            $maxPosition = 0;
            foreach (Hilos::$db->contacts->forBlock($blockId) as $existing) {
                if ($existing->position > $maxPosition) {
                    $maxPosition = $existing->position;
                }
            }
            $nextPosition = $maxPosition + 1;
        }

        $this->object->blockId = $blockId;
        $this->object->type = $contactType->value;
        $this->object->label = $normalizedLabel;
        $this->object->value = $normalizedValue;
        if ($nextPosition !== null) {
            $this->object->position = $nextPosition;
        }
        $this->object->sync();
    }

    /**
     * Sets whether the contact is shown on the public contacts page.
     *
     * @param bool $visible New visibility flag
     * @throws ItemNotFoundForUpdateException When the row has no persisted id
     * @throws HilosException When ownership or persistence refuses the write
     */
    public function setVisible(bool $visible): void
    {
        $this->ensureCanWrite();
        if ($this->object->id === null) {
            throw new ItemNotFoundForUpdateException('Contact not found for update (id is null)');
        }

        $this->object->visible = $visible;
        $this->object->sync();
    }

    /**
     * Sets the display position of the contact within its block.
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
            throw new ItemNotFoundForUpdateException('Contact not found for update (id is null)');
        }
        ObjectContact::assertValidPosition($position);

        $this->object->position = $position;
        $this->object->sync();
    }

    /**
     * Steps the contact by one place among the contacts of its block in (position, id) order.
     *
     * Hidden contacts hold their places too. Writes the places {@see ContactsOrder::step()} changes in
     * one transaction: the two neighbors trade places, or the block's contacts are numbered afresh
     * when a place they hold is shared.
     *
     * @param ContactsMoveDirection $direction Way of the step
     * @return bool True when places were written, false when the contact is already first or last in its block
     * @throws ItemNotFoundForUpdateException When the row has no persisted id
     * @throws ValidationException When a computed position is less than 1
     * @throws InvalidArgumentException When the contact is missing from its block's ordered contacts
     * @throws HilosException When ownership, the database, or the collection refuses the read or the write
     * @throws Throwable When the transaction callback raises an unexpected failure
     */
    public function move(ContactsMoveDirection $direction): bool
    {
        $this->ensureCanWrite();
        $id = $this->object->id;
        if ($id === null) {
            throw new ItemNotFoundForUpdateException('Contact not found for update (id is null)');
        }

        $contacts = [];
        $places = [];
        foreach (Hilos::$db->contacts->forBlock($this->object->blockId) as $contact) {
            $contacts[$contact->id] = $contact;
            $places[$contact->id] = $contact->position;
        }
        $changes = ContactsOrder::step($places, $id, $direction);
        if ($changes === []) {
            return false;
        }

        Database::transaction(DatabaseNames::PRIMARY, function () use ($contacts, $changes): void {
            foreach ($changes as $contactId => $position) {
                $contacts[$contactId]->actions->setPosition($position);
            }
        });

        return true;
    }

    /**
     * Removes the contact row and evicts it from the collection cache.
     *
     * @throws ItemNotFoundForDeleteException When the row has no persisted id
     * @throws ObjectCollectionNullException When the item is detached from its collection
     * @throws HilosException When ownership, the database, or the collection refuses removal
     */
    public function delete(): void
    {
        $this->ensureCanWrite(TruthSourceOperation::Remove);
        if ($this->object->id === null) {
            throw new ItemNotFoundForDeleteException('Contact not found for delete (id is null)');
        }

        $objectCollection = $this->getObjectCollection()
            ?? throw new ObjectCollectionNullException('Object collection is null');
        $idString = $this->object->getIdString();
        $this->object->delete();
        unset($objectCollection[$idString]);
        $this->item->getCollection()?->forgetCachedItem($idString);
    }
}
