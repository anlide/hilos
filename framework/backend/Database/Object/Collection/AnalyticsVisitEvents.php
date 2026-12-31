<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Collection;

use Generator;
use Hilos\Core\Analytics\AnalyticsSectionVisitEvent;
use Hilos\Core\Analytics\AnalyticsVisitCount;
use Hilos\Core\Analytics\AnalyticsVisitEventKind;
use Hilos\Core\Analytics\AnalyticsWindowAnchor;
use Hilos\Core\Analytics\AnalyticsWindowOrder;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Table\TableAnchorDirection;
use Hilos\Core\Table\TableConstants;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Collection\AnalyticsVisitEvents as EntityAnalyticsVisitEvents;
use Hilos\Database\Entity\Item\AnalyticsVisitRecord as EntityAnalyticsVisitRecord;
use Hilos\Database\Object\AnalyticsWindowSql;
use Hilos\Database\Object\Item\AnalyticsVisitEvent as ObjectAnalyticsVisitEvent;
use Hilos\Database\Object\Objects;
use Hilos\HilosException;

/**
 * @extends Objects<ObjectAnalyticsVisitEvent>
 * @method ObjectAnalyticsVisitEvent|null first()
 * @method ObjectAnalyticsVisitEvent|null last()
 * @method ObjectAnalyticsVisitEvent|null get(int|string $key)
 * @method ObjectAnalyticsVisitEvent|null offsetGet(mixed $offset)
 */
class AnalyticsVisitEvents extends Objects
{
    public const string OBJECT_CLASS = ObjectAnalyticsVisitEvent::class;
    public const string ENTITY_COLLECTION_CLASS = EntityAnalyticsVisitEvents::class;
    public const string COLLECTION_KEY = HilosDbContext::analyticsVisitEvents;
    public const bool CACHE_ROWS = false;

    private const string MOMENT_SQL = '`created_ts`';
    private const string NUMBER_SQL = '`position`';
    private const string RECORD_SQL = '`record_id` = ?';
    private const string DATABASE_REQUIRED = 'Visit event reads require a database-backed collection.';

    /**
     * @param int $recordId Persisted row of the readable visit version
     * @param AnalyticsWindowOrder $order Canonical order within the visit
     * @param ?AnalyticsWindowAnchor $anchor Strict boundary, or null for an edge
     * @param TableAnchorDirection $direction Side of the boundary to read
     * @param int $take Validated maximum number of rows
     * @param int $skip Bounded offset from the requested edge for an exact page
     * @return Generator<int, AnalyticsSectionVisitEvent> Scalar event projections in canonical order
     * @throws HilosException When the selection, binding or anchor is invalid or the read fails
     */
    public function eventWindow(
        int $recordId,
        AnalyticsWindowOrder $order,
        ?AnalyticsWindowAnchor $anchor,
        TableAnchorDirection $direction,
        int $take,
        int $skip,
    ): Generator {
        $binding = $this->getDatabase() ?? throw new DatabaseException(self::DATABASE_REQUIRED);
        $table = $binding->getSqlTableName($this->getTableName());
        $params = [$recordId];
        $cursor = AnalyticsWindowSql::anchorClause(self::MOMENT_SQL, self::NUMBER_SQL, $order, $anchor, $direction, $params);
        $sqlOrder = AnalyticsWindowSql::orderBy(self::MOMENT_SQL, self::NUMBER_SQL, $order, $direction);
        $where = self::RECORD_SQL . $cursor;
        $rows = Database::sql(
            "SELECT `position`, `created_ts`, `kind`, `page_name`, `action_name`
             FROM {$table} WHERE {$where} ORDER BY {$sqlOrder} LIMIT ? OFFSET ?",
            [...$params, $take, $skip],
            index: $binding->connectionIndex,
        )->rows();
        if ($direction === TableAnchorDirection::Before) {
            $rows = array_reverse($rows);
        }
        foreach ($rows as $row) {
            yield new AnalyticsSectionVisitEvent(
                (int)$row['position'], (int)$row['created_ts'], $row['kind'], $row['page_name'], $row['action_name'],
            );
        }
    }

