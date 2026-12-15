<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Closure;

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

    /** Changes to the tracked placement view, checked without walking its records. */
    private int $revision = 0;

    /** Releases of live reservations, independent of revisions to failure diagnoses. */
    private int $capacityReleaseRevision = 0;

    /** @param ?Closure(?string): void $changed Actual address change, null for a reset or released capacity */
    public function __construct(private readonly ?Closure $changed = null)
    {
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
        $this->revision++;
        ($this->changed)?->__invoke($id);
        if ($capacityReleased) {
            ($this->changed)?->__invoke(null);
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
        } else {
            $this->records[$id] = $replacement;
        }
        if ($reservationLost) {
            $this->capacityReleaseRevision++;
        }
        $this->revision++;
        ($this->changed)?->__invoke($id);
        if ($reservationLost) {
            ($this->changed)?->__invoke(null);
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
        $this->revision++;
        ($this->changed)?->__invoke($agentId);
        if ($capacityReleased) {
            ($this->changed)?->__invoke(null);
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
        $this->records = [];
        $this->revision++;
        ($this->changed)?->__invoke(null);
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
