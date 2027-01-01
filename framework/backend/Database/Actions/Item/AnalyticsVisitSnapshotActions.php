<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Item;

use Hilos\Database\Object\Item\AnalyticsVisitSnapshot as ObjectAnalyticsVisitSnapshot;
use Hilos\Database\View\Item\AnalyticsVisitSnapshot;
use Hilos\HilosException;

/**
 * @extends DbActions<AnalyticsVisitSnapshot, ObjectAnalyticsVisitSnapshot>
 * @property-read ObjectAnalyticsVisitSnapshot $object
 */
class AnalyticsVisitSnapshotActions extends DbActions
{
    use DeletesVisitRow;

    /**
     * Closing or reopening a version preserves its original slice count.
     *
     * @param ?int $generation First generation excluding this row, null to undo an interrupted closure
     * @throws HilosException When the grant or save fails
     */
    public function setUntil(?int $generation): void
    {
        $this->ensureCanWrite();
        $this->object->untilGeneration = $generation;
        $this->object->sync();
    }
}
