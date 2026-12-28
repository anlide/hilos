<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** Proven presence on one connection, clipped to the part or visit that carries it. */
final readonly class AnalyticsPresenceSegment
{
    /**
     * @param int $connectionId Source row number
     * @param int $startedTs First proven millisecond
     * @param int $lastPresentTs Last proven millisecond
     */
    public function __construct(
        public int $connectionId,
        public int $startedTs,
        public int $lastPresentTs,
    ) {
    }
}
