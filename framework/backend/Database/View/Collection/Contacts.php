<?php

declare(strict_types=1);

namespace Hilos\Database\View\Collection;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\Actions\Collection\ContactsActions;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\Contact as EntityContact;
use Hilos\Database\Exception\View\CollectionNotManualException;
use Hilos\Database\Object\Collection\Contacts as ObjectContacts;
use Hilos\Database\Object\Exception\ObjectGetIdStringNotImplementedException;
use Hilos\Database\View\Item\Contact;

/**
 * Contacts addressed by primary id.
 *
 * @extends DbCollection<Contact, ObjectContacts>
 * @method ObjectContacts|null getObjectCollection()
 * @method Contact|null first()
 * @method Contact|null last()
 * @method Contact offsetGet(mixed $offset)
 * @property-read ContactsActions $actions Actions for write operations
 */
class Contacts extends DbCollection
{
    public const string DB_ITEM_CLASS = Contact::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectContacts::class;

    /**
     * Returns contacts belonging to one block sorted by display position and primary id.
     *
     * @param int $blockId Owning contact block primary id
     * @param bool $onlyVisible When true, include only visible contacts
     * @return static Manual collection of matching contacts in (position ASC, id ASC) order
     * @throws LogicException When collection class constants are not configured
     * @throws InvalidArgumentException When a loaded object does not match the collection
     * @throws DatabaseException When loading the contacts fails
     * @throws ObjectGetIdStringNotImplementedException When a matched contact has no object key contract
     * @throws CollectionNotManualException When a manual collection refuses an item
     */
    public function forBlock(int $blockId, bool $onlyVisible = false): static
    {
        $source = $this->isManual
            ? $this
            : $this->whereColumnIs(EntityContact::block_id, $blockId);

        $contacts = [];
        foreach ($source->getIterator() as $contact) {
            if ($contact->blockId !== $blockId) {
                continue;
            }
            if ($onlyVisible && !$contact->visible) {
                continue;
            }
            $contacts[] = $contact;
        }
        usort(
            $contacts,
            static fn (Contact $a, Contact $b): int => ($a->position <=> $b->position) ?: ($a->id <=> $b->id),
        );

        $ordered = static::initEmpty();
        foreach ($contacts as $contact) {
            $ordered->add($contact);
        }

        return $ordered;
    }

    /**
     * Returns all contacts sorted by block id, display position, and primary id.
     *
     * @param bool $onlyVisible When true, include only visible contacts
     * @return static Manual collection of contacts in (blockId ASC, position ASC, id ASC) order
     * @throws LogicException When collection class constants are not configured
     * @throws InvalidArgumentException When a loaded object does not match the collection
     * @throws DatabaseException When loading the contacts fails
     * @throws ObjectGetIdStringNotImplementedException When a contact has no object key contract
     * @throws CollectionNotManualException When the manual collection refuses an item
     */
    public function ordered(bool $onlyVisible = false): static
    {
        $contacts = [];
        foreach ($this->getIterator() as $contact) {
            if ($onlyVisible && !$contact->visible) {
                continue;
            }
            $contacts[] = $contact;
        }
        usort(
            $contacts,
            static fn (Contact $a, Contact $b): int => ($a->blockId <=> $b->blockId)
                ?: ($a->position <=> $b->position)
                ?: ($a->id <=> $b->id),
        );

        $ordered = static::initEmpty();
        foreach ($contacts as $contact) {
            $ordered->add($contact);
        }

        return $ordered;
    }
}
