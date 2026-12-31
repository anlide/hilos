<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Item;

use Hilos\Database\Object\Item\AnalyticsVisitUserTrace as ObjectAnalyticsVisitUserTrace;
use Hilos\Database\View\Item\AnalyticsVisitUserTrace;

/**
 * @extends DbActions<AnalyticsVisitUserTrace, ObjectAnalyticsVisitUserTrace>
 * @property-read ObjectAnalyticsVisitUserTrace $object
 */
class AnalyticsVisitUserTraceActions extends DbActions
{
    use DeletesVisitRow;
}
