<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Collection;

use Hilos\Core\Exception\ValidationException;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\DatabaseNames;
use Hilos\Database\Entity\Collection\AnalyticsVisitHeads as EntityAnalyticsVisitHeads;
use Hilos\Database\Entity\Item\AnalyticsVisitHead as EntityAnalyticsVisitHead;
use Hilos\Database\Object\Item\AnalyticsVisitHead as ObjectAnalyticsVisitHead;
use Hilos\Database\Object\Objects;

/**
 * @extends Objects<ObjectAnalyticsVisitHead>
 * @method ObjectAnalyticsVisitHead|null first()
 * @method ObjectAnalyticsVisitHead|null last()
 * @method ObjectAnalyticsVisitHead|null get(int|string $key)
 * @method ObjectAnalyticsVisitHead|null offsetGet(mixed $offset)
 */
class AnalyticsVisitHeads extends Objects
{
    public const string OBJECT_CLASS = ObjectAnalyticsVisitHead::class;
    public const string ENTITY_COLLECTION_CLASS = EntityAnalyticsVisitHeads::class;
    public const string COLLECTION_KEY = HilosDbContext::analyticsVisitHeads;
    public const bool CACHE_ROWS = false;

    /**
     * A normal key read can still see the transaction's earlier snapshot.
     *
     * @return ?ObjectAnalyticsVisitHead Current row locked until the caller ends its transaction, or null before creation
     * @throws ValidationException When the primary connection has no usable application transaction
     * @throws DatabaseException When resolving the binding or locking the head fails
     */
    public function lockForUpdate(): ?ObjectAnalyticsVisitHead
    {
        if (!Database::canReadInApplicationTransaction(DatabaseNames::PRIMARY)) {
            throw new ValidationException('Locking the visit head requires an open PRIMARY transaction.');
        }

        $entity = static::entityClass();
        $rows = Database::sql(
            'SELECT * FROM ' . $entity::getSqlTableName() . ' WHERE `id` = ? FOR UPDATE',
            [EntityAnalyticsVisitHead::ROW_ID],
            index: $entity::getDatabase()->connectionIndex,
        )->rows();

        return $rows === [] ? null : static::OBJECT_CLASS::fromEntity($entity::fromRow($rows[0]));
    }
}
