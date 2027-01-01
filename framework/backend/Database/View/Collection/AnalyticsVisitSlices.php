<?php

declare(strict_types=1);

namespace Hilos\Database\View\Collection;

use Generator;
use Hilos\Core\Analytics\AnalyticsVisitSlicePosition;
use Hilos\Database\Actions\Collection\AnalyticsVisitSlicesActions;
use Hilos\Database\Object\Collection\AnalyticsVisitSlices as ObjectAnalyticsVisitSlices;
use Hilos\Database\View\Item\AnalyticsVisitSlice;
use Hilos\HilosException;

/**
 * Array access uses the persisted primary id.
 *
 * @extends DbCollection<AnalyticsVisitSlice, ObjectAnalyticsVisitSlices>
 * @method ObjectAnalyticsVisitSlices|null getObjectCollection()
 * @method AnalyticsVisitSlice|null first()
 * @method AnalyticsVisitSlice|null last()
 * @method AnalyticsVisitSlice offsetGet(mixed $offset)
 * @property-read AnalyticsVisitSlicesActions $actions Storage writes
 */
class AnalyticsVisitSlices extends DbCollection
{
    public const string DB_ITEM_CLASS = AnalyticsVisitSlice::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectAnalyticsVisitSlices::class;

    /**
     * @param int $snapshotId Session version
     * @return int Stored interval count in the caller's transaction
     * @throws HilosException When the count cannot be read
     */
    public function countForSnapshot(int $snapshotId): int
    {
        return $this->objectCollection->countForSnapshot($snapshotId);
    }

    /**
     * @param int $generation Generation of the accepted marker
     * @return bool Whether each visible session has one version with its exact declared interval count
     * @throws HilosException When the check cannot be read
     */
    public function hasCompleteVersions(int $generation): bool
    {
        return $this->objectCollection->hasCompleteVersions($generation);
    }

    /**
     * @param int $generation Generation verified in this snapshot
     * @param int $asOfTs Inclusive right edge
     * @param ?int $fromTs Inclusive left edge or null for a point
     * @param int $limit Requested rows before the lookahead
     * @param ?AnalyticsVisitSlicePosition $after Last returned key, null to start
     * @return Generator<int, AnalyticsVisitSlice> States and one lookahead in validity and id order, empty for an absent anchor
     * @throws HilosException When the selection or binding fails
     */
    public function publishedPage(
        int $generation, int $asOfTs, ?int $fromTs, int $limit, ?AnalyticsVisitSlicePosition $after,
    ): Generator {
        foreach ($this->objectCollection->publishedPage($generation, $asOfTs, $fromTs, $limit, $after) as $object) {
            yield $this->createDbItem($object);
        }
    }

    /**
     * @param int $snapshotId Session version
     * @return Generator<int, AnalyticsVisitSlice> Slices in sequence and validity order, read in bounded pages
     * @throws HilosException When the selection or binding fails
     */
    public function forSnapshot(int $snapshotId): Generator
    {
        foreach ($this->objectCollection->forSnapshot($snapshotId) as $object) {
            yield $this->createDbItem($object);
        }
    }
}
