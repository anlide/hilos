<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Collection;

use Generator;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Entity\Collection\AnalyticsVisitRecords as EntityAnalyticsVisitRecords;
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
}
