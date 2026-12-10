<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Closure;
use Generator;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Topic\HostedAgentRemoval;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;

/** Exact hosted copies and addressed work owned by one placement term. */
final class HostedPlacementBasis
{
    public bool $rosterKnown = false;

    /** @var array<string, true> Peers that could have received an order before this term */
    public array $possibleHosts = [];

    /** @var array<string, PlacementRecord> Hosted reservations carried over by history or a live copy */
    public array $inherited = [];

    public ?PlacementSnapshot $recovery = null;

    /** @var array<string, PlacementRecord> Exact registry entries whose only source is confirmed history */
    public array $historicalRecords = [];

    /** @var ?Generator<int, string> A bounded walk over the new history and the entries it can remove */
    public ?Generator $recoveryWork = null;

    /** @var array<string, true> Addresses already settled against the current recovery version */
    public array $recoveryChecked = [];

    /** @var array<string, PlacementId> Latest known order even after its registry entry was removed */
    public array $orders = [];

    /** @var array<string, PlacementId> Addresses admitted locally after all former peer hosts were excluded */
    public array $localAdmissions = [];

    /** @var array<string, PlacementSelection> Most recent explicit named demand */
    public array $named = [];

    /** @var array<string, int> Addresses with new evidence or demand, ordered by when they became ready */
    public array $ready = [];

    /** @var array<string, HostedSnapshotApplication> Accepted full pictures still being applied by source */
    public array $snapshotWork = [];

    /** Whether a synchronous placement callback is inside this term's snapshot pass */
    public bool $applyingSnapshots = false;

    private int $readySequence = 0;

    /** @var ?array<string, HostedSnapshotApplication> Snapshot passes already started when a view became due */
    private ?array $viewSnapshotWork = null;

    /** Last addressed item queued when the captured snapshot steps finished. */
    private ?int $viewReadyThrough = null;

    /** @var array<string, Generator<int, string>> Addressed wakes still due after a source transition */
    private array $nodeWakes = [];

    /** @var ?Generator<int, string> Demands parked before cluster membership was available */
    private ?Generator $rosterWake = null;

    /** @var array<string, Closure(): void> Demand held at the issuance boundary */
    private array $waiting = [];

    /** @var array<string, array<string, true>> Nodes whose observations can wake each held address */
    private array $dependencies = [];

    /** @var array<string, array<string, true>> Held addresses indexed by node */
    private array $byNode = [];

    /** @var array<string, array<string, true>> Hosted facts indexed by address and source */
    private array $sourcesByAddress = [];

    /** @var array<string, array<string, array{PeerNodeSession, int, PeerPlacedAgentEntry}>> Last applied hosted entries per source */
    private array $indexedByNode = [];

    /** @var array<string, array<string, true>> Adopted reservations indexed by their last host */
    private array $inheritedByNode = [];

    /** @var array<string, array{PeerNodeSession, ?HostedAgentsPicture}> Latest usable observation of each exact source */
    private array $copies = [];

    /** @var array<string, array{PeerNodeSession, int, HostedStopRemovals}> Exact removals awaiting a covering picture after a gap */
    private array $repairStopRemovals = [];

    /** @var array<string, HostedStopRemovals> Already accepted covers that can be checked during a gap */
    private array $repairChecks = [];

    /** @var array<string, array<string, HostedAgentRemoval>> Exact Stops ahead of the host's next addressed fact */
    private array $settledStops = [];

    /**
     * @param string $selfNodeId Node opening the term
     * @param list<string> $nodes Online membership, empty when its registry cannot answer
     */
    public function acceptRoster(string $selfNodeId, array $nodes): void
    {
        if ($nodes === []) {
            return;
        }
        foreach ($nodes as $nodeId) {
            if ($nodeId !== $selfNodeId) {
                $this->possibleHosts[$nodeId] = true;
            }
        }
        $this->rosterKnown = true;
        $this->rosterWake = $this->waiting === [] ? null : (static function (array $waiting): Generator {
            foreach ($waiting as $agentId => $demand) {
                yield (string)$agentId;
            }
        })($this->waiting);
    }

