<?php

declare(strict_types=1);

namespace Hilos\Database\View\Collection;

use Hilos\Database\Actions\Collection\AnalyticsVisitHeadsActions;
use Hilos\Database\Object\Collection\AnalyticsVisitHeads as ObjectAnalyticsVisitHeads;
use Hilos\Database\View\Item\AnalyticsVisitHead;
use Hilos\HilosException;

/**
 * Array access uses the persisted primary id.
 *
 * @extends DbCollection<AnalyticsVisitHead, ObjectAnalyticsVisitHeads>
 * @method ObjectAnalyticsVisitHeads|null getObjectCollection()
 * @method AnalyticsVisitHead|null first()
 * @method AnalyticsVisitHead|null last()
 * @method AnalyticsVisitHead offsetGet(mixed $offset)
 * @property-read AnalyticsVisitHeadsActions $actions Storage writes
 */
class AnalyticsVisitHeads extends DbCollection
{
    public const string DB_ITEM_CLASS = AnalyticsVisitHead::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectAnalyticsVisitHeads::class;

    /**
     * @return ?AnalyticsVisitHead Fresh head for this PRIMARY transaction, or null before creation
     * @throws HilosException When the transaction, locking read or item binding fails
     */
    public function lockForUpdate(): ?AnalyticsVisitHead
    {
        $head = $this->objectCollection->lockForUpdate();
        return $head === null ? null : $this->createDbItem($head);
    }
}
