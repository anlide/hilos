<?php

declare(strict_types=1);

namespace Hilos\Runtime\View\Collection;

use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;
use Hilos\Runtime\State\Collection\HilosUsedStringGroups as StateHilosUsedStringGroups;
use Hilos\Runtime\State\Item\HilosUsedStringGroup as StateHilosUsedStringGroup;
use Hilos\Runtime\State\Item\RtState;
use Hilos\Runtime\View\Actions\Collection\HilosUsedStringGroupsActions;
use Hilos\Runtime\View\Item\HilosUsedStringGroup;

/**
 * @extends RtCollection<HilosUsedStringGroup, HilosUsedStringGroupsActions>
 * @property-read HilosUsedStringGroupsActions $actions Records first use
 */
final class HilosUsedStringGroups extends RtCollection
{
    /**
     * @return StateHilosUsedStringGroups Backing first-use records
     * @throws RtActionsStateCollectionNullException When the backing collection is unavailable
     * @throws RtCollectionNotReadableException When the collection is unreadable
     */
    public function getStateCollection(): StateHilosUsedStringGroups
    {
        /** @var StateHilosUsedStringGroups */
        return parent::getStateCollection();
    }

    /**
     * @param mixed $offset Catalog group key
     * @return ?HilosUsedStringGroup First-use record if present
     * @throws RtActionsStateCollectionNullException When the backing collection is unavailable
     * @throws RtCollectionNotReadableException When the key is unreadable
     */
    public function offsetGet(mixed $offset): ?HilosUsedStringGroup
    {
        return parent::offsetGet($offset);
    }

    /**
     * @param RtState $state Backing first-use record
     * @return HilosUsedStringGroup Read-only view
     */
    protected function createRtItem(RtState $state): HilosUsedStringGroup
    {
        /** @var StateHilosUsedStringGroup $state */
        return new HilosUsedStringGroup($state);
    }
}
