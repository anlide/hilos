<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Request;

use Closure;

/**
 * The payload and current admission check of one unnumbered verdict.
 *
 * @internal Owned by the reply handle that offered this verdict.
 */
final class PendingPlacementVerdict
{
    /**
     * @param array<string, mixed> $payload Placement verdict payload used to pack the outcome
     * @param Closure(): bool $isCurrent Whether the current placement basis still permits this outcome
     */
    public function __construct(
        public readonly array $payload,
        public Closure $isCurrent,
    ) {
    }
}
