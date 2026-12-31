<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Collection;

use Generator;
use Hilos\Core\Analytics\AnalyticsActionActorKind;
use Hilos\Core\Analytics\AnalyticsVisitCount;
use Hilos\Core\Analytics\AnalyticsVisitPerson;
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
    private const string PERSON_MOMENT_SQL = 'people.last_present_ts';
    private const string PERSON_NUMBER_SQL = 'people.user_id';
    private const string PERSON_SQL = 'r.participant_kind IN (?, ?) AND r.user_id BETWEEN 1 AND ?';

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
        if ($startTs !== null) {
            $params = [$generation, $generation];
            $ambiguousPeriod = self::ambiguousPeriodSql($startTs, $asOfTs, $coveredThroughTs, $params);
            $ambiguous = Database::sql(
                "SELECT 1 {$published} AND {$ambiguousPeriod} LIMIT 1",
                $params,
                index: $binding->connectionIndex,
            )->row();
            if ($ambiguous !== null) {
                return null;
            }
        }

        $params = [$generation, $generation];
        $inPeriod = self::periodWhereSql($startTs, $asOfTs, $coveredThroughTs, $params);
        $count = self::probeCount($binding, "{$published} AND {$inPeriod}", $params);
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
        yield from $this->visitWindow($binding, "{$published} AND {$inPeriod}", $params, $order, $anchor, $direction, $take, $skip);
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
     * @param int $generation Accepted publication in the current snapshot
     * @param int $userId Confirmed actor of the visits
     * @return AnalyticsVisitCount Bounded count of the actor's proven visits over all time
     * @throws HilosException When the selection or binding fails
     */
    public function personVisitCount(int $generation, int $userId): AnalyticsVisitCount
    {
        $binding = $this->getDatabase() ?? throw new DatabaseException('Person visit totals require a database-backed collection.');
        $count = self::probeCount($binding, $this->personVisitsSql($binding), [...self::personParams($generation), $userId]);
        return new AnalyticsVisitCount(min($count, TableConstants::COUNT_CEILING), $count <= TableConstants::COUNT_CEILING);
    }

    /**
     * @param int $generation Accepted publication in the current snapshot
     * @param int $userId Confirmed actor of the visits
     * @param AnalyticsWindowOrder $order Canonical order
     * @param ?AnalyticsWindowAnchor $anchor Strict boundary, or null for an edge
     * @param TableAnchorDirection $direction Side of the boundary to read
     * @param int $take Validated maximum number of rows
     * @param int $skip Bounded offset from the requested edge for an exact page
     * @return Generator<int, ObjectAnalyticsVisitRecord> Visits in canonical order, keyed by their possibly repeated session ids
     * @throws HilosException When the selection, binding or row mapping fails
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
        $binding = $this->getDatabase() ?? throw new DatabaseException('Person visit windows require a database-backed collection.');
        yield from $this->visitWindow(
            $binding, $this->personVisitsSql($binding), [...self::personParams($generation), $userId], $order, $anchor, $direction, $take, $skip,
        );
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
        $binding = $this->getDatabase() ?? throw new DatabaseException('Person visit positions require a database-backed collection.');
        $params = [...self::personParams($generation), $userId];
        $selection = $this->personVisitsSql($binding);
        $prefix = AnalyticsWindowSql::anchorClause(self::MOMENT_SQL, self::NUMBER_SQL, $order, $first, TableAnchorDirection::Before, $params);
        return self::probeCount($binding, $selection . $prefix, $params);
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
        $binding = $this->getDatabase() ?? throw new DatabaseException('People totals require a database-backed collection.');
        $params = self::personParams($generation);
        $published = $this->publishedRecordsSql($binding);
        $person = self::PERSON_SQL;
        $inPeriod = self::periodWhereSql($startTs, $asOfTs, $coveredThroughTs, $params);
        $people = "{$published} AND {$person} AND {$inPeriod}";
        if ($userIds !== null) {
            $keys = implode(', ', array_fill(0, count($userIds), '?'));
            $people .= " AND r.user_id IN ({$keys})";
            array_push($params, ...$userIds);
        }

        return self::probeCount($binding, "{$people} GROUP BY r.user_id", $params);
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
        $binding = $this->getDatabase() ?? throw new DatabaseException('Disputed people require a database-backed collection.');
        $params = self::personParams($generation);
        $published = $this->publishedRecordsSql($binding);
        $person = self::PERSON_SQL;
        $ambiguous = self::ambiguousPeriodSql($startTs, $asOfTs, $coveredThroughTs, $params);
        $rows = Database::sql(
            "SELECT DISTINCT r.user_id {$published} AND {$person} AND {$ambiguous}",
            $params,
            index: $binding->connectionIndex,
        )->rows();
        $people = [];
        foreach ($rows as $row) {
            $people[(int)$row['user_id']] = true;
        }

        return $people;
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
        $binding = $this->getDatabase() ?? throw new DatabaseException('People windows require a database-backed collection.');
        $params = self::personParams($generation);
        $people = $this->periodPeopleSql($binding, $startTs, $asOfTs, $coveredThroughTs, $params);
        $cursor = AnalyticsWindowSql::anchorClause(self::PERSON_MOMENT_SQL, self::PERSON_NUMBER_SQL, $order, $anchor, $direction, $params);
        $sqlOrder = AnalyticsWindowSql::orderBy(self::PERSON_MOMENT_SQL, self::PERSON_NUMBER_SQL, $order, $direction);
        $rows = Database::sql(
            "SELECT people.* {$people} WHERE 1 = 1{$cursor} ORDER BY {$sqlOrder} LIMIT ? OFFSET ?",
            [...$params, $take, $skip],
            index: $binding->connectionIndex,
        )->rows();
        if ($direction === TableAnchorDirection::Before) {
            $rows = array_reverse($rows);
        }

        foreach ($rows as $row) {
            yield new AnalyticsVisitPerson((int)$row['user_id'], (int)$row['visit_count'], (int)$row['last_present_ts']);
        }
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
        $binding = $this->getDatabase() ?? throw new DatabaseException('People positions require a database-backed collection.');
        $params = self::personParams($generation);
        $people = $this->periodPeopleSql($binding, $startTs, $asOfTs, $coveredThroughTs, $params);
        $prefix = AnalyticsWindowSql::anchorClause(
            self::PERSON_MOMENT_SQL, self::PERSON_NUMBER_SQL, $order, $first, TableAnchorDirection::Before, $params,
        );

        return self::probeCount($binding, "{$people} WHERE 1 = 1{$prefix}", $params);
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
     * @param AnalyticsWindowOrder $order Canonical order
     * @param ?AnalyticsWindowAnchor $anchor Strict boundary, or null for an edge
     * @param TableAnchorDirection $direction Side of the boundary to read
     * @param int $take Validated maximum number of rows
     * @param int $skip Bounded offset from the requested edge for an exact page
     * @return Generator<int, ObjectAnalyticsVisitRecord> Visits in canonical order, keyed by their possibly repeated session ids
     * @throws HilosException When the selection, anchor or row mapping fails
     */
    private function visitWindow(
        DatabaseBinding $binding,
        string $selection,
        array $params,
        AnalyticsWindowOrder $order,
        ?AnalyticsWindowAnchor $anchor,
        TableAnchorDirection $direction,
        int $take,
        int $skip,
    ): Generator {
        $cursor = AnalyticsWindowSql::anchorClause(self::MOMENT_SQL, self::NUMBER_SQL, $order, $anchor, $direction, $params);
        $sqlOrder = AnalyticsWindowSql::orderBy(self::MOMENT_SQL, self::NUMBER_SQL, $order, $direction);
        $rows = Database::sql(
            "SELECT r.*, s.browser_session_id {$selection}{$cursor} ORDER BY {$sqlOrder} LIMIT ? OFFSET ?",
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
     * @param DatabaseBinding $binding Binding of the mounted record collection
     * @return string Visible records for one confirmed actor, with parameters from personParams() followed by the user id
     * @throws NamedDatabaseException When the physical schema cannot be resolved
     */
    private function personVisitsSql(DatabaseBinding $binding): string
    {
        return $this->publishedRecordsSql($binding) . ' AND ' . self::PERSON_SQL . ' AND r.user_id = ?';
    }

    /**
     * @param int $generation Accepted publication
     * @return list<int|string> Parameters for visibility and confirmed actors
     */
    private static function personParams(int $generation): array
    {
        return [
            $generation, $generation, AnalyticsActionActorKind::Account->value, AnalyticsActionActorKind::Takeover->value,
            AnalyticsVisitPerson::MAX_SAFE_USER_ID,
        ];
    }

    /**
     * @param DatabaseBinding $binding Binding of the mounted record collection
     * @param ?int $startTs Inclusive calendar start, null for all time
     * @param int $asOfTs Inclusive request cutoff
     * @param ?int $coveredThroughTs Published time coverage
     * @param list<int|string|null> $params Parameters already bound for visibility and confirmed actors
     * @return string Grouped projection before the anchor, order and limit
     * @throws NamedDatabaseException When the physical schema cannot be resolved
     */
    private function periodPeopleSql(
        DatabaseBinding $binding,
        ?int $startTs,
        int $asOfTs,
        ?int $coveredThroughTs,
        array &$params,
    ): string {
        $published = $this->publishedRecordsSql($binding);
        $person = self::PERSON_SQL;
        $inPeriod = self::periodWhereSql($startTs, $asOfTs, $coveredThroughTs, $params);

        return "FROM (SELECT r.user_id, COUNT(*) AS visit_count, MAX(r.last_present_ts) AS last_present_ts
                 {$published} AND {$person} AND {$inPeriod} GROUP BY r.user_id) people";
    }

    /**
     * @param int $startTs Inclusive calendar start
     * @param int $asOfTs Inclusive request cutoff
     * @param ?int $coveredThroughTs Published time coverage
     * @param list<int|string|null> $params SQL parameters extended by the interval predicate
     * @return string Possible membership without proof of an intersection
     */
    private static function ambiguousPeriodSql(int $startTs, int $asOfTs, ?int $coveredThroughTs, array &$params): string
    {
        array_push($params, $asOfTs, ObjectAnalyticsVisitRecord::END_LIVE, ObjectAnalyticsVisitRecord::END_UNCERTAIN, $startTs);
        $inPeriod = self::periodWhereSql($startTs, $asOfTs, $coveredThroughTs, $params);
        return "r.started_ts <= ? AND r.end_kind IN (?, ?) AND (r.ended_by_ts IS NULL OR r.ended_by_ts >= ?)
                AND NOT ({$inPeriod})";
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
