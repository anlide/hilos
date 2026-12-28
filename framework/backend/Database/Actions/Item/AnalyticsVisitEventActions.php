<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Item;

use Hilos\Database\Object\Item\AnalyticsVisitEvent as ObjectAnalyticsVisitEvent;
use Hilos\Database\View\Item\AnalyticsVisitEvent;

/**
 * @extends DbActions<AnalyticsVisitEvent, ObjectAnalyticsVisitEvent>
 * @property-read ObjectAnalyticsVisitEvent $object
 */
class AnalyticsVisitEventActions extends DbActions
{
    use DeletesVisitRow;
}
