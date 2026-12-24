<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** How a presence span relates to the span before it in the same browser session. */
enum AnalyticsPresenceBoundary
{
    /** No span precedes it. */
    case FIRST;

    /** Every possible end of all presence before it leaves a gap longer than the reconnect window. */
    case SEPARATE;

    /**
     * The gap may or may not have outlasted the window: nothing says whether presence resumed or began anew.
     * The end that leaves it open can belong to a span further back than the preceding one.
     */
    case UNDECIDED;
}
