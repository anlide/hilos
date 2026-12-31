<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Hilos\Cluster\Peer\Session\PeerAfterHold;
use Hilos\Cluster\Peer\PeerPageAdmission;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Generator;
use Hilos\Constants\HilosPageConstants;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Hilos;
use Hilos\Socket\WebSocket\Delivery\DeliveryCleanup;
use SplQueue;
use Throwable;
use WeakReference;

/** One master's indexed pending address ledger and current peer page return registrations. */
final class PendingPageIndex
{
    private int $sequence = 0;

    private int $sourceSequence = 0;

    private int $sourceConnectionSequence = 0;

    private int $recoveryGuardRevision = 0;

    /** @var array<int, PendingPageEntry> Scalar obligations and their original lifetime flags */
    private array $entries = [];

    /** @var array<string, array<string, int>> Exact pending token to original admission */
    private array $byToken = [];

    /** @var array<string, array<string, PeerPageAdmission>> Synthetic request's original connection and page */
    private array $syntheticPageAdmissions = [];

    /** @var array<int, array<string, string>> Session's synthetic socket addresses awaiting their return */
    private array $syntheticPageSockets = [];

    /** @var array<string, int> Exact parked synthetic refusal by its socket address */
    private array $syntheticRecoveryEffects = [];

    /** @var array<string, array{int, PendingPageDelivery}> Latest serving coordinate, including after request completion */
    private array $trackedReturnRegistrations = [];

    /** @var array<int, array<string, true>> Socket addresses with a return registration in each peer session */
    private array $trackedReturnSockets = [];

    /** @var array<string, SignalHoldIndex> Serving coordinates of each local agent, independent of request completion */
    private array $trackedReturnsByAgent = [];

    /** @var array<int, PendingPageDelivery> Current serving coordinate at each indexed source position */
    private array $trackedReturnsBySource = [];

    /** @var array<int, SignalHoldIndex> Exact pending sources issued by a logical socket session */
    private array $trackedReturnSources = [];

    /** @var array<int, int> Original peer session of each tracked source */
    private array $trackedReturnSessions = [];

    /** @var array<string, array{int, MaintenanceSubscribeHold}> First Maintenance request on each original opening */
    private array $maintenanceSubscribes = [];
    private int $maintenanceSubscribeBytes = 0;
    private int $maintenanceDispatches = 0;

    /** @var array<int, SignalHoldIndex> Parked addressed effects of each logical socket session */
    private array $trackedReturnEffects = [];

    /** @var array<int, int> Original peer session of each parked addressed effect */
    private array $trackedEffectSessions = [];

    /** @var array<string, PendingPageConnection> Current active connection lifetimes */
    private array $connections = [];

    /** @var array<int, int> Current source generation to its stable attempt admission */
    private array $sources = [];

    /** @var array<int, PendingPageSource> Original connection interests in selected source addresses */
    private array $sourceConnections = [];

    /** @var array<string, SignalHoldIndex> Connection-interest generations selected on each remote node */
    private array $byNode = [];

    /** @var array<string, SignalHoldIndex> Connection-interest generations selected for local agents */
    private array $byAgent = [];

    /** @var array<string, SignalHoldIndex> Exact handoff generations by agent, including remote addresses */
    private array $handoffsByAgent = [];

    /** @var array<string, SignalHoldIndex> Ended generations still freezing before their original pages may recover */
    private array $nodeRecoveryBoundaries = [];

    /** @var array<int, PageDeliveryRefusal|PendingPageRefusalSource> Refusals by exact source */
    private array $nodeRefusals = [];

    /** @var array<int, PendingPageRecoverySource> Exact outcomes already held by peer positions */
    private array $pageOutcomes = [];

    /** @var array<int, string> Returned claims awaiting a particular peer route */
    private array $refusalPeers = [];

    /** @var array<string, SignalHoldIndex> Exact claims woken by a peer becoming reachable */
    private array $refusalsByPeer = [];

    private ?SignalHoldIndex $unlocatedRefusals = null;

    private int $recoveryEffectSequence = 0;

    private int $recoveryReleaseSequence = 0;

    /** @var array<int, PendingPageRecoveryEffect> Effects awaiting one finite visit or cancellation */
    private array $recoveryEffects = [];

    /** @var array<string, array<string, SignalHoldIndex>> Deferred effects owned by each original page */
    private array $recoveryScopes = [];

    /** @var array<string, array<string, array{int, string}>> Latest canceled recovery waiting for earlier requests on the page */
    private array $completionRecoveryEffects = [];

    /** @var array<int, SignalHoldIndex> Page effects waiting on freeze boundaries */
    private array $registrationRecoveries = [];

    /** @var array<string, SignalHoldIndex> Original stop effects still waiting on a refused return route */
    private array $peerRecoveryEffects = [];

    /** @var array<string, SignalHoldIndex> Exact returns waiting on each agent's placement confirmation */
    private array $placementRecoveryEffects = [];

    /** @var array<int, int> One waiting return per original selected-address generation */
    private array $placementEffectsBySource = [];

    private ?SignalHoldIndex $unlocatedRecoveryEffects = null;

    private ?SignalHoldIndex $socketRecoveryEffects = null;

    /** @var array<int, SignalHoldIndex> Page effects woken by completed boundaries */
    private array $readyRegistrationRecoveries = [];

    /** @var array<int, PendingPageRecoveryAddress> Live addresses and scalar history still visible to a captured fact */
    private array $recoveryAddresses = [];

    /** @var array<string, array<string, PendingPageRecoveryAddress>> Latest retained address of each token */
    private array $recoveryAddressesByToken = [];

    /** @var array<string, array<string, SignalHoldIndex>> Selected address generations for one page lifetime */
    private array $recoveryAddressesByPage = [];

    private ?SignalHoldIndex $addressCaptures = null;

    /** @var array<int, int> Retired sources still visible to an older capture, in retirement order */
    private array $capturedRetirements = [];

    private bool $captureRetirementQueued = false;

    /** @var array<int, SplQueue<Closure(): void>> Cleanup of retired addresses indexed by their blocking boundary */
    private array $retiredAddressCleanup = [];

    /** @var array<int, SplQueue<Closure(): void>> Cleanup ready after registration effects have seen the release */
    private array $readyRetiredAddressCleanup = [];

    /**
     * @param Closure(string, string): ?PendingPageDelivery $resolve Read the manager's original payload slot
     * @param Closure(PendingPageEntry): void $settled Release that exact original payload slot
     * @param DeliveryCleanup $cleanup Owner of retirement portions after a capture finishes
     */
    public function __construct(private readonly Closure $resolve, private readonly Closure $settled, private readonly DeliveryCleanup $cleanup)
    {
    }

    /**
     * @param string $acceptKey Addressed socket
     * @param string $page Original open page
     * @param PeerPageAdmission $admission Exact synthetic request's ingress
     */
    public function recordSyntheticPageAdmission(string $acceptKey, string $page, PeerPageAdmission $admission): void
    {
        $this->forgetSyntheticPageAdmission($acceptKey);
        $this->syntheticPageAdmissions[$acceptKey] = [$page => $admission];
        $this->syntheticPageSockets[spl_object_id($admission->session)][$acceptKey] = $page;
    }

    /**
     * @param string $acceptKey Addressed socket
     * @param string $page Original open page
     * @param PeerPageAdmission $admission Exact synthetic request's ingress
     * @return bool Whether that original request still owns the refusal
     */
    public function ownsSyntheticPageAdmission(string $acceptKey, string $page, PeerPageAdmission $admission): bool
    {
        return ($this->syntheticPageAdmissions[$acceptKey][$page] ?? null) === $admission
            && $admission->session->session->endReason() === null;
    }

