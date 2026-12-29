<?php

declare(strict_types=1);

namespace Hilos\Cluster;

/**
 * What a master says about its own browser entrance: the port that takes browser connections.
 *
 * A node without an entrance has no state at all, and a node whose word is missing is read the same
 * way: both are null wherever a state is expected.
 */
enum BrowserEntranceState: string
{
    /** The port has never listened: the master has not passed its readiness yet, or the port did not come up then. */
    case Starting = 'starting';

    /** The port takes browsers. */
    case Open = 'open';

    /** A drain closed the port, and browsers that came before it are still connected. */
    case Leaving = 'leaving';

    /** A drain closed the port, and no browser is connected. */
    case Closed = 'closed';
}