    /**
     * @param string $nodeId Peer whose exact hosted copy is needed
     * @param ?string $agentId Address whose facts have been applied, or null to require the whole picture
     * @return ?HostedAgentsPicture Usable copy of that peer
     */
    public function picture(string $nodeId, ?string $agentId = null): ?HostedAgentsPicture
    {
        $copy = $this->copies[$nodeId] ?? null;
        $work = $this->snapshotWork[$nodeId] ?? null;
        return $copy === null || $copy[0]->announcedLeave || $copy[0]->session->endReason() !== null
            || ($work !== null && ($agentId === null || !isset($work->checked[$agentId]))) ? null : $copy[1];
    }

    /**
     * @param string $nodeId Source of an accepted current hosted fact
     * @param string $agentId Address whose facts must already be applied
     * @return ?PeerNodeSession Exact generation publishing that fact
     */
    public function source(string $nodeId, string $agentId): ?PeerNodeSession
    {
        return $this->picture($nodeId, $agentId) === null ? null : $this->copies[$nodeId][0];
    }

    /**
     * @param PeerNodeSession $held Exact source
     * @return ?HostedAgentsPicture Latest accepted continuous picture, including work still owed
     */
    public function accepted(PeerNodeSession $held): ?HostedAgentsPicture
    {
        $copy = $this->copies[$held->nodeId] ?? null;
        return ($copy[0] ?? null) === $held ? $copy[1] : null;
    }

    /**
     * @param PeerNodeSession $held Exact source of the incoming snapshot
     * @return ?HostedStopRemovals Unspent proofs that would carry on to the new picture
     */
    public function coveringStopRemovals(PeerNodeSession $held): ?HostedStopRemovals
    {
        if ($held->announcedLeave) {
            return null;
        }
        $pending = $this->snapshotWork[$held->nodeId] ?? null;
        if ($pending?->source === $held && $pending->leaveCount === $held->announcedLeaves) {
            return $pending->stopRemovals;
        }
        $repair = $this->repairStopRemovals[$held->nodeId] ?? null;
        return ($repair[0] ?? null) === $held && $repair[1] === $held->announcedLeaves ? $repair[2] : null;
    }

    /** @param HostedSnapshotApplication $work Full picture replacing this source's addressed input */
    public function stageSnapshot(HostedSnapshotApplication $work): void
    {
        $nodeId = $work->source->nodeId;
        $pending = $this->snapshotWork[$nodeId]->stopRemovals ?? null;
        $repair = $this->repairStopRemovals[$nodeId][2] ?? null;
        $carry = $this->coveringStopRemovals($work->source);
        unset($this->repairStopRemovals[$nodeId], $this->repairChecks[$nodeId], $this->viewSnapshotWork[$nodeId]);
        if ($pending !== $carry) {
            $pending?->clear();
        }
        if ($repair !== $carry) {
            $repair?->clear();
        }
        if ($carry !== null) {
            // Every accepted cover can revoke evidence, even before its addressed steps run.
            $work->carryStopRemovals($carry);
        }
        $this->copies[$nodeId] = [$work->source, $work->picture];
        $this->possibleHosts[$nodeId] = true;
        $this->snapshotWork[$nodeId] = $work;
    }

    /** @return bool Whether the captured snapshot steps or their ready addresses are still owed */
    public function viewAwaitsSnapshots(): bool
    {
        $this->viewSnapshotWork ??= $this->snapshotWork;
        foreach ($this->viewSnapshotWork as $nodeId => $work) {
            // Independent facts can be published while addressed Stop evidence or later deltas are still pending.
            if (($this->snapshotWork[$nodeId] ?? null) === $work && $work->nextWalk() !== null) {
                return true;
            }
            unset($this->viewSnapshotWork[$nodeId]);
        }
        // Wait for this batch's addressed decisions even if later deltas keep the queue busy.
        $this->viewReadyThrough ??= $this->readySequence;
        $first = array_key_first($this->ready);
        return $first !== null && $this->ready[$first] <= $this->viewReadyThrough;
    }