    /**
     * @param string $acceptKey Addressed socket
     * @param string $page Original open page
     * @param PeerPageAdmission $admission Exact synthetic request whose refusal reached the writer
     */
    public function finishSyntheticPageAdmission(string $acceptKey, string $page, PeerPageAdmission $admission): void
    {
        if (($this->syntheticPageAdmissions[$acceptKey][$page] ?? null) === $admission) {
            $this->forgetSyntheticPageAdmission($acceptKey);
        }
    }

    /**
     * @param PeerNodeSession $session Original socket master's ended generation
     * @return ?Generator<int, void> One exact synthetic registration retired per step
     */
    public function retireSyntheticPageAdmissions(PeerNodeSession $session): ?Generator
    {
        $id = spl_object_id($session);
        $sockets = $this->syntheticPageSockets[$id] ?? null;
        unset($this->syntheticPageSockets[$id]);

        return $sockets === null ? null : $this->syntheticPageAdmissionsAtEnd($session, $sockets);
    }

    /**
     * @param PeerNodeSession $session Original socket master's ended generation
     * @param array<string, string> $sockets Captured socket and page addresses
     * @return Generator<int, void> One exact synthetic registration retired per step
     */
    private function syntheticPageAdmissionsAtEnd(PeerNodeSession $session, array $sockets): Generator
    {
        foreach ($sockets as $acceptKey => $page) {
            $admission = $this->syntheticPageAdmissions[$acceptKey][$page] ?? null;
            if ($admission?->session === $session) {
                $this->forgetSyntheticPageAdmission($acceptKey);
            }
            yield;
        }
    }

    /** @param string $acceptKey Address whose synthetic registration ended */
    private function forgetSyntheticPageAdmission(string $acceptKey): void
    {
        $original = $this->syntheticPageAdmissions[$acceptKey] ?? null;
        if ($original === null) {
            return;
        }
        $admission = reset($original);
        $effect = $this->syntheticRecoveryEffects[$acceptKey] ?? null;
        if ($effect !== null) {
            $this->takeRecoveryEffect($effect);
        }
        $id = spl_object_id($admission->session);
        unset($this->syntheticPageAdmissions[$acceptKey], $this->syntheticPageSockets[$id][$acceptKey]);
        if (($this->syntheticPageSockets[$id] ?? null) === []) {
            unset($this->syntheticPageSockets[$id]);
        }
    }

    /**
     * @param PendingPageDelivery $pending Original request selecting the stopped agent
     * @param int $through Last selection before the stop was reported
     * @return ?PendingPageDelivery Latest original serving coordinate for the stop, even after completion
     */
    public function trackedReturnThrough(PendingPageDelivery $pending, int $through): ?PendingPageDelivery
    {
        [$source, $latest] = $this->trackedReturnRegistrations[$pending->acceptKey] ?? [null, null];
        if ($latest === null || $source > $through || $latest->page !== $pending->page || $latest->agentId !== $pending->agentId
            || $latest->pageAdmission->session !== $pending->pageAdmission?->session) {
            return null;
        }

        return $latest;
    }

    /**
     * @param list<string> $agentIds Local agents covered by the original stop
     * @param int $through Last selection before the stop was reported
     * @return Generator<int, ?PendingPageDelivery> One completed serving coordinate or skipped position per visit
     */
    public function completedTrackedReturns(array $agentIds, int $through): Generator
    {
        foreach ($agentIds as $agentId) {
            $index = $this->trackedReturnsByAgent[$agentId] ?? null;
            foreach ($index?->candidates($through) ?? [] as $source) {
                yield $this->candidate($source) === null ? ($this->trackedReturnsBySource[$source] ?? null) : null;
            }
            yield null;
        }
    }

    /**
     * @param PendingPageDelivery $original Serving coordinate captured before the return yielded
     * @return bool Whether the original coordinate still owns the addressed control
     */
    public function ownsTrackedReturn(PendingPageDelivery $original): bool
    {
        return ($this->trackedReturnRegistrations[$original->acceptKey][1] ?? null) === $original
            && $original->pageAdmission->session->session->endReason() === null;
    }

    /** @param PendingPageDelivery $original Serving coordinate whose stop control reached the writer */
    public function finishTrackedReturn(PendingPageDelivery $original): void
    {
        if (($this->trackedReturnRegistrations[$original->acceptKey][1] ?? null) === $original) {
            $this->forgetTrackedReturn($original->acceptKey);
        }
    }

    /**
     * @param PeerNodeSession $session Ended socket master
     * @param Closure(PendingPageDelivery): void $settle Releases the exact lost request and its hold
     * @return Generator<int, void> One original parked effect, request, or return registration per visit
     * @throws Throwable When an abandoned hold fails to dispose
     */
    public function retireTrackedPageReturns(PeerNodeSession $session, Closure $settle): Generator
    {
        $id = spl_object_id($session);
        foreach (($this->trackedReturnEffects[$id] ?? null)?->candidates() ?? [] as $effect) {
            $this->takeRecoveryEffect($effect);
            yield;
        }
        foreach (($this->trackedReturnSources[$id] ?? null)?->candidates() ?? [] as $source) {
            $pending = $this->candidate($source);
            if ($pending?->pageAdmission?->session === $session) {
                $settle($pending);
            }
            yield;
        }
        $sockets = $this->trackedReturnSockets[$id] ?? [];
        unset($this->trackedReturnSockets[$id]);
        foreach ($sockets as $acceptKey => $_) {
            $original = $this->trackedReturnRegistrations[$acceptKey][1] ?? null;
            if ($original?->pageAdmission->session === $session) {
                $this->forgetTrackedReturn($acceptKey);
            }
            yield;
        }
    }

    /** @param string $acceptKey Socket whose serving coordinate ended or was superseded */
    private function forgetTrackedReturn(string $acceptKey): void
    {
        [$source, $original] = $this->trackedReturnRegistrations[$acceptKey] ?? [null, null];
        if ($original === null) {
            return;
        }
        $session = spl_object_id($original->pageAdmission->session);
        unset($this->trackedReturnRegistrations[$acceptKey], $this->trackedReturnSockets[$session][$acceptKey]);
        unset($this->trackedReturnsBySource[$source]);
        $agent = $original->agentId;
        $this->trackedReturnsByAgent[$agent]->remove($source);
        if ($this->trackedReturnsByAgent[$agent]->isEmpty()) {
            unset($this->trackedReturnsByAgent[$agent]);
        }
        if (($this->trackedReturnSockets[$session] ?? []) === []) {
            unset($this->trackedReturnSockets[$session]);
        }
    }

