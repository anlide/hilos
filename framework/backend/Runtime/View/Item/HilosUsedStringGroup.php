<?php

declare(strict_types=1);

namespace Hilos\Runtime\View\Item;

use Hilos\HilosException;
use Hilos\Runtime\Exception\Item\RtItemActionsClassException;
use Hilos\Runtime\Exception\Item\RtItemPropertyNotFoundException;
use Hilos\Runtime\State\Item\HilosUsedStringGroup as StateHilosUsedStringGroup;

/**
 * @extends RtItem<StateHilosUsedStringGroup>
 * @property-read string $groupKey Catalog group key without the subscription prefix
 */
final class HilosUsedStringGroup extends RtItem
{
    /** @param StateHilosUsedStringGroup $state Backing first-use record */
    public function __construct(StateHilosUsedStringGroup $state)
    {
        parent::__construct($state);
    }

    /**
     * @param string $name Property name
     * @return string Catalog group key
     * @throws RtItemPropertyNotFoundException When the property is unknown
     * @throws RtItemActionsClassException When inherited item actions are unavailable
     * @throws HilosException When the inherited getter fails
     */
    public function __get(string $name): string
    {
        return match ($name) {
            StateHilosUsedStringGroup::groupKey => $this->_state->groupKey,
            default => parent::__get($name),
        };
    }

    /** @return array{groupKey: string} Full first-use record */
    public function toArray(): array
    {
        return $this->_state->toArray();
    }
}
