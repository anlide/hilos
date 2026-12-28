<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Item;

use Hilos\Database\Object\Item\AnalyticsVisitHold as ObjectAnalyticsVisitHold;
use Hilos\Database\View\Item\AnalyticsVisitHold;

/**
 * @extends DbActions<AnalyticsVisitHold, ObjectAnalyticsVisitHold>
 * @property-read ObjectAnalyticsVisitHold $object
 */
class AnalyticsVisitHoldActions extends DbActions
{
    use DeletesVisitRow;
}