    /** @param PendingPageDelivery $delivery Selected serving address, before the original payload slot is written */
    public function record(PendingPageDelivery $delivery): void
    {
        $id = $this->byToken[$delivery->acceptKey][$delivery->deliveryId] ?? null;
        $entry = $id === null ? null : $this->entries[$id];
        if ($entry !== null && (!$this->isActive($entry) || $entry->page !== $delivery->page)) {
            $this->settle($entry->id);
            $entry = null;
        }
        $previous = $this->recoveryAddressesByToken[$delivery->acceptKey][$delivery->deliveryId] ?? null;
        if ($previous !== null && $previous->page === $delivery->page) {
            $previous->replacedAt = ++$this->sourceSequence;
            ++$this->recoveryGuardRevision;
        }
        if ($entry === null) {
            $connection = $this->connections[$delivery->acceptKey] ??= new PendingPageConnection();
            $bucket = $connection->pages[$delivery->page] ??= new PendingPageBucket();
            $entry = new PendingPageEntry(++$this->sequence, $delivery->acceptKey, $delivery->deliveryId, $delivery->page,
                $connection, $bucket, $delivery->agentId, $delivery->nodeId);
            $this->entries[$entry->id] = $entry;
            $this->byToken[$entry->acceptKey][$entry->deliveryId] = $entry->id;
            $connection->identities->add($entry->id);
            $bucket->identities->add($entry->id);
            $connection->setPageTail($entry->page, $entry->id);
        } else {
            $original = $this->get($delivery->acceptKey, $delivery->deliveryId);
            if ($delivery->pageAdmission !== null && $original?->pageAdmission?->session === $delivery->pageAdmission->session
                && $original->agentId === $delivery->agentId && $original->nodeId === $delivery->nodeId) {
                $delivery->retainActionPageDelivery($original);
            }
            $this->retireRecoveryAddress($this->recoveryAddresses[$entry->sourceId]);
            $this->forgetSource($entry);
            $entry->agentId = $delivery->agentId;
            $entry->nodeId = $delivery->nodeId;
        }
        $entry->sourceId = ++$this->sourceSequence;
        $entry->bucket->addressRevision = $entry->sourceId;
        $this->sources[$entry->sourceId] = $entry->id;
        if ($delivery->pageAdmission !== null) {
            $session = spl_object_id($delivery->pageAdmission->session);
            $this->trackedReturnSessions[$entry->sourceId] = $session;
            ($this->trackedReturnSources[$session] ??= new SignalHoldIndex())->add($entry->sourceId);
            if (!$delivery->handoff && $delivery->pageAdmission->session->session->endReason() === null) {
                $this->forgetTrackedReturn($delivery->acceptKey);
                $this->trackedReturnRegistrations[$delivery->acceptKey] = [$entry->sourceId, $delivery];
                $this->trackedReturnSockets[$session][$delivery->acceptKey] = true;
                ($this->trackedReturnsByAgent[$delivery->agentId] ??= new SignalHoldIndex())->add($entry->sourceId);
                $this->trackedReturnsBySource[$entry->sourceId] = $delivery;
            }
        }
        $address = new PendingPageRecoveryAddress(
            $entry->acceptKey, $entry->page, $entry->sourceId, $entry->deliveryId, $entry->nodeId,
        );
        $this->recoveryAddresses[$entry->sourceId] = $address;
        $this->recoveryAddressesByToken[$entry->acceptKey][$entry->deliveryId] = $address;
        ($this->recoveryAddressesByPage[$entry->acceptKey][$entry->page] ??= new SignalHoldIndex())->add($entry->sourceId);
        if ($delivery->handoff) {
            ($this->handoffsByAgent[$entry->agentId] ??= new SignalHoldIndex())->add($entry->sourceId);
        }
        $key = serialize([$entry->nodeId === null ? $entry->agentId : null, $entry->nodeId]);
        $sourceConnectionId = $entry->connection->sources[$key] ?? null;
        if ($sourceConnectionId === null) {
            $source = new PendingPageSource(++$this->sourceConnectionSequence, $key, $entry->connection, $entry->agentId, $entry->nodeId);
            $this->sourceConnections[$source->id] = $source;
            $entry->connection->sources[$key] = $source->id;
            if ($entry->nodeId === null) {
                ($this->byAgent[$entry->agentId] ??= new SignalHoldIndex())->add($source->id);
            } else {
                ($this->byNode[$entry->nodeId] ??= new SignalHoldIndex())->add($source->id);
            }
        } else {
            $source = $this->sourceConnections[$sourceConnectionId];
        }
        $source->pending++;
        $entry->sourceConnectionId = $source->id;
    }

    /**
     * @param string $acceptKey Original connection key
     * @param string $deliveryId Exact internal attempt token
     * @return ?PendingPageDelivery Still-active original payload, absent immediately after cancellation
     */
    public function get(string $acceptKey, string $deliveryId): ?PendingPageDelivery
    {
        $id = $this->byToken[$acceptKey][$deliveryId] ?? null;
        $entry = $id === null ? null : ($this->entries[$id] ?? null);
        return $entry !== null && $this->isActive($entry) ? ($this->resolve)($acceptKey, $deliveryId) : null;
    }

    /**
     * @param string $acceptKey Original connection
     * @return ?PendingPageDelivery Latest active original admission, unaffected by an older token being addressed again
     */
    public function last(string $acceptKey): ?PendingPageDelivery
    {
        $id = ($this->connections[$acceptKey] ?? null)?->lastIdentity();
        $entry = $id === null ? null : $this->entries[$id];
        return $entry === null ? null : $this->get($acceptKey, $entry->deliveryId);
    }

    /**
     * @param string $acceptKey Original connection
     * @param string $deliveryId Exact attempt from the source action
     * @return ?PendingPageDelivery Pending request or its retained ordinary return registration
     */
    public function actionPageAttempt(string $acceptKey, string $deliveryId): ?PendingPageDelivery
    {
        $pending = $this->get($acceptKey, $deliveryId);
        if ($pending !== null) {
            return $pending;
        }
        $returned = $this->trackedReturnRegistrations[$acceptKey][1] ?? null;

        return $returned?->deliveryId === $deliveryId && $returned->actionPageDelivery()->returningAgent() !== null ? $returned : null;
    }

    /**
     * @param string $acceptKey Original connection
     * @param string $page Original page
     * @return bool Whether that page has any active pending attempt
     */
    public function hasPage(string $acceptKey, string $page): bool
    {
        return isset($this->connections[$acceptKey]->pages[$page]);
    }

    /**
     * @param PendingPageDelivery $pending Original attempt still active in this ledger
     * @return bool Whether another attempt on its page is still active
     */
    public function hasOtherPageDelivery(PendingPageDelivery $pending): bool
    {
        $identities = $this->connections[$pending->acceptKey]->pages[$pending->page]->identities ?? null;
        $first = $identities?->successor(null);
        $id = $this->byToken[$pending->acceptKey][$pending->deliveryId] ?? null;

        return $first !== null && ($first !== $id || $identities->successor($first) !== null);
    }

    /**
     * @param int $sourceId Exact selected address of an attempt still being returned
     * @return bool Whether a later original admission on its page is still live
     */
    public function hasLaterPageDelivery(int $sourceId): bool
    {
        $id = $this->sources[$sourceId] ?? null;
        $entry = $id === null ? null : ($this->entries[$id] ?? null);

        return $entry !== null && $entry->sourceId === $sourceId && $this->isActive($entry)
            && $entry->bucket->identities->successor($entry->id) !== null;
    }

    /**
     * @param string $acceptKey Original connection
     * @param string $deliveryId Exact completed attempt token
     */
    public function remove(string $acceptKey, string $deliveryId): void
    {
        $id = $this->byToken[$acceptKey][$deliveryId] ?? null;
        if ($id !== null) {
            $this->settle($id);
        }
    }

    /**
     * @param int $sourceId Original selected-address generation
     * @return ?PendingPageDelivery Current original payload, absent after readdressing, completion or cancellation
     */
    public function candidate(int $sourceId): ?PendingPageDelivery
    {
        $id = $this->sources[$sourceId] ?? null;
        $entry = $id === null ? null : ($this->entries[$id] ?? null);
        return $entry !== null && $entry->sourceId === $sourceId ? $this->get($entry->acceptKey, $entry->deliveryId) : null;
    }

    /**
     * @param PendingPageDelivery $pending Original payload
     * @return ?int Selected-address generation, absent after replacement or settlement
     */
    public function sourceId(PendingPageDelivery $pending): ?int
    {
        return $this->get($pending->acceptKey, $pending->deliveryId) === $pending
            ? $this->entries[$this->byToken[$pending->acceptKey][$pending->deliveryId]]->sourceId : null;
    }

