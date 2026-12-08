<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

/** Writer destinations for numbered control and the two kinds of link-local output. */
enum PeerWriteLane
{
    case Unguaranteed;
    case Control;
    case Data;
}
