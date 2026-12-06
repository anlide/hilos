<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

/** @internal Collection reads held by one or more exact losses. */
final class RtStalenessCheckpointHistory
{
    public readonly SignalHoldIndex $ends;

    /** @var RtMetadataMap<array{int, RtStalenessRead}> Exclusive start and saved values by inclusive interval end */
    public readonly RtMetadataMap $reads;

    public function __construct()
    {
        $this->ends = new SignalHoldIndex();
        $this->reads = new RtMetadataMap();
    }

    /** Releases still-pinned interval positions when the runtime resets. */
    public function __destruct()
    {
        RtNativeRetirement::retireIndex($this->ends);
    }
}