    /** Releases the snapshot group and ready prefix when the current publication attempt is over. */
    public function resetViewWait(): void
    {
        $this->viewSnapshotWork = null;
        $this->viewReadyThrough = null;
    }

    /** @param string $agentId Address whose evidence or demand can now be checked */
    public function queueReadyAddress(string $agentId): void
    {
        $this->ready[$agentId] ??= ++$this->readySequence;
    }

    /**
     * @param PeerNodeSession $held Exact source of the accepted continuous change
     * @param HostedAgentsPicture $picture Complete copy after the change
     * @param ?string $address Address with a hosted upsert, removal or failure
     * @param bool $wakeUnchanged Whether a renewed entry can wake a cleanup debt without changing the address
     */
    public function observeChange(PeerNodeSession $held, HostedAgentsPicture $picture, ?string $address, bool $wakeUnchanged): void
    {
        $nodeId = $held->nodeId;
        $previous = $this->accepted($held);
        $this->copies[$nodeId] = [$held, $picture];
        if ($address === null) {
            return;
        }
        $work = $this->snapshotWork[$nodeId] ?? null;
        if ($work !== null && !isset($work->checked[$address])) {
            $work->changed[$address] = true;
            return;
        }
        $entry = $picture->entriesByOrderKey()[$address] ?? null;
        if ($wakeUnchanged || $entry != ($previous?->entriesByOrderKey()[$address] ?? null)) {
            $this->recordEntry($address, $nodeId, $entry);
        }
    }

    /**
     * @param PeerNodeSession $held Exact copy being withdrawn
     * @param bool $repairing Whether a covering picture can resume this exact source
     */
    public function withdraw(PeerNodeSession $held, bool $repairing = false): void
    {
        $nodeId = $held->nodeId;
        if (($this->copies[$nodeId][0] ?? null) !== $held) {
            return;
        }
        if (!$repairing) {
            $this->loseNode($nodeId);
            return;
        }

        // Keep prior addressed evidence, without retaining a pass that can publish routes.
        $work = $this->snapshotWork[$nodeId] ?? null;
        if ($work?->source === $held && $work->leaveCount === $held->announcedLeaves && !$work->stopRemovals->isEmpty()) {
            $this->repairStopRemovals[$nodeId] = [$held, $work->leaveCount, $work->stopRemovals];
            if ($work->stopRemovals->hasPendingChecks()) {
                $this->repairChecks[$nodeId] = $work->stopRemovals;
            }
        } else {
            $work?->stopRemovals->clear();
        }
        $this->copies[$nodeId][1] = null;
        unset($this->snapshotWork[$nodeId], $this->viewSnapshotWork[$nodeId]);
        $this->wakeNode($nodeId);
    }

    /** @param string $nodeId Host whose departure ends its prior observations */
    public function loseNode(string $nodeId): void
    {
        ($this->snapshotWork[$nodeId]->stopRemovals ?? null)?->clear();
        ($this->repairStopRemovals[$nodeId][2] ?? null)?->clear();
        unset($this->copies[$nodeId], $this->snapshotWork[$nodeId], $this->viewSnapshotWork[$nodeId],
            $this->repairStopRemovals[$nodeId], $this->repairChecks[$nodeId]);
        $this->wakeNode($nodeId);
    }

    /**
     * A gap parks use of a proof. Checking already accepted pictures still frees cover capacity.
     *
     * @param int $budget Checks available to withdrawn copies
     * @return int Checks actually spent
     */
    public function advanceRepairChecks(int $budget): int
    {
        $checked = 0;
        while ($checked < $budget && ($nodeId = array_key_first($this->repairChecks)) !== null) {
            $proofs = $this->repairChecks[$nodeId];
            unset($this->repairChecks[$nodeId]);
            if ($proofs->hasPendingChecks()) {
                $proofs->checkNext();
                ++$checked;
            }
            if ($proofs->hasPendingChecks()) {
                $this->repairChecks[$nodeId] = $proofs;
            }
            if ($proofs->isEmpty()) {
                unset($this->repairStopRemovals[$nodeId]);
            }
        }
        return $checked;
    }

