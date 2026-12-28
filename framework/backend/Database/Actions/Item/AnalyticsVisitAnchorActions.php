<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Item;

use Hilos\Database\Object\Item\AnalyticsVisitAnchor as ObjectAnalyticsVisitAnchor;
use Hilos\Database\View\Item\AnalyticsVisitAnchor;

/**
 * @extends DbActions<AnalyticsVisitAnchor, ObjectAnalyticsVisitAnchor>
 * @property-read ObjectAnalyticsVisitAnchor $object
 */
class AnalyticsVisitAnchorActions extends DbActions
{
    use DeletesVisitRow;
}
