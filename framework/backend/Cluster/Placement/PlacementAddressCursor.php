<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Hilos\Cluster\Peer\PeerCleanup;

/** Owns the suspended position even before a generator is first read. */
final class PlacementAddressCursor
{
    /**
     * @param ?PlacementAddressPosition $position Current insertion, including an unlinked one
     * @param ?PeerCleanup $release Deferred disposal on the master, absent in a standalone registry
     */
    public function __construct(public ?PlacementAddressPosition $position, private readonly ?PeerCleanup $release)
    {
    }

    public function __destruct()
    {
        $position = $this->position;
        if ($position?->removed && $position->next?->removed) {
            $this->release?->discard(static function () use (&$position): bool {
                // Other readers can still follow these links. Release only this reader's reference.
                $position = $position->next;
                return $position?->removed ?? false;
            });
        }
    }
}
