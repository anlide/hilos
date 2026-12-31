<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Collection;

use Generator;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Entity\Collection\AnalyticsVisitUserTraces as EntityAnalyticsVisitUserTraces;
use Hilos\Database\Entity\Item\AnalyticsVisitUserTrace as EntityAnalyticsVisitUserTrace;
use Hilos\Database\Object\Item\AnalyticsVisitUserTrace as ObjectAnalyticsVisitUserTrace;
use Hilos\Database\Object\Objects;
use Hilos\HilosException;

/**
 * @extends Objects<ObjectAnalyticsVisitUserTrace>
 * @method ObjectAnalyticsVisitUserTrace|null first()
 * @method ObjectAnalyticsVisitUserTrace|null last()
 * @method ObjectAnalyticsVisitUserTrace|null get(int|string $key)
 * @method ObjectAnalyticsVisitUserTrace|null offsetGet(mixed $offset)
 */
class AnalyticsVisitUserTraces extends Objects
{
    public const string OBJECT_CLASS = ObjectAnalyticsVisitUserTrace::class;
    public const string ENTITY_COLLECTION_CLASS = EntityAnalyticsVisitUserTraces::class;
    public const string COLLECTION_KEY = HilosDbContext::analyticsVisitUserTraces;
    public const bool CACHE_ROWS = false;

    /**
     * @param int $snapshotId Session version
     * @return int Number of stored actors in this version
     * @throws HilosException When the collection or count query fails
     */
    public function countForSnapshot(int $snapshotId): int
    {
        return $this->countByColumn(EntityAnalyticsVisitUserTrace::snapshot_id, $snapshotId);
    }

    /**
     * @param int $snapshotId Session version
     * @return Generator<int, ObjectAnalyticsVisitUserTrace> Bounded pages in ascending actor order
     * @throws HilosException When the selection or binding fails
     */
    public function forSnapshot(int $snapshotId): Generator
    {
        $after = -1;
        do {
            $page = static::entityClass()::get( // fresh-sql: uncached traces need a bounded cursor on the version and actor pair.
                '`snapshot_id` = ? AND `user_id` > ?',
                [$snapshotId, $after],
                '`user_id` ASC',
                AnalyticsVisitSnapshots::PAGE_ROWS,
            );
            foreach ($page as $entity) {
                $after = $entity->user_id;
                yield static::OBJECT_CLASS::fromEntity($entity);
            }
        } while (count($page) === AnalyticsVisitSnapshots::PAGE_ROWS);
    }

    /**
     * @param non-empty-list<int> $snapshotIds One page of visible session version ids
     * @return Generator<int, int> Version id to actor id in ascending pair order, repeating the key for each actor
     * @throws HilosException When the selection or binding fails
     */
    public function actorPairs(array $snapshotIds): Generator
    {
        $keys = implode(', ', array_fill(0, count($snapshotIds), '?'));
        $afterSnapshotId = 0;
        $afterUserId = 0;
        do {
            $page = static::entityClass()::get( // fresh-sql: uncached traces span a batch of versions and require a bounded pair cursor.
                "`snapshot_id` IN ($keys) AND (`snapshot_id` > ? OR (`snapshot_id` = ? AND `user_id` > ?))",
                [...$snapshotIds, $afterSnapshotId, $afterSnapshotId, $afterUserId],
                '`snapshot_id` ASC, `user_id` ASC',
                AnalyticsVisitSnapshots::PAGE_ROWS,
            );
            foreach ($page as $entity) {
                $afterSnapshotId = $entity->snapshot_id;
                $afterUserId = $entity->user_id;
                yield $afterSnapshotId => $afterUserId;
            }
        } while (count($page) === AnalyticsVisitSnapshots::PAGE_ROWS);
    }
}
