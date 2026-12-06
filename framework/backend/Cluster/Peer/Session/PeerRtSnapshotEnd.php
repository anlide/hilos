<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

/** The exact generation's monotonic end, shared by its waits without retaining the transport. */
final class PeerRtSnapshotEnd
{
    public private(set) ?float $at = null;

    /** @param float $at Moment the generation ended on the RT answer clock */
    public function record(float $at): void
    {
        $this->at ??= $at;
    }
}
