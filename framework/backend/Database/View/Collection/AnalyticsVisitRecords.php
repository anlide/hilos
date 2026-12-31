<?php

declare(strict_types=1);

namespace Hilos\Database\View\Collection;

use Generator;
use Hilos\Core\Analytics\AnalyticsVisitCount;
use Hilos\Core\Analytics\AnalyticsVisitPerson;
use Hilos\Core\Analytics\AnalyticsWindowAnchor;
use Hilos\Core\Analytics\AnalyticsWindowOrder;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Table\TableAnchorDirection;
use Hilos\Database\Actions\Collection\AnalyticsVisitRecordsActions;
use Hilos\Database\DatabaseException;
use Hilos\Database\Exception\DatabaseConnectionException;
use Hilos\Database\Exception\DatabaseParamsException;
use Hilos\Database\Exception\DatabaseRuntimeException;
use Hilos\Database\Exception\NamedDatabaseException;
use Hilos\Database\Object\Collection\AnalyticsVisitRecords as ObjectAnalyticsVisitRecords;
use Hilos\Database\View\Item\AnalyticsVisitRecord;
use Hilos\HilosException;

/**
 * Array access uses the persisted primary id.
 *
 * @extends DbCollection<AnalyticsVisitRecord, ObjectAnalyticsVisitRecords>
 * @method ObjectAnalyticsVisitRecords|null getObjectCollection()
 * @method AnalyticsVisitRecord|null first()
 * @method AnalyticsVisitRecord|null last()
 * @method AnalyticsVisitRecord offsetGet(mixed $offset)
 * @property-read AnalyticsVisitRecordsActions $actions Storage writes
 */
class AnalyticsVisitRecords extends DbCollection
{
    public const string DB_ITEM_CLASS = AnalyticsVisitRecord::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectAnalyticsVisitRecords::class;

    /**
     * @param int $visitNo Published business number
     * @param int $generation Generation accepted by the reader in this snapshot
     * @return ?AnalyticsVisitRecord The visible record, or null if the number has no visible version
     * @throws HilosException When the selection or binding fails
     */
    public function findPublishedByVisitNo(int $visitNo, int $generation): ?AnalyticsVisitRecord
    {
        $record = $this->objectCollection->findPublishedByVisitNo($visitNo, $generation);
        return $record === null ? null : $this->createDbItem($record);
    }

    /**
     * @param int $generation Accepted publication
     * @return array{bool, bool} Incomplete evidence and omitted disputed visits, respectively
     * @throws DatabaseException When the collection has no database binding
     * @throws NamedDatabaseException When the physical schema cannot be resolved
     * @throws DatabaseConnectionException When the database is disconnected
     * @throws DatabaseParamsException When parameters cannot be bound
     * @throws DatabaseRuntimeException When the flags cannot be read
     */
    public function publicationFlags(int $generation): array
    {
        return $this->objectCollection->publicationFlags($generation);
    }

    /**
     * @param int $generation Accepted publication whose session versions have no omitted disputed visits
     * @param ?int $startTs Inclusive calendar start in epoch milliseconds, or null for all time
     * @param int $asOfTs Inclusive request cutoff in epoch milliseconds
     * @param ?int $coveredThroughTs Published time coverage in epoch milliseconds
     * @return ?AnalyticsVisitCount Bounded total, or null if an end can change period membership
     * @throws DatabaseException When the binding or count is missing
     * @throws NamedDatabaseException When the physical schema cannot be resolved
     * @throws DatabaseConnectionException When the database is disconnected
     * @throws DatabaseParamsException When parameters cannot be bound
     * @throws DatabaseRuntimeException When the period cannot be read
     */
    public function periodCount(int $generation, ?int $startTs, int $asOfTs, ?int $coveredThroughTs): ?AnalyticsVisitCount
    {
        return $this->objectCollection->periodCount($generation, $startTs, $asOfTs, $coveredThroughTs);
    }

