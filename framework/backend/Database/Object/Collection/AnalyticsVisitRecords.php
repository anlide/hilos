<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Collection;

use Generator;
use Hilos\Core\Analytics\AnalyticsVisitCount;
use Hilos\Core\Analytics\AnalyticsWindowAnchor;
use Hilos\Core\Analytics\AnalyticsWindowOrder;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Table\TableAnchorDirection;
use Hilos\Core\Table\TableConstants;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseBinding;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Collection\AnalyticsVisitRecords as EntityAnalyticsVisitRecords;
use Hilos\Database\Entity\Item\AnalyticsVisitSnapshot as EntityAnalyticsVisitSnapshot;
use Hilos\Database\Exception\DatabaseConnectionException;
use Hilos\Database\Exception\DatabaseParamsException;
use Hilos\Database\Exception\DatabaseRuntimeException;
use Hilos\Database\Exception\NamedDatabaseException;
use Hilos\Database\Object\AnalyticsWindowSql;
use Hilos\Database\Object\Item\AnalyticsVisitRecord as ObjectAnalyticsVisitRecord;
use Hilos\Database\Object\Objects;
use Hilos\HilosException;

/**
 * @extends Objects<ObjectAnalyticsVisitRecord>
 * @method ObjectAnalyticsVisitRecord|null first()
 * @method ObjectAnalyticsVisitRecord|null last()
 * @method ObjectAnalyticsVisitRecord|null get(int|string $key)
 * @method ObjectAnalyticsVisitRecord|null offsetGet(mixed $offset)
 */
class AnalyticsVisitRecords extends Objects
{
    public const string OBJECT_CLASS = ObjectAnalyticsVisitRecord::class;
    public const string ENTITY_COLLECTION_CLASS = EntityAnalyticsVisitRecords::class;
    public const string COLLECTION_KEY = HilosDbContext::analyticsVisitRecords;
    public const bool CACHE_ROWS = false;

    private const string MOMENT_SQL = 'r.last_present_ts';
    private const string NUMBER_SQL = 'r.visit_no';

    private const string VISIBLE_SESSION_SQL = 's.browser_session_id IS NOT NULL
        AND s.from_generation <= ? AND (s.until_generation IS NULL OR s.until_generation > ?)';

    private const string PROVEN_END_SQL = 'CASE r.end_kind
        WHEN ? THEN GREATEST(r.last_present_ts, COALESCE(?, r.last_present_ts))
        WHEN ? THEN r.last_present_ts
        ELSE r.ended_ts END >= ?';

    /**
     * @param int $visitNo Published business number
     * @param int $generation Generation accepted by the reader in this snapshot
     * @return ?ObjectAnalyticsVisitRecord The visible record, or null if the number has no visible version
     * @throws HilosException When the selection, binding or row mapping fails
     */
    public function findPublishedByVisitNo(int $visitNo, int $generation): ?ObjectAnalyticsVisitRecord
    {
        $binding = $this->getDatabase() ?? throw new DatabaseException('Visit lookup requires a database-backed collection.');
        $published = $this->publishedRecordsSql($binding);
        $rows = Database::sql(
            "SELECT r.* {$published} AND r.visit_no = ? LIMIT 2",
            [$generation, $generation, $visitNo],
            index: $binding->connectionIndex,
        )->rows();
        if (isset($rows[1])) {
            throw new ValidationException('Multiple visible records for one visit number.');
        }

        return $rows === [] ? null : static::OBJECT_CLASS::fromEntity(static::entityClass()::fromRow($rows[0]));
    }

