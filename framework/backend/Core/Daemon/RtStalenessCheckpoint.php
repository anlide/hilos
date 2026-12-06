<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Hilos\Runtime\RtStaleness;

/** @internal The mark cut shared by one departure's materialization, handover promises and worker visits. */
final readonly class RtStalenessCheckpoint
{
    /**
     * @param RtStalenessCheckpoints $owner Owner of the original collection values
     * @param int $revision Exact process loss event
     */
    public function __construct(private RtStalenessCheckpoints $owner, public int $revision)
    {
    }

    public function __destruct()
    {
        $this->owner->close($this->revision);
    }

    /**
     * @param string $collection Original collection
     * @param string $id Original row
     * @return ?float Effective mark at this loss
     */
    public function since(string $collection, string $id): ?float
    {
        $saved = $this->owner->at($collection, $this->revision);
        return $saved === null ? RtStaleness::momentAt($collection, $id, $this->revision) : $saved->sinceAt($id, $this->revision);
    }
}