    /**
     * @param int $generation Accepted publication in the current snapshot
     * @param ?int $startTs Inclusive calendar start, null for all time
     * @param int $asOfTs Inclusive request cutoff
     * @param ?int $coveredThroughTs Published time coverage
     * @param AnalyticsWindowOrder $order Canonical order
     * @param ?AnalyticsWindowAnchor $anchor Strict boundary, or null for an edge
     * @param TableAnchorDirection $direction Side of the boundary to read
     * @param int $take Validated maximum number of rows
     * @param int $skip Bounded offset from the requested edge for an exact page
     * @return Generator<int, AnalyticsVisitRecord> Visits in canonical order, keyed by their possibly repeated session ids
     * @throws HilosException When the selection, binding or row mapping fails
     * @throws LogicException When the View is misconfigured
     * @throws InvalidArgumentException When an Object cannot be represented by the View
     */
    public function periodWindow(
        int $generation,
        ?int $startTs,
        int $asOfTs,
        ?int $coveredThroughTs,
        AnalyticsWindowOrder $order,
        ?AnalyticsWindowAnchor $anchor,
        TableAnchorDirection $direction,
        int $take,
        int $skip,
    ): Generator {
        foreach ($this->objectCollection->periodWindow(
            $generation, $startTs, $asOfTs, $coveredThroughTs, $order, $anchor, $direction, $take, $skip,
        ) as $sessionId => $object) {
            yield $sessionId => $this->createDbItem($object);
        }
    }

    /**
     * @param int $generation Accepted publication in the current snapshot
     * @param ?int $startTs Inclusive calendar start, null for all time
     * @param int $asOfTs Inclusive request cutoff
     * @param ?int $coveredThroughTs Published time coverage
     * @param AnalyticsWindowOrder $order Canonical order
     * @param AnalyticsWindowAnchor $first First visit of the window in that order
     * @return int Proven matches before the first visit, probed through the ceiling plus one
     * @throws DatabaseException When the binding or count is missing
     * @throws NamedDatabaseException When the physical schema cannot be resolved
     * @throws InvalidArgumentException When a time anchor has no moment
     * @throws DatabaseConnectionException When the database is disconnected
     * @throws DatabaseParamsException When parameters cannot be bound
     * @throws DatabaseRuntimeException When the position cannot be read
     */
    public function periodRowsBefore(
        int $generation,
        ?int $startTs,
        int $asOfTs,
        ?int $coveredThroughTs,
        AnalyticsWindowOrder $order,
        AnalyticsWindowAnchor $first,
    ): int {
        return $this->objectCollection->periodRowsBefore($generation, $startTs, $asOfTs, $coveredThroughTs, $order, $first);
    }

    /**
     * @param int $generation Accepted publication in the current snapshot
     * @param int $userId Confirmed actor of the visits
     * @return AnalyticsVisitCount Bounded count of the actor's proven visits over all time
     * @throws HilosException When the selection or binding fails
     */
    public function personVisitCount(int $generation, int $userId): AnalyticsVisitCount
    {
        return $this->objectCollection->personVisitCount($generation, $userId);
    }

    /**
     * @param int $generation Accepted publication in the current snapshot
     * @param int $userId Confirmed actor of the visits
     * @param AnalyticsWindowOrder $order Canonical order
     * @param ?AnalyticsWindowAnchor $anchor Strict boundary, or null for an edge
     * @param TableAnchorDirection $direction Side of the boundary to read
     * @param int $take Validated maximum number of rows
     * @param int $skip Bounded offset from the requested edge for an exact page
     * @return Generator<int, AnalyticsVisitRecord> Visits in canonical order, keyed by their possibly repeated session ids
     * @throws HilosException When the selection, binding or row mapping fails
     * @throws LogicException When the View is misconfigured
     * @throws InvalidArgumentException When an Object cannot be represented by the View
     */
    public function personVisitWindow(
        int $generation,
        int $userId,
        AnalyticsWindowOrder $order,
        ?AnalyticsWindowAnchor $anchor,
        TableAnchorDirection $direction,
        int $take,
        int $skip,
    ): Generator {
        foreach ($this->objectCollection->personVisitWindow(
            $generation, $userId, $order, $anchor, $direction, $take, $skip,
        ) as $sessionId => $object) {
            yield $sessionId => $this->createDbItem($object);
        }
    }

    /**
     * @param int $generation Accepted publication in the current snapshot
     * @param int $userId Confirmed actor of the visits
     * @param AnalyticsWindowOrder $order Canonical order
     * @param AnalyticsWindowAnchor $first First visit of the window in that order
     * @return int Proven matches before the first visit, probed through the ceiling plus one
     * @throws HilosException When the selection, anchor or binding fails
     */
    public function personVisitRowsBefore(int $generation, int $userId, AnalyticsWindowOrder $order, AnalyticsWindowAnchor $first): int
    {
        return $this->objectCollection->personVisitRowsBefore($generation, $userId, $order, $first);
    }