    /**
     * @param string $agentId Address whose duty ended or changed
     * @param PlacementStop $stop Exact retired duty
     */
    public function forgetStopRemoval(string $agentId, PlacementStop $stop): void
    {
        $nodeId = $stop->nodeId;
        $work = $this->snapshotWork[$nodeId] ?? null;
        if ($work !== null) {
            $work->stopRemovals->forget($agentId, $stop);
            if (!$work->stopRemovals->awaitsCover($agentId)) {
                $work->resumeHeldAddress($agentId);
            }
        }
        $repair = $this->repairStopRemovals[$nodeId][2] ?? null;
        if ($repair !== null) {
            $repair->forget($agentId, $stop);
            if ($repair->isEmpty()) {
                unset($this->repairStopRemovals[$nodeId], $this->repairChecks[$nodeId]);
            }
        }
    }

    /** Clears the evidence of all retired Stop duties. */
    public function clearStopRemovals(): void
    {
        foreach ($this->repairStopRemovals as [$source, $leaveCount, $removals]) {
            $removals->clear();
        }
        $this->repairStopRemovals = $this->repairChecks = [];
        foreach ($this->snapshotWork as $work) {
            $work->stopRemovals->clear();
        }
    }

    /** @param string $nodeId Source whose copy or grace changed */
    public function wakeNode(string $nodeId): void
    {
        $waiting = $this->byNode[$nodeId] ?? [];
        $inherited = $this->inheritedByNode[$nodeId] ?? [];
        $retired = isset($this->copies[$nodeId]) ? [] : ($this->indexedByNode[$nodeId] ?? []);
        if ($waiting !== [] || $inherited !== [] || $retired !== []) {
            $this->nodeWakes[$nodeId] = (static function () use ($waiting, $inherited, $retired): Generator {
                foreach ([$waiting, $inherited, $retired] as $set) {
                    foreach ($set as $agentId => $present) {
                        yield (string)$agentId;
                    }
                }
            })();
        }
    }

    /** @return bool Whether a source has a runnable snapshot step or addressed wake */
    public function hasPictureWork(): bool
    {
        return $this->snapshotWork !== [] || $this->repairChecks !== [] || $this->nodeWakes !== [] || $this->rosterWake !== null;
    }

    /** @param int $budget Number of ready addresses to take from the source walks */
    public function advanceWakes(int $budget): void
    {
        while ($budget > 0 && $this->rosterWake?->valid()) {
            $this->queueReadyAddress($this->rosterWake->current());
            $this->rosterWake->next();
            --$budget;
        }
        if (!$this->rosterWake?->valid()) {
            $this->rosterWake = null;
        }
        while ($budget-- > 0 && ($nodeId = array_key_first($this->nodeWakes)) !== null) {
            $wake = $this->nodeWakes[$nodeId];
            if ($wake->valid()) {
                $agentId = $wake->current();
                if (!isset($this->copies[$nodeId])) {
                    $this->recordEntry($agentId, (string)$nodeId, null, false);
                }
                $this->queueReadyAddress($agentId);
                $wake->next();
            }
            if (!$wake->valid()) {
                unset($this->nodeWakes[$nodeId]);
            }
        }
    }

    /**
     * @param string $nodeId Source replacing a full picture
     * @return array<string, array{PeerNodeSession, int, PeerPlacedAgentEntry}> Entries from its preceding whole or partially applied picture
     */
    public function indexedAddresses(string $nodeId): array
    {
        return $this->indexedByNode[$nodeId] ?? [];
    }

