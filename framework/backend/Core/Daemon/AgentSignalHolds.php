<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Generator;
use Hilos\Cluster\Placement\PlacementRecovery;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Exception\LogicException;
use Hilos\Socket\WebSocket\Delivery\DeliveryCleanup;
use Throwable;
use WeakMap;

/**
 * Private master payload owner. Ready queues and retained scans carry scalar identities only,
 * so a completed envelope can die before receipt accounting while the next hold still waits.
 */
final class AgentSignalHolds
{
    /** Default per-agent hold capacity; the node ceiling comes from env `AGENT_SIGNAL_HOLD_MAX_PER_AGENT`. */
    public const int MAX_HELD_PER_AGENT = 1000;

    /** Pending placement buckets share the original address index and its worker-loss watermark. */
    private const int OTHER_DELIVERY = 0;
    private const int AGENT_SIGNAL = 1;
    private const int CONFIRMED_PEER_SIGNAL = 2;

    private int $sequence = 0;

    private int $parkedCount = 0;

    /** @var ?WeakMap<PeerNodeSession, SignalHoldIndex> Page action holds by their original logical session */
    private ?WeakMap $byActionSession = null;

    /** @var array<string, int> Places tracked at each address, including cohorts awaiting capacity reconciliation */
    private array $heldByAgent = [];

    /** @var array<string, WeakMap<SignalHoldCancellation, int>> Cancelable places aggregated by generation for each address */
    private array $capacityCohorts = [];

    private int $capacityGeneration = 0;

    /** @var array<string, int> Last cancellation generation checked at a full address */
    private array $capacityChecked = [];

    private int $directObservation = 0;

    /** @var WeakMap<SignalHoldIndex, SignalHoldCancellation> Open generation of each indexed cancel key */
    private readonly WeakMap $cancellations;

    /** @var array<string, SignalHoldIndex> Unconditionally live identities without a caller cancel key */
    private array $uncancelable = [];

    /** @var array<string, SignalPredecessorWindow> Address history only while a direct decision needs it */
    private array $predecessorWindows = [];

    /** @var array<int, AgentSignalHold> All pending obligations, including executing releases */
    private array $entries = [];

    /** Original admission order, including parked, released and executing obligations. */
    private SignalHoldIndex $pending;

    /** @var array<int, SignalHoldIndex> Original stop/browser child debt by its captured prefix identity */
    private array $byPrefix = [];

    /** @var array<string, int> AGENT_SIGNAL holds that can still consult their address's placement history */
    private array $signalCounts = [];

    /** @var array<string, SignalHoldIndex> Pending identities by addressed agent */
    private array $byAgent = [];

    /** @var array<string, SignalHoldIndex> Recovery identities across parking, release and repark */
    private array $byRecoveryAgent = [];

    /** @var array<string, SignalHoldIndex> Pending identities by caller correlation */
    private array $byCorrelation = [];

    /** @var array<string, int> Immediately invalidated original identities, pending physical cleanup */
    private array $canceledCorrelations = [];

    /** @var array<string, SignalHoldIndex> Page obligation identities by connection */
    private array $byAcceptKey = [];

    /** @var array<string, array<string, SignalHoldIndex>> Page obligation identities by connection and page */
    private array $byPage = [];

    /** @var array<string, array<string, array<string, int>>> Exact held page deliveries by connection, delivery, and agent */
    private array $byPageDelivery = [];

    /** @var array<string, int> Whole-connection invalidations awaiting indexed physical cleanup */
    private array $canceledConnections = [];

    /** @var array<string, array<string, int>> Page invalidations awaiting indexed physical cleanup */
    private array $canceledPages = [];

    /** @var array<int, true> Released FIFO; its internal pointer always names its head */
    private array $released = [];

    private SignalHoldIndex $placement;

    private SignalHoldIndex $resume;

    /** @var array<int, int> Parked placement identities and their delivery buckets */
    private array $placementWaits = [];

    /** @var array<string, array<int, SignalHoldIndex>> Placement waits by address and delivery bucket */
    private array $placementByAgent = [];

    /** @var array<string, int> Original holds owed the worker-loss refusal at each affected address */
    private array $workerLossThrough = [];

    /** @var array<int, true> Parked protected-resume identities */
    private array $resumeWaits = [];

    /**
     * @param ?Closure(AgentSignalHold, ?int, ?Closure): void $changed Obligation mutation, recovery successor and optional failed-pause guard
     * @param ?Closure(?SignalDispatch, AgentSignalHold): void $settleCanceled Terminal owner when these holds belong to a dispatcher
     * @param int $maxHeldPerAgent Maximum held obligations and unwritten IPC slots per addressed agent
     */
    public function __construct(
        private readonly ?Closure $changed = null,
        private readonly ?Closure $settleCanceled = null,
        private readonly int $maxHeldPerAgent = self::MAX_HELD_PER_AGENT,
    ) {
        $this->cancellations = new WeakMap();
        $this->pending = new SignalHoldIndex();
        $this->placement = new SignalHoldIndex();
        $this->resume = new SignalHoldIndex();
    }