    /**
     * @param int $generation Accepted publication in the current snapshot
     * @param ?int $startTs Inclusive calendar start, null for all time
     * @param int $asOfTs Inclusive request cutoff
     * @param ?int $coveredThroughTs Published time coverage
     * @param ?non-empty-list<int> $userIds Restrict the count to one batch of affected people, or count everyone
     * @return int Proven people, probed through the ceiling plus one
     * @throws HilosException When the selection or binding fails
     */
    public function periodPeopleCount(
        int $generation,
        ?int $startTs,
        int $asOfTs,
        ?int $coveredThroughTs,
        ?array $userIds = null,
    ): int {
        return $this->objectCollection->periodPeopleCount($generation, $startTs, $asOfTs, $coveredThroughTs, $userIds);
    }

    /**
     * @param int $generation Accepted publication in the current snapshot
     * @param int $startTs Inclusive calendar start
     * @param int $asOfTs Inclusive request cutoff
     * @param ?int $coveredThroughTs Published time coverage
     * @return array<int, true> Actors with a record that could intersect the period
     * @throws HilosException When the selection or binding fails
     */
    public function ambiguousPeriodPeople(int $generation, int $startTs, int $asOfTs, ?int $coveredThroughTs): array
    {
        return $this->objectCollection->ambiguousPeriodPeople($generation, $startTs, $asOfTs, $coveredThroughTs);
    }

    /**
     * @param int $generation Accepted publication in the current snapshot
     * @param ?int $startTs Inclusive calendar start, null for all time
     * @param int $asOfTs Inclusive request cutoff
     * @param ?int $coveredThroughTs Published time coverage
     * @param AnalyticsWindowOrder $order Canonical order
     * @param ?AnalyticsWindowAnchor $anchor Strict boundary, or null for an edge
     * @param TableAnchorDirection $direction Side of the boundary to read
     * @param int $take Validated maximum number of rows
     * @param int $skip Bounded offset from the requested edge for an exact page
     * @return Generator<int, AnalyticsVisitPerson> People and their proven visit counts in canonical order
     * @throws HilosException When the selection, anchor or binding fails
     */
    public function periodPeopleWindow(
        int $generation,
        ?int $startTs,
        int $asOfTs,
        ?int $coveredThroughTs,
        AnalyticsWindowOrder $order,
        ?AnalyticsWindowAnchor $anchor,
        TableAnchorDirection $direction,
        int $take,
        int $skip,
    ): Generator {
        yield from $this->objectCollection->periodPeopleWindow(
            $generation, $startTs, $asOfTs, $coveredThroughTs, $order, $anchor, $direction, $take, $skip,
        );
    }

    /**
     * @param int $generation Accepted publication in the current snapshot
     * @param ?int $startTs Inclusive calendar start, null for all time
     * @param int $asOfTs Inclusive request cutoff
     * @param ?int $coveredThroughTs Published time coverage
     * @param AnalyticsWindowOrder $order Canonical order
     * @param AnalyticsWindowAnchor $first First person of the window in that order
     * @return int Proven people before the first row, probed through the ceiling plus one
     * @throws HilosException When the selection, anchor or binding fails
     */
    public function periodPeopleRowsBefore(
        int $generation,
        ?int $startTs,
        int $asOfTs,
        ?int $coveredThroughTs,
        AnalyticsWindowOrder $order,
        AnalyticsWindowAnchor $first,
    ): int {
        return $this->objectCollection->periodPeopleRowsBefore($generation, $startTs, $asOfTs, $coveredThroughTs, $order, $first);
    }

    /**
     * @param int $snapshotId Persisted snapshot row
     * @return Generator<int, AnalyticsVisitRecord> Rows in visit no order, read in bounded pages
     * @throws HilosException When the selection or binding fails
     */
    public function forSnapshot(int $snapshotId): Generator
    {
        foreach ($this->objectCollection->forSnapshot($snapshotId) as $object) {
            yield $this->createDbItem($object);
        }
    }
}
