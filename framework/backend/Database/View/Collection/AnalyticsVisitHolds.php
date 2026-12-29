<?php

declare(strict_types=1);

namespace Hilos\Database\View\Collection;

use Generator;
use Hilos\Database\Actions\Collection\AnalyticsVisitHoldsActions;
use Hilos\Database\DatabaseException;
use Hilos\Database\Exception\DatabaseConnectionException;
use Hilos\Database\Exception\DatabaseParamsException;
use Hilos\Database\Exception\DatabaseRuntimeException;
use Hilos\Database\Exception\NamedDatabaseException;
use Hilos\Database\Object\Collection\AnalyticsVisitHolds as ObjectAnalyticsVisitHolds;
use Hilos\Database\View\Item\AnalyticsVisitHold;
use Hilos\HilosException;

/**
 * Array access uses the persisted primary id.
 *
 * @extends DbCollection<AnalyticsVisitHold, ObjectAnalyticsVisitHolds>
 * @method ObjectAnalyticsVisitHolds|null getObjectCollection()
 * @method AnalyticsVisitHold|null first()
 * @method AnalyticsVisitHold|null last()
 * @method AnalyticsVisitHold offsetGet(mixed $offset)
 * @property-read AnalyticsVisitHoldsActions $actions Storage writes
 */
class AnalyticsVisitHolds extends DbCollection
{
    public const string DB_ITEM_CLASS = AnalyticsVisitHold::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectAnalyticsVisitHolds::class;

    /**
     * @param int $visitNo Retained business number
     * @param int $generation Generation accepted by the reader in this snapshot
     * @return bool Whether a visible session version carries a hold for the number
     * @throws DatabaseException When the collection has no database binding
     * @throws NamedDatabaseException When the physical schema cannot be resolved
     * @throws DatabaseConnectionException When the database is disconnected
     * @throws DatabaseParamsException When parameters cannot be bound
     * @throws DatabaseRuntimeException When the hold cannot be read
     */
    public function hasPublishedHold(int $visitNo, int $generation): bool
    {
        return $this->objectCollection->hasPublishedHold($visitNo, $generation);
    }

    /**
     * @param int $snapshotId Session version
     * @return Generator<int, AnalyticsVisitHold> Rows in hold id order, read in bounded pages
     * @throws HilosException When the selection or binding fails
     */
    public function forSnapshot(int $snapshotId): Generator
    {
        foreach ($this->objectCollection->forSnapshot($snapshotId) as $object) {
            yield $this->createDbItem($object);
        }
    }
}
