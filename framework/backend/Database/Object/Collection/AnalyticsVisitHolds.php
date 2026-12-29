<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Collection;

use Generator;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Collection\AnalyticsVisitHolds as EntityAnalyticsVisitHolds;
use Hilos\Database\Entity\Item\AnalyticsVisitSnapshot as EntityAnalyticsVisitSnapshot;
use Hilos\Database\Exception\DatabaseConnectionException;
use Hilos\Database\Exception\DatabaseParamsException;
use Hilos\Database\Exception\DatabaseRuntimeException;
use Hilos\Database\Exception\NamedDatabaseException;
use Hilos\Database\Object\Item\AnalyticsVisitHold as ObjectAnalyticsVisitHold;
use Hilos\Database\Object\Objects;
use Hilos\HilosException;

/**
 * @extends Objects<ObjectAnalyticsVisitHold>
 * @method ObjectAnalyticsVisitHold|null first()
 * @method ObjectAnalyticsVisitHold|null last()
 * @method ObjectAnalyticsVisitHold|null get(int|string $key)
 * @method ObjectAnalyticsVisitHold|null offsetGet(mixed $offset)
 */
class AnalyticsVisitHolds extends Objects
{
    public const string OBJECT_CLASS = ObjectAnalyticsVisitHold::class;
    public const string ENTITY_COLLECTION_CLASS = EntityAnalyticsVisitHolds::class;
    public const string COLLECTION_KEY = HilosDbContext::analyticsVisitHolds;
    public const bool CACHE_ROWS = false;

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
        $binding = $this->getDatabase() ?? throw new DatabaseException('Visit hold lookup requires a database-backed collection.');
        $holds = $binding->getSqlTableName($this->getTableName());
        $snapshots = $binding->getSqlTableName(EntityAnalyticsVisitSnapshot::_table);
        return Database::sql(
            "SELECT 1 FROM {$holds} h JOIN {$snapshots} s ON s.id = h.snapshot_id
             WHERE h.visit_no = ? AND s.browser_session_id IS NOT NULL
             AND s.from_generation <= ? AND (s.until_generation IS NULL OR s.until_generation > ?)
             LIMIT 1",
            [$visitNo, $generation, $generation],
            index: $binding->connectionIndex,
        )->row() !== null;
    }

    /**
     * @param int $snapshotId Session version
     * @return Generator<int, ObjectAnalyticsVisitHold> Rows in hold id order, read in bounded pages
     * @throws HilosException When the selection or binding fails
     */
    public function forSnapshot(int $snapshotId): Generator
    {
        $after = 0;
        do {
            $page = static::entityClass()::get( // fresh-sql: uncached snapshot children require a bounded cursor.
                '`snapshot_id` = ? AND `id` > ?',
                [$snapshotId, $after],
                '`id` ASC',
                AnalyticsVisitSnapshots::PAGE_ROWS,
            );
            foreach ($page as $entity) {
                $after = $entity->id;
                yield static::OBJECT_CLASS::fromEntity($entity);
            }
        } while (count($page) === AnalyticsVisitSnapshots::PAGE_ROWS);
    }
}
