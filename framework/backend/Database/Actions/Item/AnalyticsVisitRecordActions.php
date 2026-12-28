<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Item;

use Hilos\Database\Object\Item\AnalyticsVisitRecord as ObjectAnalyticsVisitRecord;
use Hilos\Database\View\Item\AnalyticsVisitRecord;

/**
 * @extends DbActions<AnalyticsVisitRecord, ObjectAnalyticsVisitRecord>
 * @property-read ObjectAnalyticsVisitRecord $object
 */
class AnalyticsVisitRecordActions extends DbActions
{
    use DeletesVisitRow;
}
