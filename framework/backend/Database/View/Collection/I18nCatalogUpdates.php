<?php

declare(strict_types=1);

namespace Hilos\Database\View\Collection;

use Hilos\Database\Actions\Collection\I18nCatalogUpdatesActions;
use Hilos\Database\Object\Collection\I18nCatalogUpdates as ObjectI18nCatalogUpdates;
use Hilos\Database\View\Item\I18nCatalogUpdate;
use Hilos\HilosException;

/**
 * Catalog update history keyed by the row's primary id.
 *
 * @extends DbCollection<I18nCatalogUpdate, ObjectI18nCatalogUpdates>
 * @property-read I18nCatalogUpdatesActions $actions
 * @method ObjectI18nCatalogUpdates|null getObjectCollection()
 * @method I18nCatalogUpdate|null first() First available View item
 * @method I18nCatalogUpdate|null last() Last available View item
 * @method I18nCatalogUpdate offsetGet(mixed $offset)
 */
class I18nCatalogUpdates extends DbCollection
{
    public const string DB_ITEM_CLASS = I18nCatalogUpdate::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectI18nCatalogUpdates::class;

    /**
     * The selection checks availability when walked.
     *
     * @return static Selection from the open external attempt scan
     * @throws HilosException When the scan, mirror repair, or wrapper creation fails
     */
    public function openAttempts(): static
    {
        $result = static::initEmpty();
        foreach ($this->objectCollection->openAttempts() as $id => $object) {
            $result->add($this->getOrCreateItemForLoadedObject($id, $object));
        }

        return $result;
    }

    /**
     * @internal Looks up a stored attempt independently of commit resolution through witnesses.
     * @param string $runId Unique run identifier of the attempt
     * @return ?I18nCatalogUpdate Stored attempt, including one already closed
     * @throws HilosException When the lookup, its transaction, or wrapper creation fails
     */
    public function attemptAfterOpenFailure(string $runId): ?I18nCatalogUpdate
    {
        $object = $this->objectCollection->attemptAfterOpenFailure($runId);

        return $object === null ? null : $this->getOrCreateItemForLoadedObject($object->getIdString(), $object);
    }

    /**
     * @return ?I18nCatalogUpdate Latest finished external attempt, with id breaking ties, or null
     * @throws HilosException When the query or wrapper creation fails
     */
    public function lastFinishedAttempt(): ?I18nCatalogUpdate
    {
        $object = $this->objectCollection->lastFinishedAttempt();

        return $object === null ? null : $this->getOrCreateItemForLoadedObject($object->getIdString(), $object);
    }

    /**
     * Catalog history entries can hold pending snapshots or be silently reloaded on PRIMARY.
     *
     * @return bool Always true so held history items validate availability and match the current Object
     */
    protected function validatesHeldItemsOnRead(): bool
    {
        return true;
    }
}
