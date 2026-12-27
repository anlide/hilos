<?php

declare(strict_types=1);

namespace Hilos\Cluster;

/** Routing or delivery ended without a usable placement mode outcome. */
enum ClusterLeaderCommandEnd: string
{
    case NoLeader = 'no_leader';
    case NotLeader = 'not_leader';
    case NotDelivered = 'not_delivered';
    case Expired = 'expired';
    case Unknown = 'unknown';
}
