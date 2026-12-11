<?php

declare(strict_types=1);

namespace Hilos\Database\View\Item;

use Hilos\Contacts\ContactType;
use Hilos\Core\Exception\ValidationException;
use Hilos\Database\Actions\Item\ContactActions;
use Hilos\Database\Exception\View\Collection\ActionsClassException;
use Hilos\Database\Exception\View\Item\PropertyNotFoundException;
use Hilos\Database\Object\Item\Contact as ObjectContact;
use Hilos\HilosException;

/**
 * Read-facing contact row.
 *
 * @extends DbItem<ObjectContact>
 * @method __construct(ObjectContact $object)
 * @property-read ContactActions $actions
 * @property-read ?int $id
 * @property-read int $blockId
 * @property-read string $type
 * @property-read ?string $label
 * @property-read string $value
 * @property-read int $position
 * @property-read bool $visible
 */
class Contact extends DbItem
{
    /**
     * @param string $name Scalar property or actions name
     * @return mixed Field value or the inherited item member
     * @throws PropertyNotFoundException When the property is unknown
     * @throws ActionsClassException When item actions are not configured
     * @throws HilosException When the inherited getter refuses the member
     */
    public function __get(string $name): mixed
    {
        return match ($name) {
            ObjectContact::id => $this->_object->id,
            ObjectContact::blockId => $this->_object->blockId,
            ObjectContact::type => $this->_object->type,
            ObjectContact::label => $this->_object->label,
            ObjectContact::value => $this->_object->value,
            ObjectContact::position => $this->_object->position,
            ObjectContact::visible => $this->_object->visible,
            default => parent::__get($name),
        };
    }

    /**
     * @return ContactType Resolved closed contact type enum case
     * @throws ValidationException When the stored type key does not match any known contact type
     */
    public function contactType(): ContactType
    {
        return $this->_object->contactType();
    }

    /**
     * @return string Bootstrap Icons class name for the decorative type icon
     * @throws ValidationException When the stored type key does not match any known contact type
     */
    public function icon(): string
    {
        return $this->_object->icon();
    }

    /**
     * Re-validates the stored value and builds the canonical link href on the server.
     *
     * @return string Canonical href with an allowed scheme
     * @throws ValidationException When the stored type or value violates contact type rules
     */
    public function href(): string
    {
        return $this->_object->href();
    }
}