    /**
     * @param int $recordId Persisted row of the readable visit version
     * @return AnalyticsVisitCount Bounded count of events for that record
     * @throws HilosException When the binding or count cannot be read
     */
    public function eventCount(int $recordId): AnalyticsVisitCount
    {
        $count = $this->probeCount('', [$recordId]);
        return new AnalyticsVisitCount(min($count, TableConstants::COUNT_CEILING), $count <= TableConstants::COUNT_CEILING);
    }

    /**
     * @param int $recordId Persisted row of the readable visit version
     * @param AnalyticsWindowOrder $order Canonical order within the visit
     * @param AnalyticsWindowAnchor $first Key of the first event in the window
     * @return int Events before the first row, probed through the ceiling plus one
     * @throws HilosException When the binding or anchor is invalid or the count cannot be read
     */
    public function eventRowsBefore(int $recordId, AnalyticsWindowOrder $order, AnalyticsWindowAnchor $first): int
    {
        $params = [$recordId];
        $prefix = AnalyticsWindowSql::anchorClause(self::MOMENT_SQL, self::NUMBER_SQL, $order, $first, TableAnchorDirection::Before, $params);
        return $this->probeCount($prefix, $params);
    }

    /**
     * @param int $snapshotId Persisted session version visible in the caller's publication
     * @param string ...$actionKeys Source attempt keys in lowercase hex from one action window
     * @return array<string, int> Proven visit number by source attempt key
     * @throws HilosException When an attempt belongs to multiple visits or the read fails
     */
    public function visitNumbers(int $snapshotId, string ...$actionKeys): array
    {
        if ($actionKeys === []) {
            return [];
        }

        $binding = $this->getDatabase() ?? throw new DatabaseException(self::DATABASE_REQUIRED);
        $events = $binding->getSqlTableName($this->getTableName());
        $records = EntityAnalyticsVisitRecord::getSqlTableName();
        $keys = implode(', ', array_fill(0, count($actionKeys), '?'));
        $rows = Database::sql(
            "SELECT DISTINCT e.`action_key`, r.`visit_no` FROM {$events} e
             JOIN {$records} r ON r.`id` = e.`record_id`
             WHERE r.`snapshot_id` = ? AND e.`kind` = ? AND e.`action_key` IN ({$keys})",
            [$snapshotId, AnalyticsVisitEventKind::Action->value, ...$actionKeys],
            index: $binding->connectionIndex,
        )->rows();

        $numbers = [];
        foreach ($rows as $row) {
            $key = $row['action_key'];
            if (isset($numbers[$key])) {
                throw new ValidationException('Multiple visits for one action in the selected session version.');
            }
            $numbers[$key] = (int)$row['visit_no'];
        }
        return $numbers;
    }

    /**
     * @param int $recordId Persisted record row
     * @return Generator<int, ObjectAnalyticsVisitEvent> Rows in position order, read in bounded pages
     * @throws HilosException When the selection or binding fails
     */
    public function forRecord(int $recordId): Generator
    {
        $after = 0;
        do {
            $page = static::entityClass()::get( // fresh-sql: uncached record children require a bounded cursor.
                '`record_id` = ? AND `position` > ?',
                [$recordId, $after],
                '`position` ASC',
                AnalyticsVisitSnapshots::PAGE_ROWS,
            );
            foreach ($page as $entity) {
                $after = $entity->position;
                yield static::OBJECT_CLASS::fromEntity($entity);
            }
        } while (count($page) === AnalyticsVisitSnapshots::PAGE_ROWS);
    }

    /**
     * @param string $prefix Strict prefix predicate from the window order, or empty for the total
     * @param list<int> $params Record id followed by any bound prefix values
     * @return int Count capped at the ceiling plus one
     * @throws HilosException When the binding or count cannot be read
     */
    private function probeCount(string $prefix, array $params): int
    {
        $binding = $this->getDatabase() ?? throw new DatabaseException(self::DATABASE_REQUIRED);
        $table = $binding->getSqlTableName($this->getTableName());
        $where = self::RECORD_SQL . $prefix;
        $limit = TableConstants::COUNT_CEILING + 1;
        return (int)(Database::sql(
            "SELECT COUNT(*) AS total_count FROM (SELECT 1 FROM {$table} WHERE {$where} LIMIT {$limit}) capped",
            $params,
            index: $binding->connectionIndex,
        )->field('total_count') ?? throw new DatabaseException('Visit event count returned no row.'));
    }
}