    /**
     * @param PeerNodeSession $held Exact source whose full picture is being applied
     * @param string $agentId Address whose last applied entry may prove a removal
     * @return ?PeerPlacedAgentEntry Previously applied entry in this source's continuous lifetime
     */
    public function indexedEntry(PeerNodeSession $held, string $agentId): ?PeerPlacedAgentEntry
    {
        $indexed = $this->indexedByNode[$held->nodeId][$agentId] ?? null;
        return ($indexed[0] ?? null) === $held && $indexed[1] === $held->announcedLeaves ? $indexed[2] : null;
    }

    /**
     * @param string $nodeId Source whose absence may retire an inherited reservation
     * @return array<string, true> Addresses with a reservation on this host
     */
    public function inheritedAddresses(string $nodeId): array
    {
        return $this->inheritedByNode[$nodeId] ?? [];
    }

    /**
     * @param HostedSnapshotApplication $work Current application pass
     * @param string $agentId Address whose proofs are now accounted for
     * @param ?PeerPlacedAgentEntry $entry Current reservation from the exact source
     */
    public function finishAddress(HostedSnapshotApplication $work, string $agentId, ?PeerPlacedAgentEntry $entry): void
    {
        $work->checked[$agentId] = true;
        unset($work->changed[$agentId]);
        $this->recordEntry($agentId, $work->source->nodeId, $entry);
    }

    /**
     * @param string $agentId Address whose adopted reservation changed
     * @param ?PlacementRecord $record Historical or adopted record, absent after retirement
     */
    public function inherit(string $agentId, ?PlacementRecord $record): void
    {
        $old = $this->inherited[$agentId] ?? null;
        if ($old !== null) {
            unset($this->inherited[$agentId], $this->inheritedByNode[$old->nodeId][$agentId]);
            if ($this->inheritedByNode[$old->nodeId] === []) {
                unset($this->inheritedByNode[$old->nodeId]);
            }
        }
        if ($record !== null) {
            $this->inherited[$agentId] = $record;
            $this->inheritedByNode[$record->nodeId][$agentId] = true;
        }
    }

    /**
     * @param string $agentId Address being reconciled
     * @return array<string, true> Sources that report a positive fact for this address
     */
    public function sources(string $agentId): array
    {
        return $this->sourcesByAddress[$agentId] ?? [];
    }

    /**
     * @param string $nodeId Possible former host of the address
     * @param string $agentId Address whose evidence must be applied before admission
     * @return bool Whether addressed work from this host is still pending
     */
    public function hasPendingAddressEvidence(string $nodeId, string $agentId): bool
    {
        $work = $this->snapshotWork[$nodeId] ?? null;
        return $work !== null && (isset($work->changed[$agentId]) || isset($work->heldAddresses[$agentId])
            || isset($work->removals[$agentId]) || $work->stopRemovals->awaitsCover($agentId)
            || (!isset($work->checked[$agentId]) && (isset($work->picture->entriesByOrderKey()[$agentId])
                || isset($work->picture->failuresByAddress()[$agentId]) || isset($work->previous?->entriesByOrderKey()[$agentId]))));
    }

    /**
     * @param string $agentId Address whose earlier local admission already excluded silent peers
     * @return array<string, true> Hosts reporting a reservation still waiting for its addressed application
     */
    public function pendingSources(string $agentId): array
    {
        $sources = [];
        foreach ($this->snapshotWork as $nodeId => $work) {
            if (!isset($work->checked[$agentId]) && isset($this->accepted($work->source)?->entriesByOrderKey()[$agentId])) {
                $sources[$nodeId] = true;
            }
        }
        return $sources;
    }

    /**
     * @param string $agentId Address whose held demand should be rechecked
     */
    public function wake(string $agentId): void
    {
        if (isset($this->waiting[$agentId]) || isset($this->inherited[$agentId])) {
            $this->queueReadyAddress($agentId);
        }
    }

    /**
     * @param string $agentId Address with live demand
     * @param array<string, true> $nodes Possible former hosts that currently hold it
     * @param Closure(): void $resume Rechecks the original demand at the next addressed wake
     */
    public function wait(string $agentId, array $nodes, Closure $resume): void
    {
        $this->takeDemand($agentId);
        $this->waiting[$agentId] = $resume;
        $this->dependencies[$agentId] = $nodes;
        foreach ($nodes as $nodeId => $dependency) {
            $this->byNode[$nodeId][$agentId] = true;
        }
    }

