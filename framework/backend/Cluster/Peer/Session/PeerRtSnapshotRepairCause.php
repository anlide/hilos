<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

/** Independent reasons to request an area's replacement on a live session. */
enum PeerRtSnapshotRepairCause
{
    case CanceledImport;
    case ClaimRelease;
    case HeldRows;
}
