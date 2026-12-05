<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\Cluster\Peer\PeerOrderGroup;

/** A versioned picture published by a node to its peers. */
enum PeerTopicName: string
{
    case Membership = 'membership';

    /** @return list<PeerOrderGroup> Ordering shared with frames that depend on this topic */
    public function orderGroups(): array
    {
        return match ($this) {
            self::Membership => [PeerOrderGroup::Placement],
        };
    }
}