    /**
     * @param string $agentId Address of a new hold or unwritten IPC admission
     * @return bool Whether the address has reached its shared capacity
     */
    public function isFull(string $agentId): bool
    {
        if (($this->heldByAgent[$agentId] ?? 0) < $this->maxHeldPerAgent) {
            return false;
        }
        $cohorts = $this->capacityCohorts[$agentId] ?? null;
        if ($cohorts !== null && ($this->capacityChecked[$agentId] ?? null) !== $this->capacityGeneration) {
            // Only a saturated address needs reconciliation. The map contains at most one entry per occupied place.
            foreach ($cohorts as $generation => $count) {
                if ($generation->isClosed()) {
                    unset($cohorts[$generation]);
                    $this->freePlaces($agentId, $count);
                }
            }
            if (count($cohorts) === 0) {
                unset($this->capacityCohorts[$agentId], $this->capacityChecked[$agentId]);
            } else {
                $this->capacityChecked[$agentId] = $this->capacityGeneration;
            }
        }
        return ($this->heldByAgent[$agentId] ?? 0) >= $this->maxHeldPerAgent;
    }

    /**
     * @param string $agentId Address admitting the frame
     * @param ?SignalHoldCancellation $generation Cancellation cohort that owns the place, if any
     * @return AgentSignalHoldSlot One place in the shared capacity
     * @throws LogicException When the caller has not established that a place is available
     */
    public function reserveSlot(string $agentId, ?SignalHoldCancellation $generation = null): AgentSignalHoldSlot
    {
        if ($this->isFull($agentId)) {
            throw new LogicException("Agent signal hold is full for {$agentId}");
        }
        $this->heldByAgent[$agentId] = ($this->heldByAgent[$agentId] ?? 0) + 1;
        if ($generation !== null) {
            $cohorts = $this->capacityCohorts[$agentId] ??= new WeakMap();
            $cohorts[$generation] = ($cohorts[$generation] ?? 0) + 1;
        }
        return new AgentSignalHoldSlot(function () use ($agentId, $generation): void {
            if ($generation !== null) {
                $cohorts = $this->capacityCohorts[$agentId] ?? null;
                if (!isset($cohorts[$generation])) {
                    return;
                }
                if (--$cohorts[$generation] === 0) {
                    unset($cohorts[$generation]);
                    if (count($cohorts) === 0) {
                        unset($this->capacityCohorts[$agentId], $this->capacityChecked[$agentId]);
                    }
                }
            }
            $this->freePlaces($agentId, 1);
        });
    }

    /**
     * @param string $agentId Address whose places have settled
     * @param int $count Number of places freed
     */
    private function freePlaces(string $agentId, int $count): void
    {
        if (($this->heldByAgent[$agentId] -= $count) === 0) {
            unset($this->heldByAgent[$agentId]);
        }
    }

    /**
     * @param ParkedAgentSignal $parked Newly blocked destination
     * @param ?int $stopPrefixId Captured originating stop prefix
     * @param ?int $browserPrefixId Captured originating browser prefix
     * @param ?DirectSignalDecision $direct Predecessor decision for a conditionally held direct send
     * @param bool $protectedClose Whether this close entered through the protected-resume branch
     * @param ?int $admittedId Receives the indexed hold's identity before its change notification can run
     * @param ?SignalDispatch $origin Cursor handing this destination to the hold
     * @return AgentSignalHold Exact pending obligation
     * @throws LogicException When the caller tries to add an obligation at a full address
     */
    public function add(
        ParkedAgentSignal $parked, ?int $stopPrefixId = null, ?int $browserPrefixId = null, ?DirectSignalDecision $direct = null,
        bool $protectedClose = false, ?int &$admittedId = null, ?SignalDispatch $origin = null,
    ): AgentSignalHold {
        $hold = new AgentSignalHold(++$this->sequence, $parked, $direct);
        if (!$protectedClose && $this->isFull($hold->agentId)) {
            throw new LogicException("Agent signal hold is full for {$hold->agentId}");
        }
        $hold->stopPrefixId = $stopPrefixId;
        $hold->browserPrefixId = $browserPrefixId;
        $this->entries[$hold->id] = $hold;
        $this->pending->add($hold->id);
        if ($hold->actionSession !== null) {
            $this->byActionSession ??= new WeakMap();
            ($this->byActionSession[$hold->actionSession] ??= new SignalHoldIndex())->add($hold->id);
        }
        foreach ([$stopPrefixId, $browserPrefixId] as $prefixId) {
            if ($prefixId !== null) {
                ($this->byPrefix[$prefixId] ??= new SignalHoldIndex())->add($hold->id);
            }
        }
        ($this->byAgent[$hold->agentId] ??= new SignalHoldIndex())->add($hold->id);
        if ($hold->agentSignal) {
            $this->signalCounts[$hold->agentId] = ($this->signalCounts[$hold->agentId] ?? 0) + 1;
        }
        if ($parked->recovery !== null) {
            ($this->byRecoveryAgent[$hold->agentId] ??= new SignalHoldIndex())->add($hold->id);
        }
        if ($hold->parkingKey !== null) {
            ($this->byCorrelation[$hold->parkingKey] ??= new SignalHoldIndex())->add($hold->id);
            $hold->presence->caller = $this->cancellations[$this->byCorrelation[$hold->parkingKey]] ??= new SignalHoldCancellation();
        }
        if ($hold->acceptKey !== null) {
            ($this->byAcceptKey[$hold->acceptKey] ??= new SignalHoldIndex())->add($hold->id);
            ($this->byPage[$hold->acceptKey][$hold->page] ??= new SignalHoldIndex())->add($hold->id);
            $hold->presence->caller = $this->cancellations[$this->byAcceptKey[$hold->acceptKey]] ??= new SignalHoldCancellation();
            $pageIndex = $this->byPage[$hold->acceptKey][$hold->page];
            $pageGeneration = $this->cancellations[$pageIndex] ?? null;
            if ($pageGeneration?->connection !== $hold->presence->caller) {
                $pageGeneration = $this->cancellations[$pageIndex] = new SignalHoldCancellation($hold->presence->caller);
            }
            $hold->presence->page = $pageGeneration;
        }
        $hold->slot = $protectedClose ? new AgentSignalHoldSlot(null)
            : $this->reserveSlot($hold->agentId, $hold->presence->page ?? $hold->presence->caller);
        if ($direct !== null) {
            $direct->holdSlot = $hold->slot;
        }
        if ($hold->presence->caller === null && $direct === null) {
            ($this->uncancelable[$hold->agentId] ??= new SignalHoldIndex())->add($hold->id);
        }
        if ($hold->acceptKey !== null && $hold->deliveryId !== null) {
            $this->byPageDelivery[$hold->acceptKey][$hold->deliveryId][$hold->agentId] = $hold->id;
        }
        $this->parkedCount++;
        $admittedId = $hold->id;
        $origin?->trackSuccessor($hold);
        $parked->signal->localSend?->admit();
        $parked->peerReply?->onSignalWithdrawal(function (PeerRequestReply $reply) use ($admittedId): void {
            $current = $this->get($admittedId);
            if (($current?->parked?->peerReply ?? $current?->dispatch?->peerReply) === $reply) {
                $this->settle($admittedId);
            }
        });
        $this->notifyChanged($hold);

        return $hold;
    }

