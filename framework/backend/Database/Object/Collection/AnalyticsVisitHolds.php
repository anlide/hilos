<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Collection;

use Generator;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Entity\Collection\AnalyticsVisitHolds as EntityAnalyticsVisitHolds;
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
