<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** What is known about the end of a presence span. */
enum AnalyticsPresenceEnd
{
    /** A tab of the span is still connected. */
    case LIVE;

    /** The last disconnect is exact, but a return within the reconnect window is not yet ruled out. */
    case PROVISIONAL;

    /** The last disconnect is exact, and no return continued the span. */
    case CLOSED;

    /** No tab is proven to be connected, and the moment of the last disconnect is not known. */
    case UNCERTAIN;
}