    /**
     * @param int $sourceId Exact source of the original request
     * @param SignalDTO $signal Request transferred from ordered peer delivery
     * @return ?MaintenanceSubscribeHold Charged payload until the worker takes it
     */
    public function holdMaintenanceSubscribe(int $sourceId, SignalDTO $signal): ?MaintenanceSubscribeHold
    {
        $pending = $this->candidate($sourceId);
        $bytes = $pending?->pageAdmission?->bytes;
        if ($bytes === null || $bytes <= 0) {
            return null;
        }
        $acceptKey = $pending->acceptKey;
        ($this->maintenanceSubscribes[$acceptKey][1] ?? null)?->cancel();
        if (count($this->maintenanceSubscribes) >= PeerAfterHold::FRAME_LIMIT
            || $bytes > PeerAfterHold::LIMIT_BYTES - $this->maintenanceSubscribeBytes) {
            return null;
        }
        $owner = WeakReference::create($this);
        $hold = new MaintenanceSubscribeHold($signal, static function () use ($owner, $bytes): void {
            $pages = $owner->get();
            if ($pages !== null) {
                $pages->maintenanceSubscribeBytes -= $bytes;
            }
        }, static function (bool $withdrawn) use ($owner, $acceptKey, $sourceId): void {
            $pages = $owner->get();
            if (($pages?->maintenanceSubscribes[$acceptKey][0] ?? null) === $sourceId) {
                unset($pages->maintenanceSubscribes[$acceptKey]);
                if ($withdrawn) {
                    $pages->candidate($sourceId)?->discardMaintenanceSubscribeParams();
                }
            }
        });
        $this->maintenanceSubscribeBytes += $bytes;
        $this->maintenanceSubscribes[$acceptKey] = [$sourceId, $hold];

        return $hold;
    }

    /**
     * @param PendingPageDelivery $pending Serving address considered for ordinary page recovery
     * @param int $sourceId Exact selected-address generation
     * @return bool Whether the protected turn still owes its IPC admission or its own terminal
     */
    public function holdsMaintenanceSubscribe(PendingPageDelivery $pending, int $sourceId): bool
    {
        return ($this->maintenanceSubscribes[$pending->acceptKey][0] ?? null) === $sourceId;
    }

    /** @return ?Closure(): void Bounded dispatch position held until visited, even if the request has been canceled */
    public function reserveMaintenanceDispatch(): ?Closure
    {
        if ($this->maintenanceDispatches >= PeerAfterHold::FRAME_LIMIT) {
            return null;
        }
        ++$this->maintenanceDispatches;
        $owner = WeakReference::create($this);

        return static function () use ($owner): void {
            $pages = $owner->get();
            if ($pages !== null) {
                --$pages->maintenanceDispatches;
            }
        };
    }

    /**
     * @param int $sourceId Original selected address of an attempt
     * @return ?PendingPageRecoveryAddress Address retained by the ledger, without the request payload
     */
    public function recoveryAddress(int $sourceId): ?PendingPageRecoveryAddress
    {
        return $this->recoveryAddresses[$sourceId] ?? null;
    }

    /** @return int Tail of the selected addresses a bounded recovery may include */
    public function sourceWatermark(): int
    {
        return $this->sourceSequence;
    }

    /**
     * @param int $sourceId Selected address whose outcome is being sent
     * @param PendingPageRecoverySource $owner Original outcome attempt
     * @return bool Whether this source claimed the single outstanding send
     */
    public function claimPageOutcome(int $sourceId, PendingPageRecoverySource $owner): bool
    {
        if (isset($this->pageOutcomes[$sourceId])) {
            return false;
        }
        $this->pageOutcomes[$sourceId] = $owner;
        return true;
    }

    /**
     * @param int $sourceId Exact selected address of the original request
     * @return bool Whether a return or completion already owns its outcome
     */
    public function hasPageOutcome(int $sourceId): bool
    {
        return isset($this->pageOutcomes[$sourceId]);
    }

    /**
     * @param int $sourceId Selected address whose send ended
     * @param PendingPageRecoverySource $owner Exact send owning this slot
     */
    public function releasePageOutcome(int $sourceId, PendingPageRecoverySource $owner): void
    {
        if (($this->pageOutcomes[$sourceId] ?? null) === $owner) {
            unset($this->pageOutcomes[$sourceId]);
        }
    }

    /**
     * @param int $sourceId Original address captured when the peer send was attempted
     * @param PageDeliveryRefusal $refusal Application outcome owed by the refused position
     */
    public function deferNodeRefusal(int $sourceId, PageDeliveryRefusal $refusal): void
    {
        $this->nodeRefusals[$sourceId] ??= $refusal;
    }

    /**
     * @param int $sourceId Original address selected for recovery
     * @return bool Whether a peer refusal already owns the outcome for this source
     */
    public function hasNodeRefusal(int $sourceId): bool
    {
        return isset($this->nodeRefusals[$sourceId]);
    }

    /**
     * @param int $sourceId Original address that finished freezing
     * @param string $acceptKey Original socket
     * @param string $reason Journal reason for the original refusal
     * @return ?PendingPageRefusalSource Exact claim for this dispatch pass
     */
    public function claimNodeRefusal(int $sourceId, string $acceptKey, string $reason): ?PendingPageRefusalSource
    {
        $refusal = $this->nodeRefusals[$sourceId] ?? null;
        if ($refusal === null) {
            return null;
        }
        $source = $refusal instanceof PendingPageRefusalSource ? $refusal->claim()
            : new PendingPageRefusalSource($this, $sourceId, $acceptKey, $refusal, $reason);
        if ($source !== null) {
            $this->nodeRefusals[$sourceId] = $source;
            $this->forgetRefusalPeer($sourceId);
        }
        return $source;
    }

    /**
     * @param int $sourceId Original selected address
     * @param PendingPageRefusalSource $claim Claim carried by the queued envelope
     * @return bool Whether that exact claim still owns the outcome
     */
    public function ownsNodeRefusal(int $sourceId, PendingPageRefusalSource $claim): bool
    {
        return ($this->nodeRefusals[$sourceId] ?? null) === $claim;
    }

    /**
     * @param int $sourceId Original address captured when the refusal entered the queue
     * @param PendingPageRefusalSource $claim Dispatch returning its unadmitted effect
     * @param PendingPageRefusalSource $refusal Unclaimed outcome still owed
     * @param ?string $peer Addressed peer, if lookup reached its route
     */
    public function restoreNodeRefusal(
        int $sourceId, PendingPageRefusalSource $claim, PendingPageRefusalSource $refusal, ?string $peer,
    ): void
    {
        if ($this->ownsNodeRefusal($sourceId, $claim)) {
            $this->nodeRefusals[$sourceId] = $refusal;
            if ($peer !== null) {
                $this->refusalPeers[$sourceId] = $peer;
                ($this->refusalsByPeer[$peer] ??= new SignalHoldIndex())->add($sourceId);
            } else {
                ($this->unlocatedRefusals ??= new SignalHoldIndex())->add($sourceId);
            }
        }
    }

    /**
     * @param ?string $peer Live route for the original socket master, or unknown route to look up again
     * @return ?Generator<int, int> Finite cohort of unadmitted refusals owed to that route
     */
    public function peerRefusalCandidates(?string $peer): ?Generator
    {
        return $peer === null ? $this->unlocatedRefusals?->candidates() : ($this->refusalsByPeer[$peer] ?? null)?->candidates();
    }

    /** @param int $sourceId Address now in its ordinary handoff refusal state */
    public function finishNodeHandoffRefusal(int $sourceId): void
    {
        unset($this->nodeRefusals[$sourceId]);
    }

    /**
     * @param int $boundary Exact freeze still holding a page effect
     * @param string $acceptKey Original connection address
     * @param string $page Original open page
     * @param Closure(SignalDispatch): Generator<int, void> $recover Page effect retaining its original addresses
     * @param ?PeerNodeSession $trackedSession Exact session owning a tracked return, if any
     */
    public function deferRecoveryEffect(
        int $boundary, string $acceptKey, string $page, Closure $recover, ?PeerNodeSession $trackedSession = null,
    ): void {
        $batch = $this->registrationRecoveries[$boundary] ??= new SignalHoldIndex();
        $this->recordRecoveryEffect($batch, $acceptKey, $page, $recover, $trackedSession);
    }

