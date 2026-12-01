<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

use Closure;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\Peer\PeerCleanup;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\Exception\InvalidArgumentException;

/**
 * One node session with a single writer and, during replacement, overlapping readers.
 *
 * Framework-first: the master owns these link handles and callbacks for this session's
 * lifetime. No worker or other node can use them, and a new master starts a new session.
 */
final class PeerNodeSession
{
    public readonly PeerSession $session;
    /** Last identity certified by a writer, kept across a cut for broadcast filters. */
    public private(set) ?NodeIdentity $identity = null;
    public private(set) ?PeerLink $lastReader = null;
    /** Monotonic expiry after a writer cut, retained while the master changes event loops. */
    public ?float $disconnectDeadline = null;
    public ?EventLoopTimer $disconnectTimer = null;
    /** Invalidates callbacks from both a previous cut and a previous loop binding. */
    public private(set) int $disconnectGeneration = 0;
    private ?PeerLink $link = null;
    private ?PeerSessionBinding $firstBinding = null;
    private ?PeerSessionBinding $lastBinding = null;
    /** @var ?Closure(): void Dispatches the already parsed frame on its source link during receive */
    private ?Closure $delivery = null;

    /**
     * @param string $nodeId Certified peer node
     * @param string $id Session identity minted by the acceptor
     * @param string $remoteStart Peer master start from the handshake
     * @param Closure(self, PeerSessionEndReason, PeerSessionRemainder): void $ended Reports the session and its outstanding frames
     * @param PeerCleanup $cleanup Server-owned release queue
     */
    public function __construct(
        public readonly string $nodeId,
        public readonly string $id,
        public readonly string $remoteStart,
        Closure $ended,
        PeerCleanup $cleanup = new PeerCleanup(),
    ) {
        $this->session = new PeerSession(
            fn () => ($this->delivery)(),
            fn (PeerSessionEndReason $reason, PeerSessionRemainder $leftover) => $ended($this, $reason, $leftover),
            cleanup: $cleanup,
        );
    }

    /** The master is leaving and has no successor transport for this session. */
    public function retire(): void
    {
        $this->releaseDisconnectTimer();
        $this->session->retire();
        $this->link = null;
        $this->lastReader = null;
        while (($link = $this->boundLink()) !== null) {
            $link->releaseSessionBinding();
        }
    }

    /** @return ?PeerLink Current writer, or null between connections */
    public function link(): ?PeerLink
    {
        return $this->link;
    }

    /**
     * @param PeerLink $link New writer, which can also receive session frames
     * @param int $peerReceivedThrough Cursor agreed in the handshake
     * @return bool Whether this link became the writer
     * @throws PeerTransportException If the peer claims a position never written
     * @throws InvalidArgumentException If a retained position cannot form a numbered envelope
     */
    public function attachTo(PeerLink $link, int $peerReceivedThrough): bool
    {
        if (!$this->session->attach($link->writeSessionEnvelope(...), $peerReceivedThrough, $link->queueSessionRange(...))) {
            return false;
        }
        $this->releaseDisconnectTimer();
        $this->link = $link;
        $this->identity = $link->remoteIdentity();
        $link->bindSession($this);
        $this->lastReader = $link;
        return true;
    }

    /**
     * @param PeerLink $link Newly bound transport
     * @return PeerSessionBinding Exact membership handle for its physical close
     */
    public function addBinding(PeerLink $link): PeerSessionBinding
    {
        $binding = new PeerSessionBinding($link);
        $binding->previous = $this->lastBinding;
        if ($this->lastBinding === null) {
            $this->firstBinding = $binding;
        } else {
            $this->lastBinding->next = $binding;
        }
        $this->lastBinding = $binding;
        return $binding;
    }

    /** @param PeerLink $link Closing link that owned the writer */
    public function detachFrom(PeerLink $link): void
    {
        if ($this->link === $link) {
            $this->session->detach();
            $this->link = null;
        }
    }

    /** @param bool $keepDeadline Preserve the original cut's expiry for a new loop binding */
    public function releaseDisconnectTimer(bool $keepDeadline = false): void
    {
        ++$this->disconnectGeneration;
        $this->disconnectTimer?->close();
        $this->disconnectTimer = null;
        if (!$keepDeadline) {
            $this->disconnectDeadline = null;
        }
    }

    /** @return ?PeerLink Next transport still bound to this generation */
    public function boundLink(): ?PeerLink
    {
        return $this->firstBinding?->link;
    }

    /**
     * @param PeerLink $link Reader whose inbound ended
     * @param ?PeerLink $previous Reader still holding its input
     */
    public function releaseReader(PeerLink $link, ?PeerLink $previous): void
    {
        if ($this->lastReader === $link) {
            $this->lastReader = $previous;
        }
    }

    /** @param PeerSessionBinding $binding Exact membership released by the closing transport */
    public function removeBinding(PeerSessionBinding $binding): void
    {
        if ($binding->previous === null) {
            $this->firstBinding = $binding->next;
        } else {
            $binding->previous->next = $binding->next;
        }
        if ($binding->next !== null) {
            $binding->next->previous = $binding->previous;
        } else {
            $this->lastBinding = $binding->previous;
        }
    }

    /**
     * @param PeerSessionEnvelope $envelope Numbered frame from either reader
     * @param Closure(): void $deliver Dispatches this frame on the connection it arrived on
     * @throws PeerTransportException If a position is invalid or the handler refuses the frame
     * @throws InvalidArgumentException If a newly admitted position cannot form a numbered envelope
     */
    public function receive(PeerSessionEnvelope $envelope, Closure $deliver): void
    {
        $previous = $this->delivery;
        $this->delivery = $deliver;
        try {
            $this->session->receive($envelope);
        } finally {
            $this->delivery = $previous;
        }
    }
}
