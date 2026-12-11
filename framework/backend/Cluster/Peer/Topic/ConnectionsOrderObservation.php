<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

/** The checked publisher index and its ordered subset for this master. */
final readonly class ConnectionsOrderObservation
{
    public function __construct(public ConnectionsOrderIndex $all, public ConnectionsOrderIndex $local)
    {
    }
}
