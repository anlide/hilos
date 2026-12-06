<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

/**
 * @internal One point's retained values, ordered by the end of each value interval.
 * @template TValue
 */
final class RtMetadataHistory
{
    public readonly SignalHoldIndex $ends;

    /** @var RtMetadataMap<array{TValue, int}> Previous value and its first visible revision */
    public readonly RtMetadataMap $changes;

    public function __construct()
    {
        $this->ends = new SignalHoldIndex();
        $this->changes = new RtMetadataMap();
    }

    /** Gives the process the last owner's ordered positions. */
    public function __destruct()
    {
        RtNativeRetirement::retireIndex($this->ends);
    }
}
