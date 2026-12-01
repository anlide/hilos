<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker;

/** The last declaration on a worker link, with a local deadline and its wire projection. */
final readonly class WorkerBusy
{
    /** Largest positive epoch in milliseconds representable by a browser Date. */
    public const int MAX_EPOCH_MS = 8_640_000_000_000_000;

    /**
     * @param string $agentId Agent holding the worker
     * @param string $what Description supplied by that agent
     * @param float $untilMonotonic End of the declared allowance on this master
     * @param int $untilEpochMs End of the allowance for readers on other clocks
     */
    public function __construct(
        public string $agentId,
        public string $what,
        public float $untilMonotonic,
        public int $untilEpochMs,
    ) {
    }
}