    /**
     * @param int $id Owner-local hold identity
     * @return ?AgentSignalHold Physical obligation, absent after settlement; canceled work must not execute
     */
    public function get(int $id): ?AgentSignalHold
    {
        return $this->entries[$id] ?? null;
    }

    /**
     * @param PendingPageDelivery $delivery Exact selected subscription attempt
     * @return ?AgentSignalHold Original obligation, including release still in dispatch
     */
    public function pageDeliveryHold(PendingPageDelivery $delivery): ?AgentSignalHold
    {
        $id = $this->byPageDelivery[$delivery->acceptKey][$delivery->deliveryId][$delivery->agentId] ?? null;
        $hold = $id === null ? null : $this->get($id);

        return $hold?->page === $delivery->page ? $hold : null;
    }

    /**
     * @param AgentSignalHold $hold Existing pending obligation
     * @return bool Whether its caller canceled before this original identity settled
     */
    public function isCanceled(AgentSignalHold $hold): bool
    {
        return $hold->actionSession?->session->endReason() !== null
            || ($hold->parkingKey !== null && $hold->id <= ($this->canceledCorrelations[$hold->parkingKey] ?? 0))
            || ($hold->acceptKey !== null && ($hold->id <= ($this->canceledConnections[$hold->acceptKey] ?? 0)
                || $hold->id <= ($this->canceledPages[$hold->acceptKey][$hold->page] ?? 0)));
    }

    /**
     * Invalidates the original cohort before returning its scalar cleanup cursor. Refusers
     * and released work must check the predicate even while an earlier effect owns the FIFO.
     *
     * @param string $correlationId Caller that stopped waiting
     * @param ?string $attemptId Master-issued parking identity for this continuation
     * @param ?CommandSignalCancellation $cancellation Raw ranges waiting for the hold cohort to end
     * @param ?Closure(AgentSignalHold): void $settling Terminal owner of each live destination
     * @return Generator<int, void> One original pending identity settled per step
     */
    public function cancelCorrelation(string $correlationId, ?string $attemptId = null, ?CommandSignalCancellation $cancellation = null,
        ?Closure $settling = null): Generator
    {
        $correlationId = CommandSignalCancellation::key($correlationId, $attemptId);
        $cutoff = $this->sequence;
        $this->canceledCorrelations[$correlationId] = $cutoff;
        $index = $this->byCorrelation[$correlationId] ?? new SignalHoldIndex();
        $this->closeGeneration($index);
        return $this->walkCorrelationCancellation($index->candidates($cutoff), $correlationId, $cutoff, $cancellation, $settling);
    }

    /**
     * Invalidates only already admitted obligations; later navigation may use the same key and page.
     * Physical settlement visits the selected scalar index, without copying its cohort.
     *
     * @param string $acceptKey Connection ending its original obligations
     * @param ?string $page Page being left, absent for the whole connection
     * @param ?Closure(AgentSignalHold): void $settling Handle this accepted cancellation before the fallback settlement
     * @return Generator<int, void> One original physical settlement per step
     */
    public function cancelConnection(string $acceptKey, ?string $page = null, ?Closure $settling = null): Generator
    {
        $cutoff = $this->sequence;
        if ($page === null) {
            $this->canceledConnections[$acceptKey] = $cutoff;
            $index = $this->byAcceptKey[$acceptKey] ?? new SignalHoldIndex();
        } else {
            $this->canceledPages[$acceptKey][$page] = $cutoff;
            $index = $this->byPage[$acceptKey][$page] ?? new SignalHoldIndex();
        }
        $this->closeGeneration($index);
        return $this->connectionCancellation($index->candidates($cutoff), $acceptKey, $page, $cutoff, $settling);
    }

