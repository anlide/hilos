<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

use WeakReference;

/**
 * @internal Process-local route from a replaced peer link to the link that replaced it, for a frame
 * still sent through the old one. Forward links retain no socket owner, so a route can outlive its
 * donor without keeping a closed transport alive.
 */
final class PeerFrameRoute
{
    /** Next generation, set when the endpoint begins to drain behind its replacement */
    public ?self $successor = null;
    /** @var WeakReference<PeerLink> Endpoint of this generation */
    private readonly WeakReference $endpoint;

    /** @param PeerLink $endpoint Socket owner, borrowed weakly */
    public function __construct(PeerLink $endpoint)
    {
        $this->endpoint = WeakReference::create($endpoint);
    }

    /** @return ?PeerLink Latest endpoint, without depending on any donor's lifetime */
    public function current(): ?PeerLink
    {
        $route = $this;
        while ($route->successor !== null) {
            $route = $route->successor;
        }

        return $route->endpoint->get();
    }
}
