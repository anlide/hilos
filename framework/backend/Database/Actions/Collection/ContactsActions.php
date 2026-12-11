<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Collection;

use Hilos\Contacts\ContactType;
use Hilos\Core\Exception\ValidationException;
use Hilos\Database\Object\Collection\Contacts as ObjectContacts;
use Hilos\Database\Object\Item\Contact as ObjectContact;
use Hilos\Database\View\Collection\Contacts as DbCollectionContacts;
use Hilos\Database\View\Item\Contact;
use Hilos\Hilos;
use Hilos\HilosException;

/**
 * @extends DbActions<Contact, ObjectContacts>
 * @property-read DbCollectionContacts $collection
 * @property-read ObjectContacts $objectCollection
 */
class ContactsActions extends DbActions
{
    /**
     * Creates a contact in an existing block, placing it at the end of that block when position is omitted.
     *
     * @param int $blockId Owning contact block primary id
     * @param ContactType|string $type Contact type enum case or stored key
     * @param string $value Raw contact value to validate and normalize
     * @param ?string $label Optional single-line label
     * @param bool $visible Whether the contact is shown on the public contacts page
     * @param ?int $position Optional explicit display position (>= 1); appends after the block max when null
     * @return Contact Persisted contact
     * @throws ValidationException When the block does not exist or type, value, label, or position violates rules
     * @throws HilosException When ownership, the database, or the collection refuses creation
     */
    public function create(
        int $blockId,
        ContactType|string $type,
        string $value,
        ?string $label = null,
        bool $visible = true,
        ?int $position = null,
    ): Contact {
        $this->ensureCanCreateInSet((string)$blockId);

        if ($blockId < 1 || !isset(Hilos::$db->contactBlocks[$blockId])) {
            throw new ValidationException('Contact block does not exist.');
        }

        $contactType = $type instanceof ContactType ? $type : ContactType::fromKey($type);
        $normalizedValue = $contactType->normalizeValue($value);
        $normalizedLabel = ObjectContact::normalizeLabel($label);
        if ($position !== null) {
            ObjectContact::assertValidPosition($position);
            $resolvedPosition = $position;
        } else {
            $maxPosition = 0;
            foreach ($this->collection->forBlock($blockId) as $existing) {
                if ($existing->position > $maxPosition) {
                    $maxPosition = $existing->position;
                }
            }
            $resolvedPosition = $maxPosition + 1;
        }

        $objectClass = $this->objectCollection::OBJECT_CLASS;
        $contact = $objectClass::create();
        $contact->blockId = $blockId;
        $contact->type = $contactType->value;
        $contact->label = $normalizedLabel;
        $contact->value = $normalizedValue;
        $contact->position = $resolvedPosition;
        $contact->visible = $visible;
        $contact->sync();
        $this->addObjectToCollection($contact);

        return $this->createDbItemFromObject($contact);
    }
}