    /**
     * @param ?string $nodeId Original socket owner's peer route, absent while its location is unknown
     * @param string $acceptKey Original connection address
     * @param string $page Original open page
     * @param Closure(SignalDispatch): Generator<int, void> $recover Original stop work at the first unadmitted frame
     * @param ?PeerPageAdmission $syntheticAdmission Exact synthetic return that owns this parked phase
     * @param ?PeerNodeSession $trackedSession Exact session owning a tracked return
     */
    public function deferPeerRecoveryEffect(
        ?string $nodeId, string $acceptKey, string $page, Closure $recover, ?PeerPageAdmission $syntheticAdmission = null,
        ?PeerNodeSession $trackedSession = null,
    ): void {
        if ($trackedSession?->session->endReason() !== null) {
            return;
        }
        $batch = $nodeId === null ? ($this->unlocatedRecoveryEffects ??= new SignalHoldIndex())
            : ($this->peerRecoveryEffects[$nodeId] ??= new SignalHoldIndex());
        if ($syntheticAdmission !== null) {
            if (!$this->ownsSyntheticPageAdmission($acceptKey, $page, $syntheticAdmission)
                || isset($this->syntheticRecoveryEffects[$acceptKey])) {
                return;
            }
            $this->syntheticRecoveryEffects[$acceptKey] = $this->recordRecoveryEffect($batch, $acceptKey, $page, $recover);
        } else {
            $this->recordRecoveryEffect($batch, $acceptKey, $page, $recover, $trackedSession);
        }
    }

    /**
     * @param string $nodeId Peer whose exact return route became reachable
     * @param bool $hasConnectionPicture Whether a browser route may have just appeared
     * @return ?Generator<int, ?Closure(SignalDispatch): Generator<int, void>> Released work for the source FIFO
     */
    public function releasePeerRecoveryEffects(string $nodeId, bool $hasConnectionPicture = false): ?Generator
    {
        $batch = $this->peerRecoveryEffects[$nodeId] ?? null;
        unset($this->peerRecoveryEffects[$nodeId]);
        $this->releaseRecoveryBatch($batch);
        if ($hasConnectionPicture) {
            $this->releaseRecoveryBatch($this->unlocatedRecoveryEffects);
            $this->unlocatedRecoveryEffects = null;
        }
        return $this->readyRegistrationRecoveries === [] ? null : $this->releasedRegistrationRecoveries();
    }

    /**
     * @param int $sourceId Original selected-address generation
     * @param string $acceptKey Connection that owns the return
     * @param PageReturnAdmission $admission Exact return waiting for a worker, including after POLICY settlement
     * @param Closure(SignalDispatch): Generator<int, void> $resume Original return to retry on a placement fact
     */
    public function deferRecoveryUntilPlacement(int $sourceId, string $acceptKey, PageReturnAdmission $admission, Closure $resume): void
    {
        if (isset($this->placementEffectsBySource[$sourceId])) {
            return;
        }
        $batch = $this->placementRecoveryEffects[$admission->agentId] ??= new SignalHoldIndex();
        $this->placementEffectsBySource[$sourceId] = $this->recordRecoveryEffect(
            $batch, $acceptKey, $admission->page, $resume, $admission->peer->session, $sourceId, $admission->agentId,
        );
    }

    /**
     * @param string $agentId Agent whose placement evidence changed
     * @return ?Generator<int, ?Closure(SignalDispatch): Generator<int, void>> Bounded work from the existing recovery queue
     */
    public function releasePlacementRecoveryEffects(string $agentId): ?Generator
    {
        $batch = $this->placementRecoveryEffects[$agentId] ?? null;
        if ($batch === null) {
            return null;
        }
        unset($this->placementRecoveryEffects[$agentId]);
        $this->releaseRecoveryBatch($batch);
        return $this->releasedRegistrationRecoveries();
    }

    /** @return ?Generator<int, ?Closure(SignalDispatch): Generator<int, void>> Indexed waits woken by a change of mirror authority */
    public function releasePlacementMirrorRecoveryEffects(): ?Generator
    {
        if ($this->placementRecoveryEffects === []) {
            return null;
        }
        $batches = $this->placementRecoveryEffects;
        $this->placementRecoveryEffects = [];

        return $this->walkPlacementMirrorRecoveryEffects($batches);
    }

    /**
     * @param array<string, SignalHoldIndex> $batches Only waits present when authority changed
     * @return Generator<int, ?Closure(SignalDispatch): Generator<int, void>> One indexed effect per step
     */
    private function walkPlacementMirrorRecoveryEffects(array $batches): Generator
    {
        foreach ($batches as $batch) {
            while (($id = $batch->successor(null)) !== null) {
                yield $this->takeRecoveryEffect($id)?->resume;
            }
            yield null;
        }
    }

    /**
     * @param string $acceptKey Original socket
     * @param string $page Original registration
     * @param Closure(SignalDispatch): Generator<int, void> $resume Effect after the exact cancellation
     */
    public function deferSocketRecoveryEffect(string $acceptKey, string $page, Closure $resume): void
    {
        $this->recordRecoveryEffect($this->socketRecoveryEffects ??= new SignalHoldIndex(), $acceptKey, $page, $resume);
    }

    /**
     * @param string $acceptKey Original socket
     * @param string $page Original open page
     * @param string $scope Opening token for a shared control or exact request token for an individual effect
     * @param Closure(SignalDispatch): Generator<int, void> $resume Control owed once the earlier requests settle
     * @param ?PeerNodeSession $session Session owning an individual effect
     */
    public function deferRecoveryUntilCompletion(
        string $acceptKey, string $page, string $scope, Closure $resume, ?PeerNodeSession $session,
    ): void {
        $existing = $this->completionRecoveryEffects[$acceptKey][$page] ?? null;
        if ($existing !== null) {
            if ($existing[1] === $scope) {
                return;
            }
            $this->takeRecoveryEffect($existing[0]);
        }
        $id = $this->recordRecoveryEffect(new SignalHoldIndex(), $acceptKey, $page, $resume, $session);
        $this->completionRecoveryEffects[$acceptKey][$page] = [$id, $scope];
    }

    /**
     * @param string $acceptKey Socket whose earlier request just ended
     * @param string $page Page of the ended request
     * @return ?Closure(SignalDispatch): Generator<int, void> Recovery now eligible for another admission check
     */
    public function takeCompletionRecovery(string $acceptKey, string $page): ?Closure
    {
        $waiting = $this->completionRecoveryEffects[$acceptKey][$page] ?? null;
        return $waiting === null ? null : $this->takeRecoveryEffect($waiting[0])?->resume;
    }

    /** Makes the effects from a previous socket refusal eligible on the next recovery fact. */
    public function releaseSocketRecoveryEffects(): void
    {
        $this->releaseRecoveryBatch($this->socketRecoveryEffects);
        $this->socketRecoveryEffects = null;
    }

    /** @param ?SignalHoldIndex $batch Finite set admitted by the current recovery fact */
    private function releaseRecoveryBatch(?SignalHoldIndex $batch): void
    {
        if ($batch !== null && !$batch->isEmpty()) {
            $this->readyRegistrationRecoveries[++$this->recoveryReleaseSequence] = $batch;
        }
    }

    /**
     * @param SignalHoldIndex $batch Effects woken by one source fact
     * @param string $acceptKey Original connection address
     * @param string $page Original open page
     * @param Closure(SignalDispatch): Generator<int, void> $recover Work still owed by the original fact
     * @param ?PeerNodeSession $trackedSession Original session whose end also retires this phase
     * @param ?int $placementSourceId Pending address waiting for a successor's start
     * @param ?string $placementAgentId Agent whose placement change releases the effect
     * @return int Exact parked effect identity
     */
    private function recordRecoveryEffect(
        SignalHoldIndex $batch, string $acceptKey, string $page, Closure $recover, ?PeerNodeSession $trackedSession = null,
        ?int $placementSourceId = null, ?string $placementAgentId = null,
    ): int {
        $id = ++$this->recoveryEffectSequence;
        $scope = $this->recoveryScopes[$acceptKey][$page] ??= new SignalHoldIndex();
        $this->recoveryEffects[$id] = new PendingPageRecoveryEffect(
            $acceptKey, $page, $scope, $batch, $recover, $placementSourceId, $placementAgentId,
        );
        $batch->add($id);
        $scope->add($id);
        if ($trackedSession !== null) {
            $session = spl_object_id($trackedSession);
            $this->trackedEffectSessions[$id] = $session;
            ($this->trackedReturnEffects[$session] ??= new SignalHoldIndex())->add($id);
        }
        return $id;
    }

