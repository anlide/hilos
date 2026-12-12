<?php

declare(strict_types=1);

namespace Hilos\Environment;

/**
 * The cluster-only part of the node's checked memory ceilings.
 *
 * @internal
 */
final readonly class ClusterMemoryCeilings
{
    /**
     * @param int $linkWriteBufferMaxBytes Maximum peer link write buffer bytes
     * @param int $sessionResendWindowBytes Maximum retained session resend bytes
     * @param int $sessionAfterHoldMaxBytes Maximum held incoming session bytes
     */
    public function __construct(
        public int $linkWriteBufferMaxBytes,
        public int $sessionResendWindowBytes,
        public int $sessionAfterHoldMaxBytes,
    ) {
    }
}