    /**
     * @param string $agentId Address whose work may be held by its former hosts
     * @return bool Whether a demand is waiting for addressed evidence
     */
    public function isWaiting(string $agentId): bool
    {
        return isset($this->waiting[$agentId]);
    }

    /**
     * @param string $agentId Address to resume or cancel
     * @return ?Closure(): void Held demand, if any
     */
    public function takeDemand(string $agentId): ?Closure
    {
        $demand = $this->waiting[$agentId] ?? null;
        foreach ($this->dependencies[$agentId] ?? [] as $nodeId => $dependency) {
            unset($this->byNode[$nodeId][$agentId]);
            if ($this->byNode[$nodeId] === []) {
                unset($this->byNode[$nodeId]);
            }
        }
        unset($this->waiting[$agentId], $this->dependencies[$agentId]);
        return $demand;
    }

    /**
     * @param string $agentId Hosted address to examine
     * @param string $nodeId Node holding the copy
     * @return ?PeerPlacedAgentEntry Current positive fact for that address
     */
    public function entry(string $agentId, string $nodeId): ?PeerPlacedAgentEntry
    {
        $entry = $this->picture($nodeId, $agentId)?->entriesByOrderKey()[$agentId] ?? null;
        return $entry !== null && ($this->settledStops[$nodeId][$agentId] ?? null)?->matches($entry) ? null : $entry;
    }

    /**
     * @param string $agentId Address whose exact Stop was confirmed
     * @param string $nodeId Host that confirmed it
     * @param HostedAgentRemoval $removed Exact instance stopped
     * @param bool $confirmedReply Whether a positive reply proves the Stop independently of a temporarily unavailable copy
     */
    public function settleStop(string $agentId, string $nodeId, HostedAgentRemoval $removed, bool $confirmedReply = false): void
    {
        $picture = $this->copies[$nodeId][1] ?? null;
        $entry = $picture?->entriesByOrderKey()[$agentId] ?? null;
        if (($entry !== null && $removed->matches($entry)) || ($picture === null && $confirmedReply)) {
            $this->settledStops[$nodeId][$agentId] = $removed;
            $this->recordEntry($agentId, $nodeId, null, false);
        }
    }

    /**
     * @param string $agentId Address in the replaced version
     * @param string $nodeId Source of the replaced version
     * @param ?PeerPlacedAgentEntry $entry Current fact, or null after withdrawal
     * @param bool $observed Whether a topic version supplied this change
     */
    private function recordEntry(string $agentId, string $nodeId, ?PeerPlacedAgentEntry $entry, bool $observed = true): void
    {
        $settled = $this->settledStops[$nodeId][$agentId] ?? null;
        if ($settled !== null && $observed) {
            if ($entry !== null && $settled->matches($entry)) {
                $entry = null;
            } else {
                unset($this->settledStops[$nodeId][$agentId]);
                if ($this->settledStops[$nodeId] === []) {
                    unset($this->settledStops[$nodeId]);
                }
            }
        }
        if ($entry !== null) {
            $this->sourcesByAddress[$agentId][$nodeId] = true;
            $held = $this->copies[$nodeId][0];
            $this->indexedByNode[$nodeId][$agentId] = [$held, $held->announcedLeaves, $entry];
        } else {
            unset($this->sourcesByAddress[$agentId][$nodeId]);
            unset($this->indexedByNode[$nodeId][$agentId]);
            if (($this->sourcesByAddress[$agentId] ?? []) === []) {
                unset($this->sourcesByAddress[$agentId]);
            }
            if (($this->indexedByNode[$nodeId] ?? []) === []) {
                unset($this->indexedByNode[$nodeId]);
            }
        }
        $this->queueReadyAddress($agentId);
    }
}
