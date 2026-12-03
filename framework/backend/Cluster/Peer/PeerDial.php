<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\ReadyWork;

/**
 * Mutable per-target dial state owned by {@see PeerServer}.
 *
 * Tracks one dial target — a configured seed or a peer learned through gossip —
 * through the non-blocking connect state machine: idle (waiting for the next
 * attempt), connecting (socket opened, awaiting writability), or linked (promoted
 * to a {@see PeerLink}). It is an internal state holder, not a value object — the
 * server mutates it in place on readiness or a target's own deadline.
 */
final class PeerDial
{
    /** @var resource|object|null In-flight connecting socket, or null when idle or linked */
    public mixed $socket = null;

    /** @var bool True while a non-blocking connect is in progress */
    public bool $connecting = false;

    /** @var float Earliest monotonic second the next dial attempt may start */
    public float $nextAttemptAt = 0.0;

    /** @var float Monotonic second the current connect attempt started */
    public float $connectStartedAt = 0.0;

    public ?ReadyWork $ready = null;

    /** One deadline at a time: connect completion or retry, never a periodic wake. */
    public ?EventLoopTimer $timer = null;

    public bool $connectReady = false;

    /** Invalidates queued completion facts before socket close or ownership transfer. */
    public int $generation = 0;

    /** @var ?PeerLink Established link, or null while not connected */
    public ?PeerLink $link = null;

    /**
     * @var bool Whether the current link became the working route to its node.
     *
     * Its close is then the fall of a working link, and the first redial goes out at once: the node's
     * session waits for a resume only the link timeout from its last input, the same span as the retry
     * interval. A close before welcome, a lost duplicate and a failed connect wait the interval.
     */
    public bool $linkActivated = false;

    /**
     * @var ?string Remote node id this dial targets, or null until it is known.
     *
     * A dial-on-learn target sets it at creation (the peer's node id is already
     * known from gossip); a seed dial learns it once it first handshakes. Kept even
     * after the dialed link is dropped so the target is not re-dialed while the same
     * peer is already reachable over another link.
     */
    public ?string $remoteNodeId = null;

    /**
     * @var bool Whether the current series of closes before welcome to this target is already in the log.
     *
     * A series of closes before welcome to one target is named in the log once - until the first
     * handshake with that target is taken to its end, which ends the series (HIL-1034).
     */
    public bool $unwelcomedReported = false;

    /**
     * @param PeerAddress $address Endpoint this dial targets. Mutable, not readonly: the
     *     server refreshes it in place when the peer re-handshakes on a changed address
     *     (HIL-343 address churn), so a stale endpoint is not dialed forever.
     */
    public function __construct(
        public PeerAddress $address,
    ) {
    }
}
