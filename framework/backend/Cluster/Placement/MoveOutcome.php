<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

/** How a planned move that has started ended. Its caller hears exactly one of these. */
enum MoveOutcome: string
{
    /** The worker of another node confirmed the agent running there. */
    case Moved = 'moved';

    /** The host refused the stop because the agent's worker is busy, so the agent never left it. */
    case CalledOff = 'called_off';

    /** The start elsewhere failed and the worker of the source confirmed the agent running there again. */
    case Returned = 'returned';

    /** The old copy is gone, no node runs the agent, and the ordinary placement retry owns it. */
    case Waiting = 'waiting';

    /** Something else took the agent over before the move was done, and decides where it works. */
    case Interrupted = 'interrupted';
}