    /** @param SignalHoldIndex $index Exact original cancellation cohort */
    private function closeGeneration(SignalHoldIndex $index): void
    {
        $generation = $this->cancellations[$index] ?? null;
        if ($generation !== null) {
            $generation->close($this->directObservation + 1);
            unset($this->cancellations[$index]);
            ++$this->capacityGeneration;
        }
    }

    /** @return int Stored parked destinations, including canceled debt not yet physically settled */
    public function getParkedCount(): int
    {
        return $this->parkedCount;
    }

    /** @return int Last admitted obligation, without scanning or retaining its payload */
    public function getWatermark(): int
    {
        return $this->sequence;
    }

    /**
     * @param list<string> $agentIds Addresses in one worker loss report
     * @return int Original watermark shared with the deferred refusal walk
     */
    public function captureWorkerLoss(array $agentIds): int
    {
        foreach ($agentIds as $agentId) {
            if (isset($this->byAgent[$agentId])) {
                $this->workerLossThrough[$agentId] = $this->sequence;
            }
        }
        return $this->sequence;
    }

    /**
     * @param AgentSignalHold $hold Candidate for discovery or release
     * @return bool Whether its original worker loss still owes this hold an answer
     */
    public function awaitsWorkerLoss(AgentSignalHold $hold): bool
    {
        return $hold->id <= ($this->workerLossThrough[$hold->agentId] ?? 0);
    }

    /** @return bool Whether a released destination is ready for admission */
    public function hasReleased(): bool
    {
        return $this->released !== [];
    }

    /** @return ?int Head released identity without consuming it */
    public function firstReleasedId(): ?int
    {
        return key($this->released);
    }

    /**
     * @param int $id Pending blocked destination
     * @param ?SignalDispatch $effect Lifecycle fact releasing this destination
     * @throws Throwable When an already canceled cursor fails during physical settlement
     */
    public function release(int $id, ?SignalDispatch $effect = null): void
    {
        $hold = $this->entries[$id] ?? null;
        if ($hold === null || !$hold->isParked() || $this->awaitsWorkerLoss($hold)) {
            return;
        }
        if ($this->isCanceled($hold)) {
            $this->settleCancellation($hold, $effect);
            return;
        }
        $this->parkedCount--;
        $hold->released = true;
        $this->released[$id] = true;
        $this->notifyChanged($hold);
    }

    /**
     * Moving into a cursor does not remove the obligation from its agent's blocker index.
     *
     * @param int $id Released identity
     * @param SignalDispatch $dispatch Its one-agent cursor
     * @throws LogicException When the identity is absent or is not released
     */
    public function begin(int $id, SignalDispatch $dispatch): void
    {
        $hold = $this->entries[$id] ?? null;
        if ($hold === null || !$hold->released || $this->isCanceled($hold)) {
            throw new LogicException('Agent signal hold is not released');
        }
        unset($this->released[$id]);
        $hold->released = false;
        $hold->dispatch = $dispatch;
        $dispatch->getSignal()?->localSend?->admit();
        $dispatch->heldId = $id;
        $dispatch->stopPrefixId = $hold->stopPrefixId;
        $dispatch->browserPrefixId = $hold->browserPrefixId;
        $hold->trackSuccessor($dispatch);
        $hold->parked = null;
        $this->notifyChanged($hold);
    }

    /**
     * @param int $id Existing obligation being held again
     * @param ParkedAgentSignal $parked Replacement wait, preserving the original pending identity
     * @throws LogicException When the hold is absent or names another agent
     * @throws Throwable When an already canceled cursor fails during physical settlement
     */
    public function park(int $id, ParkedAgentSignal $parked): void
    {
        $hold = $this->entries[$id] ?? null;
        if ($hold === null || $hold->agentId !== $parked->agentId) {
            throw new LogicException('Agent signal hold cannot change its addressee');
        }
        if ($this->isCanceled($hold)) {
            $this->settleCancellation($hold);
            return;
        }
        if ($hold->isParked() && $hold->parked === $parked) {
            return;
        }
        if ($parked->recovery !== null && ($hold->parked ?? $hold->dispatch?->release)?->recovery === null) {
            ($this->byRecoveryAgent[$hold->agentId] ??= new SignalHoldIndex())->add($id);
        }
        if (!$hold->isParked()) {
            $this->parkedCount++;
        }
        unset($this->released[$id]);
        if ($hold->dispatch !== null) {
            $hold->reparkedReleases ??= new WeakMap();
            $hold->reparkedReleases[$hold->dispatch] = true;
        }
        $hold->parked = $parked;
        $parked->signal->localSend?->admit();
        $hold->released = false;
        $hold->dispatch = null;
        $this->notifyChanged($hold);
    }

