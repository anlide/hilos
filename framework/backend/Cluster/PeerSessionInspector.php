<?php

declare(strict_types=1);

namespace Hilos\Cluster;

use Hilos\Cluster\Peer\Session\PeerSessionEndReason;

/** Local command port for the peer sessions held by this node's master. */
interface PeerSessionInspector
{
    /**
     * Reports live sessions and the latest ended session per peer. Each row has nodeId, sessionId,
     * linked, linkLosses, sent, acknowledged, resent, duplicatesDropped, and endReason.
     * Ended rows have linked set to false and carry a {@see PeerSessionEndReason} value in
     * endReason. Live rows carry null in endReason.
     *
     * @return array{peerSessions: list<array<string, scalar|null>>, endedPeerSessions: list<array<string, scalar|null>>} Command reply fields
     */
    public function inspectPeerSessions(): array;

    /**
     * Marks the peer's working link for an ordinary transport close while leaving the session to resume.
     *
     * @param string $nodeId Peer whose working link to close
     * @return ?string Session id, or null when the peer has no working link
     */
    public function cutPeerLink(string $nodeId): ?string;
}