    /** @return Generator<int, ?Closure(SignalDispatch): Generator<int, void>> Work woken by facts already admitted */
    public function releasedRegistrationRecoveries(): Generator
    {
        $tail = $this->recoveryReleaseSequence;
        while (($key = array_key_first($this->readyRegistrationRecoveries)) !== null && $key <= $tail) {
            $batch = $this->readyRegistrationRecoveries[$key];
            $id = $batch->successor(null);
            if ($id === null) {
                unset($this->readyRegistrationRecoveries[$key]);
                yield null;
                continue;
            }
            yield $this->takeRecoveryEffect($id)?->resume;
        }
        while (($key = array_key_first($this->readyRetiredAddressCleanup)) !== null && $key <= $tail) {
            $batch = $this->readyRetiredAddressCleanup[$key];
            $retire = $batch->dequeue();
            if ($batch->isEmpty()) {
                unset($this->readyRetiredAddressCleanup[$key]);
            }
            $retire();
            yield null;
        }
    }

    /**
     * @param int $id Exact effect to claim for one visit or retire on cancellation
     * @return ?PendingPageRecoveryEffect Effect released from its original indexes
     */
    private function takeRecoveryEffect(int $id): ?PendingPageRecoveryEffect
    {
        $effect = $this->recoveryEffects[$id] ?? null;
        if ($effect === null) {
            return null;
        }
        unset($this->recoveryEffects[$id]);
        if (($this->syntheticRecoveryEffects[$effect->acceptKey] ?? null) === $id) {
            unset($this->syntheticRecoveryEffects[$effect->acceptKey]);
        }
        if (($this->completionRecoveryEffects[$effect->acceptKey][$effect->page][0] ?? null) === $id) {
            unset($this->completionRecoveryEffects[$effect->acceptKey][$effect->page]);
            if ($this->completionRecoveryEffects[$effect->acceptKey] === []) {
                unset($this->completionRecoveryEffects[$effect->acceptKey]);
            }
        }
        $session = $this->trackedEffectSessions[$id] ?? null;
        if ($session !== null) {
            unset($this->trackedEffectSessions[$id]);
            $index = $this->trackedReturnEffects[$session];
            $index->remove($id);
            if ($index->isEmpty()) {
                unset($this->trackedReturnEffects[$session]);
            }
        }
        $effect->batch->remove($id);
        if ($effect->placementSourceId !== null) {
            unset($this->placementEffectsBySource[$effect->placementSourceId]);
            if (($this->placementRecoveryEffects[$effect->placementAgentId] ?? null) === $effect->batch && $effect->batch->isEmpty()) {
                unset($this->placementRecoveryEffects[$effect->placementAgentId]);
            }
        }
        $effect->scope->remove($id);
        if ($effect->scope->isEmpty() && ($this->recoveryScopes[$effect->acceptKey][$effect->page] ?? null) === $effect->scope) {
            unset($this->recoveryScopes[$effect->acceptKey][$effect->page]);
            if ($this->recoveryScopes[$effect->acceptKey] === []) {
                unset($this->recoveryScopes[$effect->acceptKey]);
            }
        }
        return $effect;
    }

    /**
     * A fact holds only its revision. A later completion retires one payload and keeps that
     * one address as long as it remains visible to a capture or behind an outstanding freeze.
     *
     * @return Closure(string, string, int): Generator<int, ?PendingPageRecoveryAddress> Original addresses for one captured page
     */
    public function captureRegistrationAddresses(): Closure
    {
        $capture = new PendingPageAddressCapture(++$this->sourceSequence, $this->releaseAddressCapture(...));
        ($this->addressCaptures ??= new SignalHoldIndex())->add($capture->revision);

        return fn (string $acceptKey, string $page, int $watermark): Generator => $this->walkRegistrationRecoveryAddresses(
            $acceptKey, $page, $watermark, $capture,
        );
    }

    /**
     * @param string $acceptKey Original connection address
     * @param string $page Registered page
     * @param int $watermark Last address at the recovery fact
     * @param PendingPageAddressCapture $capture Original observation that still retains eligible addresses
     * @return Generator<int, ?PendingPageRecoveryAddress> One bounded visit per original address
     */
    private function walkRegistrationRecoveryAddresses(
        string $acceptKey, string $page, int $watermark, PendingPageAddressCapture $capture,
    ): Generator {
        $index = $this->recoveryAddressesByPage[$acceptKey][$page] ?? null;
        foreach ($index?->candidates($watermark) ?? [] as $sourceId) {
            $address = $this->recoveryAddresses[$sourceId] ?? null;
            yield $address !== null && ($address->retiredAt === null || $capture->revision < $address->retiredAt)
                && ($address->replacedAt === null || $watermark < $address->replacedAt) ? $address : null;
        }
    }

    /** @param int $revision Finite observation that no longer has any reader */
    private function releaseAddressCapture(int $revision): void
    {
        $this->addressCaptures->remove($revision);
        $first = array_key_first($this->capturedRetirements);
        if ($first !== null && !$this->captureRetirementQueued && !$this->hasAddressCaptureBefore($this->capturedRetirements[$first])) {
            $this->captureRetirementQueued = true;
            $this->cleanup->schedule($this->retireCapturedAddresses());
        }
    }

    /**
     * @param int $revision End of the address's visibility
     * @return bool Whether a live observation can still see that address
     */
    private function hasAddressCaptureBefore(int $revision): bool
    {
        $oldest = $this->addressCaptures?->successor(null);
        return $oldest !== null && $oldest < $revision;
    }

    /** @return Generator<int, void> Effect-free admission followed by one address retirement per step */
    private function retireCapturedAddresses(): Generator
    {
        yield;
        try {
            while (($id = array_key_first($this->capturedRetirements)) !== null
                && !$this->hasAddressCaptureBefore($this->capturedRetirements[$id])) {
                $this->forgetRecoveryAddress($id);
                yield;
            }
        } finally {
            $this->captureRetirementQueued = false;
        }
    }

    /**
     * @param string $agentId Agent whose address may have become available
     * @return ?Generator<int, int> Original handoff generations, including ones refused on a former host
     */
    public function handoffCandidates(string $agentId): ?Generator
    {
        return ($this->handoffsByAgent[$agentId] ?? null)?->candidates($this->sourceSequence);
    }

    /**
     * @param string $nodeId Departing node
     * @return int Unique boundary covering the node's currently addressed page attempts
     */
    public function holdNodeRecovery(string $nodeId): int
    {
        $boundary = ++$this->sourceSequence;
        ++$this->recoveryGuardRevision;
        ($this->nodeRecoveryBoundaries[$nodeId] ??= new SignalHoldIndex())->add($boundary);
        return $boundary;
    }