    /**
     * A session can carry either flag even when its visible version has no visit records.
     *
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
        $binding = $this->getDatabase() ?? throw new DatabaseException('Visit flags require a database-backed collection.');
        $snapshots = $binding->getSqlTableName(EntityAnalyticsVisitSnapshot::_table);
        $row = Database::sql(
            "SELECT COALESCE(MAX(s.incomplete), 0) AS incomplete, COALESCE(MAX(s.undecided), 0) AS undecided
             FROM {$snapshots} s WHERE " . self::VISIBLE_SESSION_SQL,
            [$generation, $generation],
            index: $binding->connectionIndex,
        )->row() ?? throw new DatabaseException('Visit publication flags returned no row.');
        return [(bool)$row['incomplete'], (bool)$row['undecided']];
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
        $binding = $this->getDatabase() ?? throw new DatabaseException('Visit totals require a database-backed collection.');
        $published = $this->publishedRecordsSql($binding);
        $periodParams = [];
        $inPeriod = self::periodWhereSql($startTs, $asOfTs, $coveredThroughTs, $periodParams);
        if ($startTs !== null) {
            $ambiguous = Database::sql(
                "SELECT 1 {$published} AND r.started_ts <= ?
                 AND r.end_kind IN (?, ?) AND (r.ended_by_ts IS NULL OR r.ended_by_ts >= ?)
                 AND NOT ({$inPeriod}) LIMIT 1",
                [
                    $generation, $generation, $asOfTs,
                    ObjectAnalyticsVisitRecord::END_LIVE, ObjectAnalyticsVisitRecord::END_UNCERTAIN, $startTs,
                    ...$periodParams,
                ],
                index: $binding->connectionIndex,
            )->row();
            if ($ambiguous !== null) {
                return null;
            }
        }

        $count = self::probeCount($binding, "{$published} AND {$inPeriod}", [$generation, $generation, ...$periodParams]);
        return new AnalyticsVisitCount(min($count, TableConstants::COUNT_CEILING), $count <= TableConstants::COUNT_CEILING);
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
     * @return Generator<int, ObjectAnalyticsVisitRecord> Visits in canonical order, keyed by their possibly repeated session ids
     * @throws HilosException When the selection, binding or row mapping fails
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
        $binding = $this->getDatabase() ?? throw new DatabaseException('Visit windows require a database-backed collection.');
        $published = $this->publishedRecordsSql($binding);
        $params = [$generation, $generation];
        $inPeriod = self::periodWhereSql($startTs, $asOfTs, $coveredThroughTs, $params);
        $cursor = AnalyticsWindowSql::anchorClause(self::MOMENT_SQL, self::NUMBER_SQL, $order, $anchor, $direction, $params);
        $sqlOrder = AnalyticsWindowSql::orderBy(self::MOMENT_SQL, self::NUMBER_SQL, $order, $direction);
        $rows = Database::sql(
            "SELECT r.*, s.browser_session_id {$published} AND {$inPeriod}{$cursor} ORDER BY {$sqlOrder} LIMIT ? OFFSET ?",
            [...$params, $take, $skip],
            index: $binding->connectionIndex,
        )->rows();
        if ($direction === TableAnchorDirection::Before) {
            $rows = array_reverse($rows);
        }
        foreach ($rows as $row) {
            $sessionId = (int)$row['browser_session_id'];
            unset($row['browser_session_id']);
            yield $sessionId => static::OBJECT_CLASS::fromEntity(static::entityClass()::fromRow($row));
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
        $binding = $this->getDatabase() ?? throw new DatabaseException('Visit position requires a database-backed collection.');
        $published = $this->publishedRecordsSql($binding);
        $params = [$generation, $generation];
        $inPeriod = self::periodWhereSql($startTs, $asOfTs, $coveredThroughTs, $params);
        $prefix = AnalyticsWindowSql::anchorClause(self::MOMENT_SQL, self::NUMBER_SQL, $order, $first, TableAnchorDirection::Before, $params);
        return self::probeCount($binding, "{$published} AND {$inPeriod}{$prefix}", $params);
    }

    /**
     * @param int $snapshotId Persisted snapshot row
     * @return Generator<int, ObjectAnalyticsVisitRecord> Rows in visit no order, read in bounded pages
     * @throws HilosException When the selection or binding fails
     */
    public function forSnapshot(int $snapshotId): Generator
    {
        $after = 0;
        do {
            $page = static::entityClass()::get( // fresh-sql: uncached snapshot children require a bounded cursor.
                '`snapshot_id` = ? AND `visit_no` > ?',
                [$snapshotId, $after],
                '`visit_no` ASC',
                AnalyticsVisitSnapshots::PAGE_ROWS,
            );
            foreach ($page as $entity) {
                $after = $entity->visit_no;
                yield static::OBJECT_CLASS::fromEntity($entity);
            }
        } while (count($page) === AnalyticsVisitSnapshots::PAGE_ROWS);
    }

    /**
     * @param DatabaseBinding $binding Binding of the mounted record collection
     * @param string $selection Joined source and predicates for the matching visits
     * @param list<int|string|null> $params Bound parameters for the selection
     * @return int Count capped at the ceiling plus one
     * @throws DatabaseException When the count is missing
     * @throws DatabaseConnectionException When the database is disconnected
     * @throws DatabaseParamsException When parameters cannot be bound
     * @throws DatabaseRuntimeException When the count cannot be read
     */
    private static function probeCount(DatabaseBinding $binding, string $selection, array $params): int
    {
        $limit = TableConstants::COUNT_CEILING + 1;
        return (int)(Database::sql(
            "SELECT COUNT(*) AS total_count FROM (SELECT 1 {$selection} LIMIT {$limit}) capped",
            $params,
            index: $binding->connectionIndex,
        )->field('total_count') ?? throw new DatabaseException('Visit period count returned no row.'));
    }

    /**
     * @param ?int $startTs Inclusive calendar start, null for all time
     * @param int $asOfTs Inclusive request cutoff
     * @param ?int $coveredThroughTs Published time coverage
     * @param list<int|string|null> $params SQL parameters extended by the interval predicate
     * @return string Proven membership only, independent of order or window
     */
    private static function periodWhereSql(?int $startTs, int $asOfTs, ?int $coveredThroughTs, array &$params): string
    {
        $params[] = $asOfTs;
        if ($startTs === null) {
            return 'r.started_ts <= ?';
        }

        $coveredAtRequest = $coveredThroughTs === null ? null : min($asOfTs, $coveredThroughTs);
        array_push($params, ObjectAnalyticsVisitRecord::END_LIVE, $coveredAtRequest, ObjectAnalyticsVisitRecord::END_UNCERTAIN, $startTs);
        return 'r.started_ts <= ? AND ' . self::PROVEN_END_SQL;
    }

    /**
     * @param DatabaseBinding $binding Binding of the mounted record collection
     * @return string Records of visible session versions, bound by generation twice
     * @throws NamedDatabaseException When the physical schema cannot be resolved
     */
    private function publishedRecordsSql(DatabaseBinding $binding): string
    {
        $records = $binding->getSqlTableName($this->getTableName());
        $snapshots = $binding->getSqlTableName(EntityAnalyticsVisitSnapshot::_table);
        return "FROM {$records} r JOIN {$snapshots} s ON s.id = r.snapshot_id WHERE " . self::VISIBLE_SESSION_SQL;
    }
}