    /**
     * Attach recovery to the existing envelope without changing its current release slot.
     *
     * @param int $id Original live obligation
     * @param PlacementRecovery $recovery Placement proof owed to this obligation
     * @throws Throwable When updating a parked obligation fails
     */
    public function retainRecovery(int $id, PlacementRecovery $recovery): void
    {
        $hold = $this->entries[$id] ?? null;
        $parked = $hold?->parked ?? $hold?->dispatch?->release;
        if ($parked === null || $parked->recovery !== null) {
            return;
        }
        $parked = $parked->withRecovery($recovery);
        if ($hold->isParked()) {
            $this->park($hold->id, $parked);
            return;
        }

        ($this->byRecoveryAgent[$hold->agentId] ??= new SignalHoldIndex())->add($hold->id);
        if ($hold->released) {
            $hold->parked = $parked;
        } else {
            $hold->dispatch->release = $parked;
        }
    }

    /**
     * @param AgentSignalHold $hold Live destination already covered by its cutoff
     * @param ?SignalDispatch $effect Effect that accepted this destination, absent for independent discovery or release
     * @throws Throwable First terminal failure after the destination has been released
     */
    private function settleCancellation(AgentSignalHold $hold, ?SignalDispatch $effect = null): void
    {
        if ($this->settleCanceled !== null) {
            ($this->settleCanceled)($effect, $hold);
        } else {
            $this->settle($hold->id);
        }
    }

    /**
     * @param PeerNodeSession $session Ended session of the original socket master
     * @return Generator<int, void> Bounded retirement of its still-held page actions
     * @throws Throwable When settling an abandoned action fails during cleanup
     */
    public function retireActionSession(PeerNodeSession $session): Generator
    {
        foreach (($this->byActionSession[$session] ?? null)?->candidates() ?? [] as $id) {
            $this->settle($id);
            yield;
        }
    }

