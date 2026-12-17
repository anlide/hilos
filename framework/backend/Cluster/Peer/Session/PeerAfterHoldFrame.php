<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

use Closure;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Core\Daemon\PeerGroupRequestSource;

/** One accepted control frame and its generation-owned dispatch. */
final readonly class PeerAfterHoldFrame
{
    /**
     * @param int $bytes Original control line's byte count
     * @param ?int $after Required terminal RT prefix, absent for an unmarked frame
     * @param array<string, true> $groups Distinct local order keys established at admission
     * @param Closure(?PeerRequestReply): void $dispatch Handler bound to the session, independent of the source link
     * @param ?PeerRequestReply $reply Original session reply, if the frame is a request
     * @param ?Closure(): bool $isPlacementRelease Whether this membership frame can pass the placement group when first on its topic
     * @param ?Closure(Closure(): void): bool $awaitCapacity Parks an eligible frame until its dispatch capacity is available
     * @param array<string, true> $hostedAgentGroups Agent keys named by a direct hosted publication, a subset of its admission groups
     * @param ?PeerGroupRequestSource $groupSource Authenticated browser subscribe still waiting to dispatch
     */
    public function __construct(
        public int $bytes,
        public ?int $after,
        public array $groups,
        public Closure $dispatch,
        public ?PeerRequestReply $reply = null,
        public ?Closure $isPlacementRelease = null,
        public ?Closure $awaitCapacity = null,
        public array $hostedAgentGroups = [],
        public ?PeerGroupRequestSource $groupSource = null,
    ) {
    }
}
