<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Collection;

use Generator;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Entity\Collection\AnalyticsVisitEvents as EntityAnalyticsVisitEvents;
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
}