    /**
     * @param int $id Obligation delivered, refused or canceled
     * @param ?Closure(): bool $unarmed Whether the same failed registration still owns this settlement
     * @throws Throwable First disposal or change-hook failure, after the original indexes have settled
     */
    public function settle(int $id, ?Closure $unarmed = null): void
    {
        $hold = $this->entries[$id] ?? null;
        if ($hold === null) {
            return;
        }
        if ($hold->isParked()) {
            $this->parkedCount--;
        }
        if ($hold->agentSignal && --$this->signalCounts[$hold->agentId] === 0) {
            unset($this->signalCounts[$hold->agentId]);
        }
        $failure = null;
        try {
            $hold->cancel();
        } catch (Throwable $disposalFailure) {
            $failure = $disposalFailure;
        }
        unset($this->entries[$id], $this->released[$id]);
        $this->pending->remove($id);
        if ($hold->actionSession !== null) {
            $sessionHolds = $this->byActionSession[$hold->actionSession];
            $sessionHolds->remove($id);
            if ($sessionHolds->isEmpty()) {
                unset($this->byActionSession[$hold->actionSession]);
            }
        }
        foreach ([$hold->stopPrefixId, $hold->browserPrefixId] as $prefixId) {
            if ($prefixId !== null && isset($this->byPrefix[$prefixId])) {
                $this->byPrefix[$prefixId]->remove($id);
                if ($this->byPrefix[$prefixId]->isEmpty()) {
                    unset($this->byPrefix[$prefixId]);
                }
            }
        }
        $hold->presence->settledAt = $this->directObservation + 1;
        ($this->predecessorWindows[$hold->agentId] ?? null)?->remember($id, $hold->presence);
        $ordinary = $this->uncancelable[$hold->agentId] ?? null;
        if ($ordinary !== null && $hold->presence->caller === null && $hold->presence->direct === null) {
            $ordinary->remove($id);
            if ($ordinary->isEmpty()) {
                unset($this->uncancelable[$hold->agentId]);
            }
        }
        $this->byAgent[$hold->agentId]->remove($id);
        if ($this->byAgent[$hold->agentId]->isEmpty()) {
            unset($this->byAgent[$hold->agentId], $this->workerLossThrough[$hold->agentId]);
        }
        $nextRecoveryId = null;
        $recoveryOrder = $this->byRecoveryAgent[$hold->agentId] ?? null;
        if ($recoveryOrder !== null) {
            if ($recoveryOrder->successor(null) === $id) {
                $nextRecoveryId = $recoveryOrder->successor($id);
            }
            $recoveryOrder->remove($id);
            if ($recoveryOrder->isEmpty()) {
                unset($this->byRecoveryAgent[$hold->agentId]);
            }
        }
        if ($hold->parkingKey !== null) {
            $this->byCorrelation[$hold->parkingKey]->remove($id);
            if ($this->byCorrelation[$hold->parkingKey]->isEmpty()) {
                unset($this->byCorrelation[$hold->parkingKey]);
            }
        }
        if ($hold->acceptKey !== null) {
            $this->byAcceptKey[$hold->acceptKey]->remove($id);
            if ($this->byAcceptKey[$hold->acceptKey]->isEmpty()) {
                unset($this->byAcceptKey[$hold->acceptKey]);
            }
            $delivery = $hold->deliveryId;
            if ($delivery !== null && ($this->byPageDelivery[$hold->acceptKey][$delivery][$hold->agentId] ?? null) === $id) {
                unset($this->byPageDelivery[$hold->acceptKey][$delivery][$hold->agentId]);
                if ($this->byPageDelivery[$hold->acceptKey][$delivery] === []) {
                    unset($this->byPageDelivery[$hold->acceptKey][$delivery]);
                }
                if ($this->byPageDelivery[$hold->acceptKey] === []) {
                    unset($this->byPageDelivery[$hold->acceptKey]);
                }
            }
            $this->byPage[$hold->acceptKey][$hold->page]->remove($id);
            if ($this->byPage[$hold->acceptKey][$hold->page]->isEmpty()) {
                unset($this->byPage[$hold->acceptKey][$hold->page]);
                if ($this->byPage[$hold->acceptKey] === []) {
                    unset($this->byPage[$hold->acceptKey]);
                }
            }
        }
        try {
            $this->notifyChanged($hold, $nextRecoveryId, $unarmed);
        } catch (Throwable $changeFailure) {
            $failure ??= $changeFailure;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param string $agentId Address from a worker lifecycle report
     * @return bool Whether the report has any original holds to visit
     */
    public function hasAgentCandidates(string $agentId): bool
    {
        return isset($this->byAgent[$agentId]);
    }

    /**
     * @param string $agentId Address whose historical local worker order may be retired
     * @return bool Whether a pending signal can still depend on that comparison
     */
    public function hasAgentSignals(string $agentId): bool
    {
        return isset($this->signalCounts[$agentId]);
    }

    /**
     * @param string $agentId Address of a direct send to a confirmed worker
     * @param DeliveryCleanup $cleanup Guarded owner of retired scalar history
     * @return bool|DirectSignalDecision Original predecessor verdict or its bounded observation
     */
    public function directPredecessor(string $agentId, DeliveryCleanup $cleanup): bool|DirectSignalDecision
    {
        $index = $this->byAgent[$agentId] ?? null;
        $after = $this->workerLossThrough[$agentId] ?? 0;
        $first = $index?->successor($after);
        if ($first === null) {
            return false;
        }
        if (($this->uncancelable[$agentId] ?? null)?->lastIdentity() > $after) {
            return true;
        }

        $observation = ++$this->directObservation;
        $last = $index->lastIdentity();
        $live = $this->entries[$first]->presence->liveAt($observation);
        if ($live === true || ($last === $first && $live !== null)) {
            return $live;
        }
        if ($this->entries[$last]->presence->liveAt($observation) === true) {
            return true;
        }
        $window = $this->predecessorWindows[$agentId] ??= new SignalPredecessorWindow(function (SignalPredecessorWindow $window) use (
            $agentId, $cleanup,
        ): void {
            if (($this->predecessorWindows[$agentId] ?? null) === $window) {
                unset($this->predecessorWindows[$agentId]);
            }
            if ($window->removed !== []) {
                $cleanup->schedule($window->release());
            }
        });
        $decision = new DirectSignalDecision($window);
        $window->append($observation, $last, $this->observePredecessors($index, $window, $after, $last, $observation, $decision));
        return $decision;
    }

    /**
     * @param SignalHoldIndex $index Live membership captured by reference, with a fixed tail
     * @param SignalPredecessorWindow $window Scalar lifetimes of members removed during observation
     * @param int $after Original worker-loss watermark
     * @param int $last Last identity at the direct call
     * @param int $observation Direct call's position relative to cancellation and settlement
     * @param DirectSignalDecision $decision Shared result for startup and IPC
     * @return Generator<int, void> One original member tested per step
     */
    private function observePredecessors(
        SignalHoldIndex $index, SignalPredecessorWindow $window, int $after, int $last, int $observation, DirectSignalDecision $decision,
    ): Generator {
        yield;
        while ($after < $last) {
            $live = $index->successor($after);
            $removed = $window->retired->successor($after);
            $id = $live === null || ($removed !== null && $removed < $live) ? $removed : $live;
            if ($id === null || $id > $last) {
                break;
            }
            $presence = $window->removed[$id] ?? $this->entries[$id]->presence;
            if ($presence->liveAt($observation)) {
                $decision->finish(true);
                return;
            }
            $after = $id;
            yield;
        }
        $decision->finish(false);
    }

    /**
     * @param string $agentId Addressed agent
     * @param ?int $watermark Last predecessor, absent for the whole original cohort
     * @return Generator<int, int> Captured scalar identities, excluding future holds
     */
    public function agentCandidates(string $agentId, ?int $watermark = null): Generator
    {
        return ($this->byAgent[$agentId] ?? new SignalHoldIndex())->candidates($watermark);
    }

    /**
     * @param string $agentId Addressed agent
     * @return ?AgentSignalHold Oldest unsettled recovery, including a release already being walked
     */
    public function recoveryHead(string $agentId): ?AgentSignalHold
    {
        $id = ($this->byRecoveryAgent[$agentId] ?? null)?->successor(null);
        return $id === null ? null : $this->entries[$id];
    }

    /** @return Generator<int, int> Finite original unresolved placement obligations */
    public function placementCandidates(): Generator
    {
        return $this->placement->candidates();
    }

    /** @return Generator<int, int> Finite original protected-resume and placement recovery obligations */
    public function resumeCandidates(): Generator
    {
        return $this->resume->candidates();
    }

    /**
     * @param string $agentId Address whose retry remains relevant
     * @param bool $includeAgentSignals Whether the local stop and start order permit an AGENT_SIGNAL ask
     * @return bool Whether any eligible hold still needs placement after the last worker loss
     */
    public function awaitsPlacement(string $agentId, bool $includeAgentSignals = true): bool
    {
        $through = $this->workerLossThrough[$agentId] ?? 0;
        $waits = $this->placementByAgent[$agentId] ?? [];
        if ($through === 0) {
            return $includeAgentSignals ? $waits !== [] : isset($waits[self::OTHER_DELIVERY]);
        }
        return ($waits[self::OTHER_DELIVERY] ?? null)?->lastIdentity() > $through
            || ($includeAgentSignals && (($waits[self::AGENT_SIGNAL] ?? null)?->lastIdentity() > $through
                || $this->awaitsPeerPlacement($agentId)));
    }

    /**
     * @param string $agentId Address whose placement send failed
     * @return bool Whether a confirmed peer wait survives its last worker loss
     */
    public function awaitsPeerPlacement(string $agentId): bool
    {
        return ($this->placementByAgent[$agentId][self::CONFIRMED_PEER_SIGNAL] ?? null)?->lastIdentity()
            > ($this->workerLossThrough[$agentId] ?? 0);
    }

    /**
     * @param string $correlationId Abandoned caller
     * @return Generator<int, int> Its original pending identities
     */
    public function correlationCandidates(string $correlationId): Generator
    {
        return ($this->byCorrelation[CommandSignalCancellation::key($correlationId, null)] ?? new SignalHoldIndex())->candidates();
    }

    /**
     * @param string $acceptKey Original page connection
     * @return Generator<int, int> Its original pending identities
     */
    public function connectionCandidates(string $acceptKey): Generator
    {
        return ($this->byAcceptKey[$acceptKey] ?? new SignalHoldIndex())->candidates();
    }

    /**
     * Both queries follow scalar indexes; unrelated later admissions are never visited.
     * A child admitted during validation changes its prefix's revision and requires a fresh
     * attempt before completion. Cursors retain no payload or copied membership array.
     *
     * @param int $watermark Original hold boundary captured by the prefix
     * @param int $prefixId Original stop or independent browser prefix
     * @return Generator<int, int> Pending original identities followed by their later original children
     */
    public function prefixCandidates(int $watermark, int $prefixId): Generator
    {
        yield from $this->pending->candidates($watermark);
        foreach (($this->byPrefix[$prefixId] ?? new SignalHoldIndex())->candidates() as $id) {
            if ($id > $watermark) {
                yield $id;
            }
        }
    }

    /**
     * Captures a finite watermark without copying payload entries. The live iteration is by
     * reference only to avoid PHP's COW foreach snapshot; it yields scalar ids, never row refs.
     * All membership changes stay in this owner and mutate the same array in place.
     *
     * @return Generator<int, int> Original pending identities still present when visited
     */
    public function candidates(): Generator
    {
        return $this->walkEntries($this->sequence);
    }

    /**
     * Diagnostic metadata view; retained stop validation visits scalar obligations instead.
     *
     * @return list<string> Agents with any blocked, released or active obligation
     */
    public function pendingAgentIds(): array
    {
        return array_keys($this->byAgent);
    }

    /**
     * Final owner departure cancels every retained lifetime without reporting another release.
     *
     * @param ?Closure(AgentSignalHold): void $beforeCancel Accounts for a retained send while its envelope is still available
     * @throws Throwable First finalizer failure, after every independent hold and index has cleared
     */
    public function discard(?Closure $beforeCancel = null): void
    {
        $failure = null;
        foreach ($this->entries as $hold) {
            try {
                $beforeCancel?->__invoke($hold);
            } catch (Throwable $reportFailure) {
                $failure ??= $reportFailure;
            }
            $hold->presence->settledAt = $this->directObservation + 1;
            ($this->predecessorWindows[$hold->agentId] ?? null)?->remember($hold->id, $hold->presence);
            try {
                $hold->cancel();
            } catch (Throwable $disposalFailure) {
                $failure ??= $disposalFailure;
            }
        }
        $this->entries = [];
        $this->pending = new SignalHoldIndex();
        $this->byPrefix = [];
        $this->byAgent = [];
        $this->signalCounts = [];
        $this->uncancelable = [];
        $this->predecessorWindows = [];
        $this->byRecoveryAgent = [];
        $this->byCorrelation = [];
        $this->canceledCorrelations = [];
        $this->byAcceptKey = [];
        $this->byPage = [];
        $this->byPageDelivery = [];
        $this->canceledConnections = [];
        $this->canceledPages = [];
        $this->released = [];
        $this->placement = new SignalHoldIndex();
        $this->resume = new SignalHoldIndex();
        $this->placementWaits = [];
        $this->placementByAgent = [];
        $this->workerLossThrough = [];
        $this->resumeWaits = [];
        $this->parkedCount = 0;
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param AgentSignalHold $hold Obligation after an actual state transition
     * @param ?int $nextRecoveryId Successor of a settled recovery head
     * @param ?Closure(): bool $unarmed Guard of the failed placement pause being settled
     */
    private function notifyChanged(AgentSignalHold $hold, ?int $nextRecoveryId = null, ?Closure $unarmed = null): void
    {
        $placement = $hold->isParked() && $hold->parked->awaitingPlacement;
        if ($placement && !isset($this->placementWaits[$hold->id])) {
            $bucket = $hold->parked->peerReply !== null ? self::CONFIRMED_PEER_SIGNAL
                : ($hold->agentSignal ? self::AGENT_SIGNAL : self::OTHER_DELIVERY);
            $this->placementWaits[$hold->id] = $bucket;
            ($this->placementByAgent[$hold->agentId][$bucket] ??= new SignalHoldIndex())->add($hold->id);
            $this->placement->add($hold->id);
        } elseif (!$placement && isset($this->placementWaits[$hold->id])) {
            $bucket = $this->placementWaits[$hold->id];
            unset($this->placementWaits[$hold->id]);
            $index = $this->placementByAgent[$hold->agentId][$bucket];
            $index->remove($hold->id);
            if ($index->isEmpty()) {
                unset($this->placementByAgent[$hold->agentId][$bucket]);
                if ($this->placementByAgent[$hold->agentId] === []) {
                    unset($this->placementByAgent[$hold->agentId]);
                }
            }
            $this->placement->remove($hold->id);
        }
        $resume = $hold->isParked() && ($hold->parked->awaitingResume || $hold->parked->recovery !== null);
        if ($resume && !isset($this->resumeWaits[$hold->id])) {
            $this->resumeWaits[$hold->id] = true;
            $this->resume->add($hold->id);
        } elseif (!$resume && isset($this->resumeWaits[$hold->id])) {
            unset($this->resumeWaits[$hold->id]);
            $this->resume->remove($hold->id);
        }
        $hold->notifyPrefixes();
        ($this->changed)?->__invoke($hold, $nextRecoveryId, $unarmed);
    }

    /**
     * @param int $watermark Last identity admitted before capture
     * @return Generator<int, int> Live scalar identities in original admission order
     */
    private function walkEntries(int $watermark): Generator
    {
        foreach ($this->entries as $id => &$hold) {
            unset($hold);
            if ($id > $watermark) {
                break;
            }
            yield $id;
        }
    }

    /**
     * @param Generator<int, int> $identities Original scalar cohort, excluding later holds
     * @param string $correlationId Original caller
     * @param int $cutoff Original invalidation generation
     * @param ?CommandSignalCancellation $cancellation Raw ranges to release after the whole cohort
     * @param ?Closure(AgentSignalHold): void $settling Terminal owner of each live destination
     * @return Generator<int, void> Physical settlement without retaining payload locals across yields
     * @throws Throwable First disposal failure after all original obligations and the cutoff have settled
     */
    private function walkCorrelationCancellation(Generator $identities, string $correlationId, int $cutoff,
        ?CommandSignalCancellation $cancellation, ?Closure $settling): Generator
    {
        $failure = yield from $this->settleCandidates($identities, $settling);
        if (($this->canceledCorrelations[$correlationId] ?? null) === $cutoff) {
            unset($this->canceledCorrelations[$correlationId]);
        }
        if ($cancellation !== null) {
            $cancellation->holdsComplete = true;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param Generator<int, int> $identities Original connection or page cohort
     * @param string $acceptKey Original connection key
     * @param ?string $page Original page, absent for a whole connection
     * @param int $cutoff Exact invalidation generation
     * @param ?Closure(AgentSignalHold): void $settling Optional owner of the accepted terminal step
     * @return Generator<int, void> Indexed cleanup, retaining no payload across a yield
     * @throws Throwable First disposal or transfer failure after all original obligations and the cutoff have settled
     */
    private function connectionCancellation(Generator $identities, string $acceptKey, ?string $page,
        int $cutoff, ?Closure $settling): Generator
    {
        $failure = yield from $this->settleCandidates($identities, $settling);
        if ($page === null) {
            if (($this->canceledConnections[$acceptKey] ?? null) === $cutoff) {
                unset($this->canceledConnections[$acceptKey]);
            }
        } elseif (($this->canceledPages[$acceptKey][$page] ?? null) === $cutoff) {
            unset($this->canceledPages[$acceptKey][$page]);
            if ($this->canceledPages[$acceptKey] === []) {
                unset($this->canceledPages[$acceptKey]);
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param Generator<int, int> $identities Exact canceled connection, page or command cohort
     * @param ?Closure(AgentSignalHold): void $settling Terminal owner of each live destination
     * @return Generator<int, void, void, ?Throwable> First disposal failure after visiting the whole cohort
     */
    private function settleCandidates(Generator $identities, ?Closure $settling): Generator
    {
        yield;
        $failure = null;
        foreach ($identities as $id) {
            $hold = $this->entries[$id] ?? null;
            if ($hold !== null) {
                try {
                    $settling?->__invoke($hold);
                } catch (Throwable $transferFailure) {
                    $failure ??= $transferFailure;
                }
                unset($hold);
                try {
                    $this->settle($id);
                } catch (Throwable $disposalFailure) {
                    $failure ??= $disposalFailure;
                }
            }
            yield;
        }
        return $failure;
    }
}
