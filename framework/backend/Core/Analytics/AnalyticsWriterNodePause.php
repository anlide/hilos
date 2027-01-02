<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** A node's file to be asked for again: one a database failure stopped, or one that vanished without a receipt. */
final readonly class AnalyticsWriterNodePause
{
    /**
     * @param string $file File to ask for again
     * @param int $atMs Earliest moment to ask for it again
     * @param int $delayMs Current retry delay
     */
    public function __construct(
        public string $file,
        public int $atMs,
        public int $delayMs,
    ) {
    }
}