    /**
     * @param string $nodeId Departed node
     * @param int $boundary Exact departure that finished its freeze
     */
    public function releaseNodeRecovery(string $nodeId, int $boundary): void
    {
        ++$this->recoveryGuardRevision;
        $boundaries = $this->nodeRecoveryBoundaries[$nodeId] ?? null;
        $boundaries?->remove($boundary);
        if ($boundaries?->isEmpty()) {
            unset($this->nodeRecoveryBoundaries[$nodeId]);
        }
        $release = ++$this->recoveryReleaseSequence;
        if (isset($this->registrationRecoveries[$boundary])) {
            $this->readyRegistrationRecoveries[$release] = $this->registrationRecoveries[$boundary];
            unset($this->registrationRecoveries[$boundary]);
        }
        if (isset($this->retiredAddressCleanup[$boundary])) {
            $this->readyRetiredAddressCleanup[$release] = $this->retiredAddressCleanup[$boundary];
            unset($this->retiredAddressCleanup[$boundary]);
        }
    }

    /**
     * @param string $acceptKey Original connection selecting an address
     * @param string $page Scoped page
     * @return array{int, int} Freeze or reassignment revision and last address selection for the page
     */
    public function recoveryGuardRevision(string $acceptKey, string $page): array
    {
        return [$this->recoveryGuardRevision, $this->connections[$acceptKey]->pages[$page]->addressRevision ?? 0];
    }

    /**
     * @param ?string $nodeId Original selected node, absent for a local attempt
     * @param int $sourceId Address captured by a recovery fact
     * @return ?int A departure still holding that address, including after normal token completion
     */
    public function blockingNodeAddress(?string $nodeId, int $sourceId): ?int
    {
        $boundary = $nodeId === null ? null : ($this->nodeRecoveryBoundaries[$nodeId] ?? null)?->lastIdentity();

        return $boundary !== null && $sourceId <= $boundary ? $boundary : null;
    }

    /**
     * @param PendingPageDelivery $pending Current exact attempt seeking recovery
     * @return bool Whether a departure still holds this selected address generation
     */
    public function holdsNodeRecovery(PendingPageDelivery $pending): bool
    {
        $sourceId = $this->sourceId($pending);

        return $sourceId !== null && $this->blockingNodeAddress($pending->nodeId, $sourceId) !== null;
    }

    /**
     * @param string $acceptKey Original connection ending its wait
     * @param ?string $page Original page, absent for the whole connection
     * @return Generator<int, void> Indexed physical cleanup after immediate logical invalidation
     */
    public function cancelConnection(string $acceptKey, ?string $page = null): Generator
    {
        $connection = $this->connections[$acceptKey] ?? null;
        if ($page === null || $page === HilosPageConstants::HILOS_MAINTENANCE) {
            ($this->maintenanceSubscribes[$acceptKey][1] ?? null)?->cancel();
        }
        if ($page === null || isset($this->syntheticPageAdmissions[$acceptKey][$page])) {
            $this->forgetSyntheticPageAdmission($acceptKey);
        }
        if ($page === null || ($this->trackedReturnRegistrations[$acceptKey][1]->page ?? null) === $page) {
            $this->forgetTrackedReturn($acceptKey);
        }
        if ($page === null) {
            if ($connection !== null) {
                $connection->active = false;
            }
            unset($this->connections[$acceptKey]);
            $identities = ($connection?->identities ?? new SignalHoldIndex())->candidates();
            $scopes = $this->recoveryScopes[$acceptKey] ?? [];
            unset($this->recoveryScopes[$acceptKey]);
            $addresses = $this->recoveryAddressesByPage[$acceptKey] ?? [];
            unset($this->recoveryAddressesByPage[$acceptKey]);
        } else {
            $bucket = $connection?->pages[$page] ?? null;
            if ($bucket !== null) {
                $bucket->active = false;
                unset($connection->pages[$page]);
                $connection->setPageTail($page, null);
            }
            $identities = ($bucket?->identities ?? new SignalHoldIndex())->candidates();
            $scope = $this->recoveryScopes[$acceptKey][$page] ?? null;
            $scopes = $scope === null ? [] : [$scope];
            unset($this->recoveryScopes[$acceptKey][$page]);
            if (($this->recoveryScopes[$acceptKey] ?? null) === []) {
                unset($this->recoveryScopes[$acceptKey]);
            }
            $addresses = isset($this->recoveryAddressesByPage[$acceptKey][$page]) ? [$this->recoveryAddressesByPage[$acceptKey][$page]] : [];
            unset($this->recoveryAddressesByPage[$acceptKey][$page]);
            if (($this->recoveryAddressesByPage[$acceptKey] ?? null) === []) {
                unset($this->recoveryAddressesByPage[$acceptKey]);
            }
        }
        Hilos::$cluster?->probePageGate()?->retireSource($this);
        return $this->cancellation($identities, $scopes, $addresses);
    }

    /**
     * @param list<string> $agentIds Original lost local agents
     * @param ?string $nodeId Original lost remote node
     * @param ?string $acceptKey One connection changing owner
     * @param ?string $page Original page of that connection
     * @return Generator<int, ?int> Scalar source generations from the original finite addressed cohort
     */
    public function recoveryCandidates(array $agentIds = [], ?string $nodeId = null, ?string $acceptKey = null, ?string $page = null): Generator
    {
        $tail = $this->sourceSequence;
        if ($acceptKey !== null) {
            $bucket = ($this->connections[$acceptKey] ?? null)?->pages[$page] ?? null;
            return $this->connectionCandidates(($bucket?->identities ?? new SignalHoldIndex())->candidates(), $tail);
        }
        if ($nodeId !== null) {
            return $this->nodeCandidates(
                ($this->byNode[$nodeId] ?? new SignalHoldIndex())->candidates($this->sourceConnectionSequence),
                $this->sequence, $tail, $nodeId,
            );
        }
        return $this->agentCandidates($agentIds, $this->sourceConnectionSequence, $this->sequence, $tail);
    }

    /**
     * @param PendingPageEntry $entry Existing original obligation
     * @return bool Whether its original connection and page lifetimes remain current
     */
    private function isActive(PendingPageEntry $entry): bool
    {
        return $entry->connection->active && $entry->bucket->active;
    }

    /** @param int $id Original obligation whose payload is now complete or abandoned */
    private function settle(int $id): void
    {
        $entry = $this->entries[$id] ?? null;
        if ($entry === null) {
            return;
        }
        unset($this->entries[$id], $this->byToken[$entry->acceptKey][$entry->deliveryId]);
        if ($this->byToken[$entry->acceptKey] === []) {
            unset($this->byToken[$entry->acceptKey]);
        }
        if ($this->isActive($entry) && isset($this->recoveryAddresses[$entry->sourceId])) {
            $this->retireRecoveryAddress($this->recoveryAddresses[$entry->sourceId]);
        }
        $this->forgetSource($entry);
        $entry->connection->identities->remove($id);
        $entry->bucket->identities->remove($id);
        if (($entry->connection->pages[$entry->page] ?? null) === $entry->bucket) {
            $tail = $entry->bucket->identities->lastIdentity();
            $entry->connection->setPageTail($entry->page, $tail);
            if ($tail === null) {
                unset($entry->connection->pages[$entry->page]);
            }
        }
        if ($entry->connection->identities->isEmpty() && ($this->connections[$entry->acceptKey] ?? null) === $entry->connection) {
            unset($this->connections[$entry->acceptKey]);
        }
        ($this->settled)($entry);
    }

    /** @param PendingPageRecoveryAddress $address Selected address whose pending payload has ended */
    private function retireRecoveryAddress(PendingPageRecoveryAddress $address): void
    {
        $boundary = $this->blockingNodeAddress($address->nodeId, $address->sourceId);
        if ($boundary !== null) {
            $sourceId = $address->sourceId;
            ($this->retiredAddressCleanup[$boundary] ??= new SplQueue())->enqueue(function () use ($sourceId): void {
                if (isset($this->recoveryAddresses[$sourceId])) {
                    $this->retireRecoveryAddress($this->recoveryAddresses[$sourceId]);
                }
            });
            return;
        }
        $address->retiredAt = ++$this->sourceSequence;
        if ($this->hasAddressCaptureBefore($address->retiredAt)) {
            $this->capturedRetirements[$address->sourceId] = $address->retiredAt;
        } else {
            $this->forgetRecoveryAddress($address->sourceId);
        }
    }

