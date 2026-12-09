<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Generator;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Topic\HostedAgentFailure;
use Hilos\Cluster\Peer\Topic\HostedAgentRemoval;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\Topic\PeerTopicName;

/** Work still owed by one accepted full picture in the leader's addressed pass. */
final class HostedSnapshotApplication
{
    public readonly bool $duringLeave;

    public readonly int $leaveCount;

    /** @var array<string, true> Addresses already eligible to use the latest continuous copy */
    public array $checked = [];

    /** @var array<string, bool> Ready addresses and whether their hosted entries changed in a delta */
    public array $changed = [];

    /** @var array<string, HostedAgentRemoval> Exact removals waiting for the snapshot's preceding proofs */
    public array $removals = [];

    public HostedStopRemovals $stopRemovals;

    /** @var array<string, PlacementStop> Duties whose exact instance reappeared in a later delta */
    public array $returnedStops = [];

    /** @var array<string, bool> Addresses held by their exact proof, with their delta-change marker */
    public array $heldAddresses = [];

    /** @var ?Generator<string, HostedAgentFailure> Outstanding failures of the address currently being visited */
    public ?Generator $failures = null;

    /** @var ?Generator<string, bool> Earlier addresses and whether their reconciliation is due */
    private ?Generator $earlierAddresses = null;

    private bool $visitEarlier = false;

    /**
     * @param PeerNodeSession $source Exact publishing session
     * @param HostedAgentsPicture $picture Accepted full picture and its Stop boundary
     * @param ?HostedAgentsPicture $previous Preceding usable picture for ordinary removals
     * @param bool $restored Whether this application uses an already accepted full copy
     * @param Generator<string, bool> $addresses Current addresses and whether their reconciliation is due
     */
    public function __construct(
        public readonly PeerNodeSession $source,
        public readonly HostedAgentsPicture $picture,
        public readonly ?HostedAgentsPicture $previous,
        public readonly bool $restored,
        private readonly Generator $addresses,
    ) {
        $this->duringLeave = $source->announcedLeave;
        $this->leaveCount = $source->announcedLeaves;
        $this->stopRemovals = new HostedStopRemovals();
    }

    /** @param HostedStopRemovals $removals Unspent exact removals from this source and leave generation */
    public function carryStopRemovals(HostedStopRemovals $removals): void
    {
        $this->stopRemovals = $removals;
        if (!$this->restored && !$removals->isEmpty()) {
            $topic = $this->source->placementTopic(PeerTopicName::HostedAgents);
            if ($topic !== null) {
                $removals->cover($topic->retainStopCover($this->picture));
            }
        }
    }

    /** @param string $agentId Address whose exact proof no longer holds its reconciliation */
    public function resumeHeldAddress(string $agentId): void
    {
        if (isset($this->heldAddresses[$agentId])) {
            $this->changed[$agentId] ??= $this->heldAddresses[$agentId];
            unset($this->heldAddresses[$agentId]);
        }
    }

    /** @param self $pending Previous walk of the same continuous source */
    public function carryAddresses(self $pending): void
    {
        $this->earlierAddresses = $pending->earlierAddresses?->valid() ? $pending->earlierAddresses : $pending->addresses;
    }

    /** @return ?Generator<string, bool> Cursor for the next current or inherited address */
    public function nextWalk(): ?Generator
    {
        if ($this->earlierAddresses?->valid() && ($this->visitEarlier || !$this->addresses->valid())) {
            return $this->earlierAddresses;
        }
        return $this->addresses->valid() ? $this->addresses : null;
    }

    /** @param Generator<string, bool> $walk Cursor whose current address was visited */
    public function advanceWalk(Generator $walk): void
    {
        $this->visitEarlier = $walk === $this->addresses;
        $walk->next();
        if ($walk === $this->earlierAddresses && !$walk->valid()) {
            $this->earlierAddresses = null;
        }
    }
}
