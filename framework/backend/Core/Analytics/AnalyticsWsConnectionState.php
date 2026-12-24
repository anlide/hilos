<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** What the loaded facts and the current runtime say about one WebSocket connection. */
enum AnalyticsWsConnectionState
{
    /** Its exact close is recorded. */
    case Closed;

    /** The master launch that held it has ended, and its close is not recorded. */
    case Incomplete;

    /** The current connection registry holds it, on a node that is reachable. */
    case Live;

    /** Nothing proves that it lives, and nothing proves that it ended. */
    case Unknown;
}
