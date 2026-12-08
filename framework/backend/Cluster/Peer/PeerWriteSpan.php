<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

/** The native writer retires this prefix against the reservation that supplied it. */
final class PeerWriteSpan
{
    /**
     * @param int $endPosition End of the reservation in admission order
     * @param int $remainingBytes Bytes on the native tape that the transport still retains
     * @param int $skipped Reserved tail already acknowledged on another reader
     * @param bool $budgeted Whether the reservation has a separate byte allowance
     */
    public function __construct(
        public readonly int $endPosition,
        public int $remainingBytes,
        public readonly int $skipped,
        public readonly bool $budgeted,
    ) {
    }
}
