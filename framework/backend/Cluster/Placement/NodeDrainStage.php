<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

/** What the leader's pass over one drained node is doing now. */
enum NodeDrainStage: string
{
    /** The source record is being read, or the addresses to drain are still being collected. */
    case Reading = 'reading';

    /** A move that an earlier pass left without a recorded result is being matched with placement facts. */
    case Recovering = 'recovering';

    /** The source has recorded an address as moving and the leader is choosing where it goes. */
    case Choosing = 'choosing';

    /** Placement is moving the address and has not named its end yet. */
    case Moving = 'moving';

    /** A write to the source record or the request to finish the pass awaits the source's answer. */
    case Recording = 'recording';

    /** An address, or the end of its move, is due for the leader's decision. */
    case Checking = 'checking';

    /** Nothing is due until a fact, a timer or the leader's next turn. */
    case Waiting = 'waiting';
}
