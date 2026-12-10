<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\Session\PeerNodeSession;

/** Source run and route captured when the leader reads an initiator's window facts. */
final readonly class FreezeWindowSource
{
    /**
     * @param string $nodeId Node that owns the facts
     * @param string $start Start identifier of its master
     * @param ?PeerNodeSession $session Exact logical session, null for the local master
     * @param ?PeerLink $writer Working writer at observation, if present
     * @param ?NodeRole $role Source node's authenticated role
     */
    private function __construct(
        public string $nodeId,
        public string $start,
        public ?PeerNodeSession $session,
        public ?PeerLink $writer,
        public ?NodeRole $role,
    ) {
    }

    /**
     * @param string $nodeId Local master
     * @param string $start Local master's start identifier
     * @param NodeRole $role Local node's configured role
     * @return self Source of the local contribution
     */
    public static function local(string $nodeId, string $start, NodeRole $role): self
    {
        return new self($nodeId, $start, null, null, $role);
    }

    /**
     * @param PeerNodeSession $session Exact session supplying the input
     * @return self Source of a peer contribution
     */
    public static function peer(PeerNodeSession $session): self
    {
        return new self($session->nodeId, $session->remoteStart, $session, $session->writer(), $session->identity?->role);
    }

    /**
     * @param self $other Newly observed path
     * @return bool Whether both observations name the exact same path
     */
    public function samePath(self $other): bool
    {
        return $this->nodeId === $other->nodeId && $this->start === $other->start && $this->role === $other->role
            && $this->session === $other->session && $this->writer === $other->writer;
    }
}
