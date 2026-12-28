<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Hilos\Cluster\Exception\PeerTransportException;

/** Source record coordinates confirmed for one planned Stop. */
final readonly class NodeDrainStopCondition
{
    /**
     * @param string $start Source process start
     * @param int $revision Confirmed block revision
     * @param int $version Record version returned by the moving write
     * @throws PeerTransportException When the coordinates cannot name a drain record
     */
    public function __construct(public string $start, public int $revision, public int $version)
    {
        if (trim($start) === '' || $revision <= 0 || $version <= 0) {
            throw new PeerTransportException('Invalid drain Stop coordinates');
        }
    }
}
