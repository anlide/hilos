<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Collection;

use Generator;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Entity\Collection\AnalyticsVisitAnchors as EntityAnalyticsVisitAnchors;
use Hilos\Database\Object\Item\AnalyticsVisitAnchor as ObjectAnalyticsVisitAnchor;
use Hilos\Database\Object\Objects;
use Hilos\HilosException;

/**
 * @extends Objects<ObjectAnalyticsVisitAnchor>
 * @method ObjectAnalyticsVisitAnchor|null first()
 * @method ObjectAnalyticsVisitAnchor|null last()
 * @method ObjectAnalyticsVisitAnchor|null get(int|string $key)
 * @method ObjectAnalyticsVisitAnchor|null offsetGet(mixed $offset)
 */
class AnalyticsVisitAnchors extends Objects
{
    public const string OBJECT_CLASS = ObjectAnalyticsVisitAnchor::class;
    public const string ENTITY_COLLECTION_CLASS = EntityAnalyticsVisitAnchors::class;
    public const string COLLECTION_KEY = HilosDbContext::analyticsVisitAnchors;
    public const bool CACHE_ROWS = false;

    /**
     * @param int $recordId Persisted record row
     * @return Generator<int, ObjectAnalyticsVisitAnchor> Rows in connection id order, read in bounded pages
     * @throws HilosException When the selection or binding fails
     */
    public function forRecord(int $recordId): Generator
    {
        $after = 0;
        do {
            $page = static::entityClass()::get( // fresh-sql: uncached record children require a bounded cursor.
                '`record_id` = ? AND `connection_id` > ?',
                [$recordId, $after],
                '`connection_id` ASC',
                AnalyticsVisitSnapshots::PAGE_ROWS,
            );
            foreach ($page as $entity) {
                $after = $entity->connection_id;
                yield static::OBJECT_CLASS::fromEntity($entity);
            }
        } while (count($page) === AnalyticsVisitSnapshots::PAGE_ROWS);
    }
}
