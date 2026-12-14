<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Core\Agent\AgentId;
use WeakReference;

/** A published worker start with the live authority that confirmed it. */
final readonly class PageMirrorProof
{
    /** @var ?WeakReference<PeerNodeSession> Exact remote source, absent for local publication */
    private ?WeakReference $source;

    private ?int $announcedLeaves;

    /**
     * @param AgentId $address Address named by both the publication and placement
     * @param string $nodeId Node running the worker
     * @param PlacementId $order Order confirmed by placement
     * @param ?string $generation Opaque worker generation, absent for a legacy publisher
     * @param int $authorityEpoch Local continuity of usable placement authority
     * @param ?PeerNodeSession $source Exact remote publisher, absent for a local worker
     * @param ?int $copyFloor First fresh version after initial subscription or repair
     */
    public function __construct(
        public AgentId $address,
        public string $nodeId,
        public PlacementId $order,
        public ?string $generation,
        private int $authorityEpoch,
        ?PeerNodeSession $source,
        private ?int $copyFloor,
    ) {
        $this->source = $source !== null ? WeakReference::create($source) : null;
        $this->announcedLeaves = $source?->announcedLeaves;
    }

    /**
     * @param ?self $current Freshly read proof for the same address
     * @return bool Whether both proofs have the same continuous source and confirm the exact start
     */
    public function matches(?self $current): bool
    {
        if ($current === null || $this->address->type !== $current->address->type || $this->address->index !== $current->address->index
            || $this->nodeId !== $current->nodeId || !$this->order->equals($current->order) || $this->generation !== $current->generation
            || $this->authorityEpoch !== $current->authorityEpoch || $this->copyFloor !== $current->copyFloor
            || $this->announcedLeaves !== $current->announcedLeaves) {
            return false;
        }
        if ($this->source === null) {
            return $current->source === null;
        }
        $source = $this->source->get();
        return $source !== null && $source === $current->source?->get();
    }

    /**
     * @param ?PeerNodeSession $destination Exact peer session, absent for local IPC
     * @return bool Whether the proof belongs to that delivery path
     */
    public function belongsTo(?PeerNodeSession $destination): bool
    {
        return $destination === null ? $this->source === null : $this->source?->get() === $destination;
    }

    /**
     * @param self $previous Last comparable proof for the same address
     * @return bool Whether the confirmed start warrants reconciling earlier registrations
     */
    public function replaces(self $previous): bool
    {
        if ($this->nodeId !== $previous->nodeId) {
            return true;
        }
        if ($this->generation !== null && $previous->generation !== null) {
            return $this->generation !== $previous->generation;
        }
        return $previous->order->precedes($this->order);
    }

    /**
     * @param self $previous Last comparable proof for the same address
     * @return self Best basis for comparing later starts
     */
    public function comparisonBasis(self $previous): self
    {
        if ($this->nodeId === $previous->nodeId && $this->generation === null
            && $previous->generation !== null && !$previous->order->precedes($this->order)) {
            return $previous;
        }
        return $this;
    }
}
