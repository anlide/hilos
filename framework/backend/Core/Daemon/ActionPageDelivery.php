<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Hilos\Cluster\Peer\Session\PeerNodeSession;

/** The local decision about one page attempt, shared with actions already bound to it. */
final class ActionPageDelivery
{
    /** The addressed agent that lost this attempt to an ordinary page return. */
    private ?string $returnedBy = null;

    private ?PeerNodeSession $sentSession = null;

    private ?string $sentAgent = null;

    /**
     * @param string $page Owner page of a related action
     * @param string $deliveryId Original socket delivery token
     * @param ?self $opening Unfinished first subscribe that also owns any refinement
     */
    public function __construct(
        public readonly string $page,
        public readonly string $deliveryId,
        public readonly ?self $opening = null,
    ) {
    }

    /**
     * @param PeerNodeSession $session Original outgoing peer hop
     * @param string $agentId Exact agent that received the page attempt
     */
    public function markSent(PeerNodeSession $session, string $agentId): void
    {
        if ($this->returnedBy === null && $this->sentSession === null) {
            $this->sentSession = $session;
            $this->sentAgent = $agentId;
        }
    }

    /** Releases the outgoing address once the original attempt got its answer. */
    public function markCompleted(): void
    {
        $this->sentSession = null;
        $this->sentAgent = null;
    }

    /**
     * @param ?PeerNodeSession $session Peer session chosen for an action
     * @param string $agentId Address of this action
     * @return bool Whether that hop still matches the page attempt in flight
     */
    public function wasSentTo(?PeerNodeSession $session, string $agentId): bool
    {
        return $session !== null && $this->sentSession === $session && $this->sentAgent === $agentId;
    }

    /** @return ?string Agent whose return ended this attempt or its unfinished opening */
    public function returningAgent(): ?string
    {
        return $this->returnedBy ?? $this->opening?->returnedBy;
    }

    /**
     * @param ?self $opening Current predecessor of this still-pending refinement
     * @return self Capture for a new action after the previous return authority has expired
     */
    public function forNewAction(?self $opening): self
    {
        $delivery = new self($this->page, $this->deliveryId, $opening);
        $delivery->sentSession = $this->sentSession;
        $delivery->sentAgent = $this->sentAgent;

        return $delivery;
    }

    /** @param string $agentId Exact agent address of the returned attempt */
    public function markReturned(string $agentId): void
    {
        $this->returnedBy ??= $agentId;
        $this->markCompleted();
    }
}