    /** @param int $sourceId Exact retired address with no outstanding reader, or canceled address */
    private function forgetRecoveryAddress(int $sourceId): void
    {
        $address = $this->recoveryAddresses[$sourceId];
        unset($this->recoveryAddresses[$sourceId], $this->capturedRetirements[$sourceId]);
        if (($this->recoveryAddressesByToken[$address->acceptKey][$address->deliveryId] ?? null) === $address) {
            unset($this->recoveryAddressesByToken[$address->acceptKey][$address->deliveryId]);
            if ($this->recoveryAddressesByToken[$address->acceptKey] === []) {
                unset($this->recoveryAddressesByToken[$address->acceptKey]);
            }
        }
        $index = $this->recoveryAddressesByPage[$address->acceptKey][$address->page] ?? null;
        $index?->remove($sourceId);
        if ($index?->isEmpty()) {
            unset($this->recoveryAddressesByPage[$address->acceptKey][$address->page]);
            if ($this->recoveryAddressesByPage[$address->acceptKey] === []) {
                unset($this->recoveryAddressesByPage[$address->acceptKey]);
            }
        }
    }

    /** @param PendingPageEntry $entry Original selected-address generation being retired */
    private function forgetSource(PendingPageEntry $entry): void
    {
        $maintenance = $this->maintenanceSubscribes[$entry->acceptKey] ?? null;
        if ($maintenance !== null && $maintenance[0] === $entry->sourceId) {
            $maintenance[1]->cancel();
        }
        $placementEffect = $this->placementEffectsBySource[$entry->sourceId] ?? null;
        if ($placementEffect !== null) {
            $this->takeRecoveryEffect($placementEffect);
        }
        unset($this->sources[$entry->sourceId], $this->nodeRefusals[$entry->sourceId], $this->pageOutcomes[$entry->sourceId]);
        Hilos::$cluster?->probePageGate()?->retireSource($this, $entry->sourceId);
        $session = $this->trackedReturnSessions[$entry->sourceId] ?? null;
        if ($session !== null) {
            unset($this->trackedReturnSessions[$entry->sourceId]);
            $index = $this->trackedReturnSources[$session];
            $index->remove($entry->sourceId);
            if ($index->isEmpty()) {
                unset($this->trackedReturnSources[$session]);
            }
        }
        $this->forgetRefusalPeer($entry->sourceId);
        $handoffs = $this->handoffsByAgent[$entry->agentId] ?? null;
        $handoffs?->remove($entry->sourceId);
        if ($handoffs?->isEmpty()) {
            unset($this->handoffsByAgent[$entry->agentId]);
        }
        $source = $this->sourceConnections[$entry->sourceConnectionId] ?? null;
        if ($source === null || --$source->pending > 0) {
            return;
        }
        unset($this->sourceConnections[$source->id], $source->connection->sources[$source->key]);
        if ($source->nodeId === null) {
            $index = $this->byAgent[$source->agentId] ?? null;
            $index?->remove($source->id);
            if ($index?->isEmpty()) {
                unset($this->byAgent[$source->agentId]);
            }
        } else {
            $index = $this->byNode[$source->nodeId] ?? null;
            $index?->remove($source->id);
            if ($index?->isEmpty()) {
                unset($this->byNode[$source->nodeId]);
            }
        }
    }

    /** @param int $sourceId Exact refusal claim leaving its current peer wait */
    private function forgetRefusalPeer(int $sourceId): void
    {
        $this->unlocatedRefusals?->remove($sourceId);
        $peer = $this->refusalPeers[$sourceId] ?? null;
        if ($peer !== null) {
            unset($this->refusalPeers[$sourceId]);
            $index = $this->refusalsByPeer[$peer];
            $index->remove($sourceId);
            if ($index->isEmpty()) {
                unset($this->refusalsByPeer[$peer]);
            }
        }
    }

    /**
     * @param Generator<int, int> $identities Captured original admissions
     * @param array<array-key, SignalHoldIndex> $scopes Exact page effects detached on cancellation
     * @param array<array-key, SignalHoldIndex> $addresses Exact address indexes detached on cancellation
     * @return Generator<int, void> Physical payload release without a roster snapshot
     */
    private function cancellation(Generator $identities, array $scopes, array $addresses): Generator
    {
        yield;
        foreach ($scopes as $scope) {
            foreach ($scope->candidates() as $id) {
                $this->takeRecoveryEffect($id);
                yield;
            }
        }
        foreach ($addresses as $index) {
            foreach ($index->candidates() as $id) {
                $index->remove($id);
                if (isset($this->recoveryAddresses[$id])) {
                    $this->forgetRecoveryAddress($id);
                }
                yield;
            }
        }
        foreach ($identities as $id) {
            $this->settle($id);
            yield;
        }
    }

    /**
     * @param Generator<int, int> $identities Original page admissions
     * @param int $tail Last source generation at the recovery fact
     * @return Generator<int, ?int> Current original source, or an empty bounded visit
     */
    private function connectionCandidates(Generator $identities, int $tail): Generator
    {
        foreach ($identities as $id) {
            $entry = $this->entries[$id] ?? null;
            yield $entry !== null && $entry->sourceId <= $tail ? $entry->sourceId : null;
        }
    }

    /**
     * @param list<string> $agentIds Original local loss cohort
     * @param int $interestTail Last original connection-interest generation
     * @param int $entryTail Last original pending admission
     * @param int $tail Last original selected-address generation
     * @return Generator<int, ?int> Deduplicated original agent source generations
     */
    private function agentCandidates(array $agentIds, int $interestTail, int $entryTail, int $tail): Generator
    {
        $agents = [];
        foreach ($agentIds as $agentId) {
            $agents[$agentId] = true;
            yield null;
        }
        $seen = [];
        foreach ($agents as $agentId => $_) {
            foreach (($this->byAgent[$agentId] ?? new SignalHoldIndex())->candidates($interestTail) as $interestId) {
                yield null;
                $source = $this->sourceConnections[$interestId] ?? null;
                if ($source === null || isset($seen[spl_object_id($source->connection)])) {
                    continue;
                }
                $seen[spl_object_id($source->connection)] = true;
                yield from $this->selectedConnectionCandidates($source->connection->identities->candidates($entryTail), $tail, $agents);
            }
        }
    }

    /**
     * @param Generator<int, int> $interests Original connection interests in the lost node
     * @param int $entryTail Last original pending admission
     * @param int $tail Last original selected-address generation
     * @param string $nodeId Original remote node
     * @return Generator<int, ?int> Original attempts in their connection's original admission order
     */
    private function nodeCandidates(Generator $interests, int $entryTail, int $tail, string $nodeId): Generator
    {
        foreach ($interests as $interestId) {
            yield null;
            $source = $this->sourceConnections[$interestId] ?? null;
            if ($source !== null) {
                yield from $this->selectedConnectionCandidates($source->connection->identities->candidates($entryTail), $tail, [], $nodeId);
            }
        }
    }

    /**
     * @param Generator<int, int> $identities Original pending admissions in connection order
     * @param int $tail Last selected-address generation at the loss fact
     * @param array<string, true> $agents Original local agent membership set
     * @param ?string $nodeId Original remote node, absent for local agents
     * @return Generator<int, ?int> Original matching selected-address identity, or an empty bounded visit
     */
    private function selectedConnectionCandidates(Generator $identities, int $tail, array $agents, ?string $nodeId = null): Generator
    {
        foreach ($identities as $id) {
            $entry = $this->entries[$id] ?? null;
            $matches = $entry !== null && $entry->sourceId <= $tail
                && ($nodeId === null ? ($entry->nodeId === null && isset($agents[$entry->agentId])) : $entry->nodeId === $nodeId);
            yield $matches ? $entry->sourceId : null;
        }
    }
}
