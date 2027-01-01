<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Item;

use Hilos\Database\Object\Item\AnalyticsVisitSlice as ObjectAnalyticsVisitSlice;
use Hilos\Database\View\Item\AnalyticsVisitSlice;

/**
 * @extends DbActions<AnalyticsVisitSlice, ObjectAnalyticsVisitSlice>
 * @property-read ObjectAnalyticsVisitSlice $object
 */
class AnalyticsVisitSliceActions extends DbActions
{
    use DeletesVisitRow;
}
