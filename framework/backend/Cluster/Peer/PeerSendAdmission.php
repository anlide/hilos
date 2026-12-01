<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

/** Synchronous disposition of the main frame in an ordered send. */
enum PeerSendAdmission
{
    /** Queued on a link, in its RT stream, or in the session. */
    case Accepted;

    /** The main frame owns the final position of the overflowing session. */
    case RetainedOnOverflow;

    /** The main frame acquired neither a turn nor a position. */
    case Refused;
}
