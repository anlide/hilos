<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;

/** An accepted RT claims picture and the freshness of the exact copy it came from. */
final readonly class RtClaimsObservation
{
    /**
     * @param string $nodeId Owner of the claims
     * @param RtClaimsPicture $picture Complete list accepted at observation time
     * @param Closure(): bool $isCurrent Whether the copy still participates, regardless of its later versions
     */
    public function __construct(
        public string $nodeId,
        public RtClaimsPicture $picture,
        public Closure $isCurrent,
    ) {
    }
}
