<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Closure;
use Generator;
use Hilos\Cluster\Peer\PeerCleanup;

/**
 * Leader-side soft-state map of hosted, waiting and explicitly canceled agents, keyed by id.
 *
 * Only an elected leader writes this in-memory coordination state. On election it rebuilds the
 * view from local facts, fresh hosted_agents facts from exact peer sessions, and the best confirmed
 * complete placement_view available. The inherited view supplies history and intent. Fresh hosting
 * facts establish live worker state. Records use the agent manager's id for updates and removal.
 * Stopped tombstones count as tracked intent, so automatic declaration passes leave them alone.
 * They hold no capacity and are excluded from working placement inspection. Waiting records supply
 * the local retry schedule that the new leader recreates.
 */
final class PlacementRegistry
{
    /** @var array<string, PlacementRecord> Hosted, waiting and canceled agents keyed by agent id */
    private array $records = [];

    private PlacementAddressIndex $addresses;

    /** @var array<string, PlacementAddressIndex> Live reservation addresses by host */
    private array $reservations = [];

    /** Changes to the tracked placement view, checked without walking its records. */
    private int $revision = 0;

    /** Releases of live reservations, independent of revisions to failure diagnoses. */
    private int $capacityReleaseRevision = 0;

    /** Changes to which addresses reserve room, independent of status and diagnosis edits. */
    private int $reservationRevision = 0;

    /** @var array<string, int> Last change to a host's set of live reservations */
    private array $hostReservationRevisions = [];

    private int $reservationChanges = 0;

    /** @var array<string, int> Number of changes on a host, usable to subtract excluded hosts from a decision */
    private array $hostReservationChanges = [];

    /**
     * @param ?Closure(?string, ?PlacementRecord=): void $changed Address, or null for a reset or release with its former reservation
     * @param ?Closure(string): bool $ranksReservations Whether reservations on this host affect a new destination decision
     * @param ?PeerCleanup $release Master cleanup owner for abandoned walks
     */
    public function __construct(
        private readonly ?Closure $changed = null,
        private readonly ?Closure $ranksReservations = null,
        private readonly ?PeerCleanup $release = null,
    ) {
        $this->addresses = new PlacementAddressIndex($release);
    }

    /**
     * Upserts a placement record, replacing any earlier record for the same agent.
     *
     * A record equal by value to the one already held changes nothing, the revision included.
     * Equal means every field, the diagnosis among them (HIL-447): a second failure of the same
     * agent on the same node for ANOTHER reason is news and replaces the first.
     *
     * @param PlacementRecord $record Placement record to store
     */
    public function put(PlacementRecord $record): void
    {
        $id = $record->agentId();
        $old = $this->records[$id] ?? null;
        if ($old !== null && $old->sameAs($record)) {
            return;
        }
        $capacityReleased = $old !== null && $old->nodeId !== null && $old->state->hostsAgent()
            && (!$record->state->hostsAgent() || $record->nodeId !== $old->nodeId);
        if ($capacityReleased) {
            $this->capacityReleaseRevision++;
        }
        $this->records[$id] = $record;
        $this->addresses->put($id);
        $this->revision++;
        $this->noteReservationChange($old, $record);
        ($this->changed)?->__invoke($id);
        if ($capacityReleased) {
            ($this->changed)?->__invoke(null, $old);
        }
    }

    /**
     * Resolves a place request that did not start on its host. The provisional
     * order itself releases no capacity.
     *
     * @param PlacementRecord $order Exact pending order to unwind
     * @param ?PlacementRecord $replacement Restored reservation or failure of this order
     * @param bool $reservationLost Whether the previous live reservation was also lost
     */
    public function restoreUnadmittedOrder(
        PlacementRecord $order,
        ?PlacementRecord $replacement,
        bool $reservationLost = false,
    ): void
    {
        $id = $order->agentId();
        if (($this->records[$id] ?? null) !== $order) {
            return;
        }
        if ($replacement === null) {
            unset($this->records[$id]);
            $this->addresses->forget($id);
        } else {
            $this->records[$id] = $replacement;
        }
        if ($reservationLost) {
            $this->capacityReleaseRevision++;
        }
        $this->revision++;
        $this->noteReservationChange($order, $replacement);
        ($this->changed)?->__invoke($id);
        if ($reservationLost) {
            ($this->changed)?->__invoke(null, $order);
        }
    }

    /**
     * Drops the placement record for an agent id; a no-op when none is tracked.
     *
     * @param string $agentId Agent id to forget
     */
    public function forget(string $agentId): void
    {
        if (!isset($this->records[$agentId])) {
            return;
        }
        $old = $this->records[$agentId];
        $capacityReleased = $old->nodeId !== null && $old->state->hostsAgent();
        if ($capacityReleased) {
            $this->capacityReleaseRevision++;
        }
        unset($this->records[$agentId]);
        $this->addresses->forget($agentId);
        $this->revision++;
        $this->noteReservationChange($old, null);
        ($this->changed)?->__invoke($agentId);
        if ($capacityReleased) {
            ($this->changed)?->__invoke(null, $old);
        }
    }

