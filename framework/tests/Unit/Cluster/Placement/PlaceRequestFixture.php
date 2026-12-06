<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Placement;

use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Placement\ClusterPlacement;

/** Admits a place order directly in tests that supply their own transport or executor. */
final class PlaceRequestFixture
{
    public static function receive(ClusterPlacement $host, string $leader, PeerPlaceAgentDTO $order, ?PeerRequestReply $reply = null): void
    {
        $reply ??= new PeerRequestReply(static function (): void {});
        $host->onPlaceAgent($leader, $order, $reply);
        $reply->returned();
    }
}
