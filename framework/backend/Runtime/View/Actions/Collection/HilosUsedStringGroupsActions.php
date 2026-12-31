<?php

declare(strict_types=1);

namespace Hilos\Runtime\View\Actions\Collection;

use Hilos\Core\Source\Exception\SourceChangeSubscriberException;
use Hilos\HilosException;
use Hilos\Runtime\Exception\Actions\RtActionsCollectionNameNullException;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;
use Hilos\Runtime\Exception\RtWriteBackpressureException;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;
use Hilos\Runtime\State\Collection\HilosUsedStringGroups as StateHilosUsedStringGroups;
use Hilos\Runtime\State\Item\HilosUsedStringGroup as StateHilosUsedStringGroup;
use Hilos\Runtime\View\Collection\HilosUsedStringGroups;
use Hilos\Runtime\View\Item\HilosUsedStringGroup;

/**
 * @extends RtActions<HilosUsedStringGroup, HilosUsedStringGroups, StateHilosUsedStringGroups>
 * @property-read StateHilosUsedStringGroups $stateCollection Backing first-use records
 */
final class HilosUsedStringGroupsActions extends RtActions
{
    /**
     * Records first use once per group. The caller must own the collection even on a repeat.
     *
     * @param string $groupKey Catalog group key without the subscription prefix
     * @throws RtActionsCollectionNameNullException When the collection has no name
     * @throws RtActionsStateCollectionNullException When the backing collection is unavailable
     * @throws RtCollectionNotReadableException When the collection is unreadable
     * @throws RtTruthSourceWriteNotAllowedException When the caller does not own the write
     * @throws RtWriteBackpressureException When the ordinary RT queue refuses the write before insertion
     * @throws SourceChangeSubscriberException When a subscriber fails after insertion
     * @throws HilosException When preparing the record or its sync operation fails
     */
    public function markUsed(string $groupKey): void
    {
        $this->ensureCanWrite();
        if ($this->stateCollection->get($groupKey) !== null) {
            return;
        }

        $this->addStateToCollection(StateHilosUsedStringGroup::create($groupKey));
    }
}
