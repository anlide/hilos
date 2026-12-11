<?php

declare(strict_types=1);

namespace Hilos\Database\View\Item;

use Hilos\Database\Actions\Item\ContactBlockActions;
use Hilos\Database\Exception\View\Collection\ActionsClassException;
use Hilos\Database\Exception\View\Item\PropertyNotFoundException;
use Hilos\Database\Object\Item\ContactBlock as ObjectContactBlock;
use Hilos\HilosException;

/**
 * Read-facing contact block row.
 *
 * @extends DbItem<ObjectContactBlock>
 * @method __construct(ObjectContactBlock $object)
 * @property-read ContactBlockActions $actions
 * @property-read ?int $id
 * @property-read string $title
 * @property-read ?string $description
 * @property-read int $position
 */
class ContactBlock extends DbItem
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
            ObjectContactBlock::id => $this->_object->id,
            ObjectContactBlock::title => $this->_object->title,
            ObjectContactBlock::description => $this->_object->description,
            ObjectContactBlock::position => $this->_object->position,
            default => parent::__get($name),
        };
    }
}