    /**
     * Returns the placement record for an agent id, or null when none is tracked.
     *
     * @param string $agentId Agent id to look up
     * @return ?PlacementRecord Placement record, or null
     */
    public function get(string $agentId): ?PlacementRecord
    {
        return $this->records[$agentId] ?? null;
    }

    /**
     * @param ?string $host Read only live reservations of this host, or all records in registry order
     * @return Generator<int, ?PlacementRecord> Live records at the positions admitted to the walk
     */
    public function walk(?string $host = null): Generator
    {
        $addresses = $this->addresses;
        $index = $host === null ? $addresses : ($this->reservations[$host] ?? null);
        $walk = $index?->addresses();
        return (function () use ($addresses, $walk, $host): Generator {
            if ($walk === null) {
                return;
            }
            foreach ($walk as $id) {
                if ($this->addresses !== $addresses) {
                    return;
                }
                $record = $id === null ? null : $this->get($id);
                yield $host === null || $record?->nodeId === $host ? $record : null;
            }
        })();
    }

    /**
     * @param string $address Record in the leader registry
     * @return ?int Insertion position in the ordinary candidate walk
     */
    public function position(string $address): ?int
    {
        return $this->addresses->position($address);
    }

    /** @return array<string, PlacementRecord> Current map in registry order */
    public function byAddress(): array
    {
        return $this->records;
    }

    /**
     * Returns every tracked record, including cancellation tombstones.
     *
     * @return list<PlacementRecord> Placement records
     */
    public function all(): array
    {
        return array_values($this->records);
    }

    /**
     * Discards the whole view. On election the leader rebuilds it from fresh hosting facts
     * and confirmed placement history.
     */
    public function clear(): void
    {
        if ($this->records === []) {
            return;
        }
        foreach ($this->records as $record) {
            if ($record->nodeId !== null && $record->state->hostsAgent()) {
                $this->capacityReleaseRevision++;
                break;
            }
        }
        $this->records = $this->reservations = [];
        $this->addresses = new PlacementAddressIndex($this->release);
        $this->revision++;
        $this->reservationRevision++;
        $this->hostReservationRevisions = [];
        ++$this->reservationChanges;
        ($this->changed)?->__invoke(null);
    }

    /**
     * @param ?string $nodeId One host to check, or null for the full selection basis
     * @return int Revision of the live reservation set at that scope
     */
    public function reservationRevision(?string $nodeId = null): int
    {
        return $nodeId === null ? $this->reservationRevision : ($this->hostReservationRevisions[$nodeId] ?? 0);
    }

    /**
     * @param ?PlacementRecord $previous Reservation before the registry change
     * @param ?PlacementRecord $replacement Reservation after the registry change
     */
    private function noteReservationChange(?PlacementRecord $previous, ?PlacementRecord $replacement): void
    {
        $from = $previous?->state->hostsAgent() ? $previous->nodeId : null;
        $to = $replacement?->state->hostsAgent() ? $replacement->nodeId : null;
        if ($from === $to) {
            return;
        }
        ++$this->reservationRevision;
        if ($from !== null) {
            $this->reservations[$from]->forget($previous->agentId());
            if ($this->reservations[$from]->isEmpty()) {
                unset($this->reservations[$from]);
            }
            $this->hostReservationRevisions[$from] = $this->reservationRevision;
            $this->noteHostReservationChange($from);
        }
        if ($to !== null) {
            $this->reservations[$to] ??= new PlacementAddressIndex($this->release);
            $this->reservations[$to]->put($replacement->agentId());
            $this->hostReservationRevisions[$to] = $this->reservationRevision;
            $this->noteHostReservationChange($to);
        }
    }

    /**
     * @param ?string $nodeId Count changes to this host, or across all hosts
     * @return int Monotonic count of changes that could affect the ranking at the time they were made
     */
    public function reservationChanges(?string $nodeId = null): int
    {
        return $nodeId === null ? $this->reservationChanges : ($this->hostReservationChanges[$nodeId] ?? 0);
    }

    /** @param string $nodeId Host whose live set changed */
    private function noteHostReservationChange(string $nodeId): void
    {
        if ($this->ranksReservations === null || ($this->ranksReservations)($nodeId)) {
            ++$this->reservationChanges;
            $this->hostReservationChanges[$nodeId] = ($this->hostReservationChanges[$nodeId] ?? 0) + 1;
        }
    }

    /** @return int Revision of this leader-side view */
    public function revision(): int
    {
        return $this->revision;
    }

    /** @return int Revision of released live capacity, never of diagnostic edits */
    public function capacityReleaseRevision(): int
    {
        return $this->capacityReleaseRevision;
    }

    /**
     * @return int Number of tracked records, including cancellation tombstones
     */
    public function count(): int
    {
        return count($this->records);
    }
}
