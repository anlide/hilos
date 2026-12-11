<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Generator;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerRtSnapshotOutcome;
use Hilos\Cluster\Peer\Session\PeerRtSnapshotRepairCause;
use Hilos\Cluster\Peer\Session\PeerRtSnapshotWait;
use Hilos\Cluster\Peer\Session\PeerSourceInterestAdmission;
use Hilos\Socket\Client\WorkerClient;
use WeakMap;
use WeakReference;

/**
 * Gates the first worker snapshot on addressing the interest and confirming the work owed by
 * each exact peer session. A repair can replace one collection's missing confirmation.
 *
 * The daemon master owns these waits. Their coordinates belong to individual exchanges and
 * are local to the master. An expired wait leaves its confirmation missing.
 */
final class RtCopyConfirmation
{
    /**
     * @var bool Whether there is a mesh whose answers a copy waits for; off-cluster a copy is all there is. Set as the
     *      master's loop starts, before its first announcement: a collection taken up earlier waits for that one too.
     */
    private bool $awaitsPeers = false;

    /** @var array<string, RtReadInterest> Uninterrupted reading of the collections in the last announcement */
    private array $read = [];

    /** @var array<string, RtReadInterest> Newly read collections whose publication may still be addressing its cohort */
    private array $unaddressed = [];
    private int $readRevision = 0;

    /** @var ?WeakMap<PeerNodeSession, true> Initial pictures still addressing */
    private ?WeakMap $initialAddresses = null;
    /** @var ?WeakMap<PeerNodeSession, int> Exact session's position in the replica freeze ledger */
    private ?WeakMap $replicaFreezes = null;

    private ?SignalHoldIndex $replicaFreezePositions = null;
    private int $replicaFreezeSequence = 0;

    /** @var array<int, RtReplicaCohortRead> Original membership by active loss position */
    private array $replicaFreezeCohorts = [];

    /** @var array<string, int> Last checked loss position per RT collection */
    private array $replicaFreezeChecked = [];

    /** @var array<string, int> Exact freeze blocking a collection after an addressed check */
    private array $replicaFreezeBlockers = [];

    /** @var array<string, true> Collections with a readiness continuation on the source FIFO */
    private array $replicaFreezeChecksQueued = [];

    /** @var ?Closure(string, int): void Source FIFO cue for a finite collection check */
    private ?Closure $checkReplicaFreezeReadiness = null;

    /** @var array<string, WeakMap<PeerNodeSession, PeerRtSnapshotWait|false>> Missing confirmations; false has no serviceable attempt */
    private array $incomplete = [];

    /** @var array<string, WeakMap<PeerNodeSession, array<string, Closure(): void>>> Repairs waiting for the session's interest */
    private array $deferredRepairs = [];

    /** @var array<string, true> Read collections whose first copy needs remote snapshots */
    private array $replicated = [];

    /** @var array<string, true> Last locally covered reads, until release has registered its cohort */
    private array $localCopies = [];

    /** @var ?Closure(string): ?bool Live full claim, absent for collections excluded from transfer */
    private ?Closure $ownsLocal = null;
    /** @var ?Closure(): bool Live exact peer cohort, when the gate is bound to the peer server */
    private ?Closure $hasReleasePeers = null;

    /** @var array<string, array<int, RtWorkerSnapshotRequest>> First snapshot requests by collection and worker index */
    private array $waitingWorkers = [];

    /** @var array<string, true> Collections whose announcement reached a node, until they are confirmed */
    private array $awaitedSomebody = [];

    /** @var array<string, WeakMap<PeerNodeSession, array<int, RtHolderQuery>>> Original cues blocked at exact holder slots */
    private array $holderQueries = [];
    /** @var array<string, WeakMap<PeerNodeSession, true>> Initial or first-confirmation queries admitted during this read */
    private array $firstHolderQueries = [];

    /**
     * @var array<string, array<string, true>> Collections read here, each with the nodes a snapshot of it from which was
     *      published since it was added: those owners spoke for their rows of it, so a holder's offer of rows such a node
     *      wrote is not their word while the node is linked ({@see self::wasHandedOver()})
     */
    private array $handedOver = [];

    /**
     * @param Closure(string): ?bool $ownsLocal Exact current source of transferable full local claims
     * @param ?Closure(): bool $hasReleasePeers Whether any exact session can owe an area
     */
    public function observeLocalOwnership(Closure $ownsLocal, ?Closure $hasReleasePeers): void
    {
        $this->ownsLocal = $ownsLocal;
        $this->hasReleasePeers = $hasReleasePeers;
    }

    /** @param Closure(string, int): void $check Source FIFO cue for a collection and its original loss tail */
    public function observeReplicaFreezeReadiness(Closure $check): void
    {
        $this->checkReplicaFreezeReadiness ??= $check;
    }

    /**
     * @param bool $awaitsPeers Whether this node is on a mesh whose nodes answer what it reads
     */
    public function awaitPeers(bool $awaitsPeers): void
    {
        $this->awaitsPeers = $awaitsPeers;
    }

    /**
     * @return bool Whether this node is on a mesh whose nodes answer what it reads
     */
    public function awaitsPeers(): bool
    {
        return $this->awaitsPeers;
    }

    /**
     * @return list<string> RT collections the last announcement named
     */
    public function readCollections(): array
    {
        return array_map(strval(...), array_keys($this->read));
    }

    /**
     * @param string $collectionKey RT collection to ask about
     * @return bool Whether the last announcement named it - off the mesh, whether anything is said at all
     */
    public function isRead(string $collectionKey): bool
    {
        return !$this->awaitsPeers || isset($this->read[$collectionKey]);
    }

    /**
     * @param string $collectionKey RT collection whose reading is being used
     * @return ?RtReadInterest Current reading, absent if it was withdrawn
     */
    public function readInterest(string $collectionKey): ?RtReadInterest
    {
        return $this->read[$collectionKey] ?? null;
    }

    /** @return array<string, RtReadInterest> Original reading identities for a finite query */
    public function readInterests(): array
    {
        return $this->read;
    }

    /** @return int Basis of a prepared change to the local reader picture */
    public function readRevision(): int
    {
        return $this->readRevision;
    }

    /**
     * @param string $collectionKey RT collection to ask about
     * @return bool Whether addressing or any exact peer's confirmation is still missing, even after its active wait ends
     */
    public function isAwaited(string $collectionKey): bool
    {
        $local = $this->ownsLocal === null ? null : ($this->ownsLocal)($collectionKey);
        if ($local === true) {
            return false;
        }
        if ($this->awaitsPeers && ((isset($this->localCopies[$collectionKey])
                && ($this->hasReleasePeers === null || ($this->hasReleasePeers)()))
            || (isset($this->read[$collectionKey]) && $local === false
                && $this->initialAddresses !== null && count($this->initialAddresses) > 0))) {
            return true;
        }
        if (isset($this->replicated[$collectionKey]) && (($this->unaddressed[$collectionKey]->addressing ?? false)
            || ($this->initialAddresses !== null && count($this->initialAddresses) > 0)
            || (isset($this->incomplete[$collectionKey]) && count($this->incomplete[$collectionKey]) > 0)
            || (isset($this->deferredRepairs[$collectionKey]) && count($this->deferredRepairs[$collectionKey]) > 0))) {
            return true;
        }

        return $this->awaitsPeers && $this->awaitsReplicaFreeze($collectionKey);
    }

    /**
     * @param PeerNodeSession $session Exact publisher whose copy the reassessment follows
     * @param string $collectionKey Collection read by the original worker
     * @param WorkerClient $worker Original reader IPC
     * @param bool $addressed Whether the source has taken this node's initial reader picture
     * @return bool Whether that source or reader still owes the copy needed by the reassessment
     */
    public function awaitsReassessmentCopy(PeerNodeSession $session, string $collectionKey, WorkerClient $worker, bool $addressed): bool
    {
        $request = $this->waitingWorkers[$collectionKey][$worker->getWorkerIndex()] ?? null;
        return ($request !== null && $request->belongsTo($worker))
            || ($this->ownsLocal === null || !($this->ownsLocal)($collectionKey))
                && (($this->awaitsPeers && !$addressed) || isset($this->initialAddresses[$session])
                    || isset($this->incomplete[$collectionKey][$session]));
    }

    /** @param PeerNodeSession $session Exact session whose initial addressing now holds first snapshots */
    public function beginInitialAddress(PeerNodeSession $session): void
    {
        $this->initialAddresses ??= new WeakMap();
        $this->initialAddresses[$session] = true;
    }

    /**
     * @param PeerNodeSession $session Exact session whose initial addressing is over
     * @return Generator<int, void, mixed, list<string>> Waiting collections that can now serve their readers
     */
    public function finishInitialAddress(PeerNodeSession $session): Generator
    {
        if (!isset($this->initialAddresses[$session]) || ($session->rtReplicaLossAt !== null && !$session->rtReplicasFrozen)) {
            return [];
        }
        unset($this->initialAddresses[$session]);
        if (count($this->initialAddresses) > 0) {
            return [];
        }
        $ready = [];
        foreach ($this->read as $collectionKey => $reading) {
            if (($this->read[$collectionKey] ?? null) === $reading
                && (isset($this->waitingWorkers[$collectionKey]) || isset($this->holderQueries[$collectionKey])
                    || isset($this->awaitedSomebody[$collectionKey]))
                && !$this->isAwaited((string)$collectionKey)) {
                $ready[] = (string)$collectionKey;
            }
            yield;
        }
        return $ready;
    }

    /**
     * @param list<string> $collectionKeys Names already selected for a holder query
     * @return list<string> Names with no remaining barrier to asking a holder
     */
    public function availableForQuery(array $collectionKeys): array
    {
        return array_values(array_filter($collectionKeys, fn (string $collectionKey): bool => !$this->isAwaited($collectionKey)));
    }

    /**
     * @param string $collectionKey Collection at the original reader-interest change
     * @return bool Whether the first-confirmation broadcast already covers the pending first copy
     */
    public function awaitsFirstConfirmation(string $collectionKey): bool
    {
        return isset($this->replicated[$collectionKey])
            && (($this->unaddressed[$collectionKey]->addressing ?? false) || isset($this->awaitedSomebody[$collectionKey]));
    }

    /**
     * @param PeerNodeSession $session Exact ended generation whose stale marks are being delivered
     * @param RtReplicaCohortRead $cohort Original collection membership held before its first collection visit
     */
    public function holdReplicaFreeze(PeerNodeSession $session, RtReplicaCohortRead $cohort): void
    {
        $this->replicaFreezes ??= new WeakMap();
        if (isset($this->replicaFreezes[$session])) {
            return;
        }
        $loss = ++$this->replicaFreezeSequence;
        $this->replicaFreezes[$session] = $loss;
        $this->replicaFreezeCohorts[$loss] = $cohort;
        ($this->replicaFreezePositions ??= new SignalHoldIndex())->add($loss);
    }

    /**
     * @param string $collection Address of the first-copy check
     * @param int $through Finite loss tail taken when the source work was cued
     * @param bool $queued Whether this pass owns the pending source cue
     * @return Generator<int, void> One available loss position per allowance, stopping at an exact blocker
     */
    public function checkReplicaFreezeReadiness(string $collection, int $through, bool $queued = false): Generator
    {
        try {
            if ($this->hasReplicaFreezeBlocker($collection)) {
                return;
            }
            $after = $this->replicaFreezeChecked[$collection] ?? null;
            while (($loss = $this->replicaFreezePositions?->successor($after)) !== null && $loss <= $through) {
                yield;
                if ($this->hasReplicaFreezeBlocker($collection)) {
                    return;
                }
                $after = $this->replicaFreezeChecked[$collection] ?? null;
                if ($after !== null && $after >= $loss) {
                    continue;
                }
                $this->replicaFreezeChecked[$collection] = $after = $loss;
                if (($this->replicaFreezeCohorts[$loss] ?? null)?->holdsCopy($collection)) {
                    $this->replicaFreezeBlockers[$collection] = $loss;
                    return;
                }
            }
            $this->replicaFreezeChecked[$collection] = max($this->replicaFreezeChecked[$collection] ?? 0, $through);
        } finally {
            if ($queued) {
                unset($this->replicaFreezeChecksQueued[$collection]);
            }
        }
    }

    /**
     * @param string $collection Source whose readiness must be known before applying an offer
     * @return ?int Current unverified tail, absent when ready or blocked by an exact loss
     */
    public function uncheckedReplicaFreezeTail(string $collection): ?int
    {
        $last = $this->replicaFreezePositions?->lastIdentity();
        return $this->awaitsPeers && $last !== null && DaemonManager::isHandedOverInSnapshot($collection)
            && ($this->replicaFreezeChecked[$collection] ?? 0) < $last && !$this->hasReplicaFreezeBlocker($collection) ? $last : null;
    }

    /**
     * @param PeerNodeSession $session Exact generation whose original worker visits have finished
     * @return Generator<int, void, mixed, list<string>> Waiting copies that can now serve their readers
     */
    public function finishReplicaFreeze(PeerNodeSession $session): Generator
    {
        $loss = $this->replicaFreezes[$session] ?? null;
        if ($loss === null) {
            return [];
        }
        $cohort = $this->replicaFreezeCohorts[$loss];
        $ready = [];
        foreach ($cohort->collections() as $collection) {
            if ($collection !== null && DaemonManager::isHandedOverInSnapshot($collection)) {
                $cohort->releaseCopy($collection);
                if (!$this->isAwaited($collection)) {
                    $ready[] = $collection;
                }
            }
            yield;
        }
        unset($this->replicaFreezes[$session], $this->replicaFreezeCohorts[$loss]);
        $this->replicaFreezePositions->remove($loss);
        $cohort->releaseCopies();

        return $ready;
    }

    /**
     * @param PeerNodeSession $session Exact holder whose physical slot is visiting this cue
     * @param RtHolderQuery $query Original cue with its reading preserved
     * @param bool $interestAdmitted Whether the transport has taken this reading
     * @return bool Whether to include the name in this frame
     */
    public function admitsHolderQuery(PeerNodeSession $session, RtHolderQuery $query, bool $interestAdmitted): bool
    {
        $key = $query->collectionKey;
        if ($this->readInterest($key) !== $query->read || $session->session->endReason() !== null || $session->sourceInterestIsStale()
            || ($query->first && !$this->mayAskHolderOnFirstCopy($session, $key))) {
            return false;
        }
        if (!$this->isAwaited($key) && $interestAdmitted) {
            return true;
        }

        $this->deferHolderQuery($session, $query);

        return false;
    }

    /**
     * @param PeerNodeSession $session Exact holder still owed this cue
     * @param RtHolderQuery $query Original cue returning from an output pass
     */
    public function deferHolderQuery(PeerNodeSession $session, RtHolderQuery $query): void
    {
        $queries = $this->holderQueries[$query->collectionKey] ??= new WeakMap();
        $queries[$session] ??= [];
        $queries[$session][spl_object_id($query)] = $query;
    }

    /**
     * @param PeerNodeSession $session Exact recipient just admitted to a topic position
     * @param string $collectionKey Collection that might have been postponed there
     * @return bool Whether a question is owed to that recipient
     */
    public function hasDeferredHolderQueries(PeerNodeSession $session, string $collectionKey): bool
    {
        return isset($this->holderQueries[$collectionKey][$session]);
    }

    /**
     * @param PeerNodeSession $session Exact holder being asked
     * @param string $collectionKey Collection selected by an initial or first-confirmation query
     * @return bool Whether this read still owes the holder a first question
     */
    public function mayAskHolderOnFirstCopy(PeerNodeSession $session, string $collectionKey): bool
    {
        return $session->session->endReason() === null && !isset($this->firstHolderQueries[$collectionKey][$session]);
    }

    /**
     * @param PeerNodeSession $session Exact holder that took the query
     * @param list<string> $collections Names admitted by an initial or first-confirmation query
     */
    public function noteFirstHolderQuery(PeerNodeSession $session, array $collections): void
    {
        foreach ($collections as $collectionKey) {
            if ($this->isRead($collectionKey) && $this->mayAskHolderOnFirstCopy($session, $collectionKey)) {
                $asked = $this->firstHolderQueries[$collectionKey] ??= new WeakMap();
                $asked[$session] = true;
            }
        }
    }

    /**
     * Takes the exact cues that can be reconsidered. The final send can put the same cue back if another debt opened.
     *
     * @param list<string> $confirmed Collections whose outstanding debts just closed
     * @param ?PeerNodeSession $holder Exact holder with new admission, or null when the copy opened for every holder
     * @return Generator<int, void, mixed, WeakMap<PeerNodeSession, list<RtHolderQuery>>> Ready cues by exact session
     */
    public function queueDeferredHolderQueriesDelivery(array $confirmed, ?PeerNodeSession $holder = null): Generator
    {
        $ready = new WeakMap();
        foreach ($confirmed as $collectionKey) {
            yield;
            if ($holder !== null) {
                foreach ($this->takeHolderQueries($holder, $collectionKey) as $query) {
                    $ready[$holder] ??= [];
                    $ready[$holder][] = $query;
                    yield;
                }
                continue;
            }
            $slots = ($this->holderQueries[$collectionKey] ?? null)?->getIterator();
            while ($slots?->valid()) {
                $session = $slots->key();
                // Advance before removing the slot. The iterator follows removals by other passes as well.
                $slots->next();
                foreach ($this->takeHolderQueries($session, $collectionKey) as $query) {
                    $ready[$session] ??= [];
                    $ready[$session][] = $query;
                    yield;
                }
                yield;
            }
        }
        return $ready;
    }

    /**
     * @param list<string> $reads Complete local RT interest
     * @param list<string> $awaitingAnswers Newly read collections that need remote snapshots
     * @param ?int $version Version assigned by the publisher, or null without a publication
     */
    public function announce(array $reads, array $awaitingAnswers, ?int $version): void
    {
        $previous = $this->read;
        $local = [];
        if ($this->ownsLocal !== null) {
            foreach ($reads as $collectionKey) {
                if (($this->ownsLocal)($collectionKey)) {
                    $local[$collectionKey] = true;
                }
            }
        }
        $prepare = $this->prepareAnnouncement($reads, array_fill_keys($awaitingAnswers, true), $local);
        foreach ($prepare as $_) {
        }
        ($prepare->getReturn())($version, true);
        foreach ($previous as $collectionKey => $reading) {
            foreach ($this->retireReading((string)$collectionKey, $reading) as $_) {
            }
        }
    }

    /**
     * @param list<string> $reads Complete local RT interest
     * @param array<string, true> $awaitingAnswers Added names that need a remote copy
     * @param array<string, true> $full Added transferred collections that have a full local copy
     * @return Generator<int, void, mixed, Closure(?int, bool): void> Prepared atomic publication for a checked reader revision
     */
    public function prepareAnnouncement(array $reads, array $awaitingAnswers, array $full = []): Generator
    {
        $read = [];
        $replicated = [];
        $unaddressed = [];
        $local = [];
        $added = new RtReadInterest();
        foreach ($reads as $collectionKey) {
            $read[$collectionKey] = $this->read[$collectionKey] ?? $added;
            if ($read[$collectionKey] === $added) {
                $unaddressed[$collectionKey] = $added;
            } elseif ($this->unaddressed[$collectionKey]->addressing ?? false) {
                $unaddressed[$collectionKey] = $this->unaddressed[$collectionKey];
            }
            if (isset($this->replicated[$collectionKey]) || isset($awaitingAnswers[$collectionKey])) {
                $replicated[$collectionKey] = true;
            }
            if (isset($this->localCopies[$collectionKey]) || isset($full[$collectionKey])) {
                $local[$collectionKey] = true;
            }
            yield;
        }
        return function (?int $version, bool $hasRecipients) use ($added, $read, $replicated, $unaddressed, $local): void {
            $added->publish($version, $hasRecipients, ++$this->readRevision);
            $this->read = $read;
            $this->replicated = $replicated;
            $this->unaddressed = $unaddressed;
            $this->localCopies = $local;
        };
    }

    /**
     * @param string $collectionKey Name from the preceding reader picture
     * @param RtReadInterest $reading Exact reading from that picture
     * @return Generator<int, void> Retires obligations only while the reading is absent
     */
    public function retireReading(string $collectionKey, RtReadInterest $reading): Generator
    {
        if (isset($this->read[$collectionKey])) {
            return;
        }
        unset(
            $this->firstHolderQueries[$collectionKey],
            $this->holderQueries[$collectionKey],
            $this->handedOver[$collectionKey],
        );
        foreach ($this->waitingWorkers[$collectionKey] ?? [] as $workerIndex => $request) {
            if ($request->reading === $reading || ($request->reading === null && $request->revision < $reading->publishedRevision)) {
                unset($this->waitingWorkers[$collectionKey][$workerIndex]);
            }
        }
        if (($this->waitingWorkers[$collectionKey] ?? null) === []) {
            unset($this->waitingWorkers[$collectionKey]);
        }
        yield from $this->retireObligations($collectionKey, PeerRtSnapshotOutcome::InterestRemoved);
    }

    /**
     * A full local owner can give workers their first snapshot while still reading the same collection.
     * The claim supersedes remote obligations without changing the rows or their hand-over marks.
     *
     * @param list<string> $owned Collections with a current full local claim
     * @return list<string> Collections that can now serve their waiting workers
     */
    public function useLocalCopies(array $owned): array
    {
        $delivery = $this->useLocalCopiesDelivery($owned);
        foreach ($delivery as $_) {
        }
        return $delivery->getReturn();
    }

    /**
     * @param list<string> $owned Collections with a current full local claim
     * @return Generator<int, void, mixed, list<string>> Retires superseded obligations and returns newly local copies
     */
    public function useLocalCopiesDelivery(array $owned): Generator
    {
        $ready = [];
        foreach ($owned as $collectionKey) {
            yield;
            if ($this->ownsLocal !== null && !($this->ownsLocal)($collectionKey)) {
                continue;
            }
            if (isset($this->replicated[$collectionKey])) {
                if ($this->ownsLocal !== null) {
                    $this->localCopies[$collectionKey] = true;
                }
                yield from $this->retireObligations($collectionKey, PeerRtSnapshotOutcome::Superseded);
                $ready[] = $collectionKey;
            }
        }

        return $ready;
    }

    /**
     * @param list<string> $collections Read collections eligible for remote confirmation under the current claims
     * @return list<string> Collections that now need remote confirmation again
     */
    public function requireRemoteCopies(array $collections): array
    {
        $delivery = $this->requireRemoteCopiesDelivery($collections);
        foreach ($delivery as $_) {
        }
        $changed = $delivery->getReturn();
        foreach ($changed as $collectionKey) {
            $this->finishLocalRelease($collectionKey);
        }
        return $changed;
    }

    /**
     * @param list<string> $collections Read collections eligible for confirmation under the new claims
     * @return Generator<int, void, mixed, list<string>> Reads whose original version waits now cover a release
     */
    public function requireRemoteCopiesDelivery(array $collections): Generator
    {
        $changed = [];
        foreach ($collections as $collectionKey) {
            yield;
            $read = $this->readInterest($collectionKey);
            if ($read !== null && ($this->ownsLocal === null || !($this->ownsLocal)($collectionKey))
                && (!isset($this->replicated[$collectionKey]) || isset($this->localCopies[$collectionKey]))) {
                ++$this->readRevision;
                $this->replicated[$collectionKey] = true;
                $changed[] = $collectionKey;
                foreach ($this->incomplete[$collectionKey] ?? [] as $session => $_) {
                    yield;
                    if ($session->session->endReason() === null) {
                        $this->versionCoversRelease($session, $collectionKey);
                    }
                }
            }
        }

        return $changed;
    }

    /** @param string $collectionKey Released collection whose original sources have all been visited */
    public function finishLocalRelease(string $collectionKey): void
    {
        if ($this->ownsLocal === null || !($this->ownsLocal)($collectionKey)) {
            unset($this->localCopies[$collectionKey]);
            ++$this->readRevision;
        }
    }

    /**
     * @param array<string, true> $released Collections whose candidate registrations are complete
     * @return Generator<int, void, mixed, Closure(): void> Atomic release of the completed barrier
     */
    public function prepareLocalRelease(array $released): Generator
    {
        $local = [];
        foreach ($this->read as $collectionKey => $_) {
            if (isset($this->localCopies[$collectionKey]) && !isset($released[$collectionKey])) {
                $local[$collectionKey] = true;
            }
            yield;
        }
        return function () use ($local): void {
            $this->localCopies = $local;
            ++$this->readRevision;
        };
    }

    /**
     * Registers the debt before the sender can synchronously receive an answer or end the session.
     *
     * @param PeerNodeSession $session Exact recipient
     * @param int $version Version about to be written
     * @param list<string> $collections RT keys in the frame
     * @param bool $snapshot Whether the session takes the complete initial picture
     */
    public function address(PeerNodeSession $session, int $version, array $collections, bool $snapshot): void
    {
        $attempt = $session->sourceInterestAttempt();
        if ($attempt?->version !== $version || $attempt->snapshot !== $snapshot) {
            $attempt = null;
        }
        if ($snapshot && $attempt !== null && $session->tookSourceInterestPicture()) {
            return;
        }
        foreach ($collections as $collectionKey) {
            $read = $this->readInterest($collectionKey);
            $addsRead = $read?->version === $version;
            if ($attempt !== null && $read !== null && ($snapshot || $addsRead)) {
                // The visit owns its deadline even while the local copy covers the worker.
                $this->registerVersionWait($session, $version, $collectionKey, $attempt, $snapshot);
                continue;
            }
            if (!isset($this->replicated[$collectionKey]) || (!$snapshot && ($this->unaddressed[$collectionKey]->version ?? null) !== $version
                && (!$addsRead || !isset($this->deferredRepairs[$collectionKey][$session])))) {
                continue;
            }
            $this->registerVersionWait($session, $version, $collectionKey, $attempt, $snapshot);
        }
    }

    /**
     * @param int $version Version whose complete walk returned
     * @return list<string> Collections with no peer left to await
     */
    public function addressed(int $version): array
    {
        $delivery = $this->addressedDelivery($version);
        foreach ($delivery as $_) {
        }
        return $delivery->getReturn();
    }

    /**
     * @param int $version Version whose complete walk returned
     * @return Generator<int, void, mixed, list<string>> Visits outstanding addressing and returns newly confirmed collections
     */
    public function addressedDelivery(int $version): Generator
    {
        $confirmed = [];
        // The published read map is replaced as a unit. Its cursor never pins a mutable slot map.
        foreach ($this->read as $collectionKey => $reading) {
            if ($reading->version === $version && ($this->unaddressed[$collectionKey] ?? null) === $reading) {
                unset($this->unaddressed[$collectionKey]);
                ++$this->readRevision;
                if (isset($this->replicated[$collectionKey]) && !$this->isAwaited((string)$collectionKey)) {
                    $confirmed[] = (string)$collectionKey;
                }
            }
            yield;
        }

        return $confirmed;
    }

    /**
     * @param PeerNodeSession $session Exact sender or live recipient whose admission was refused
     * @param int $version Version answered or refused
     * @param list<string> $refusedCollections Collections the sender could not serve or whose admission failed
     * @param bool $admissionRefused Whether the local enqueue failed
     * @return list<string> Newly confirmed collections
     */
    public function noteAnswered(PeerNodeSession $session, int $version, array $refusedCollections, bool $admissionRefused = false): array
    {
        $delivery = $this->noteAnsweredDelivery($session, $version, $refusedCollections, $admissionRefused);
        foreach ($delivery as $_) {
        }
        return $delivery->getReturn();
    }

    /**
     * @param PeerNodeSession $session Exact sender or live recipient whose admission was refused
     * @param int $version Version answered or refused
     * @param list<string> $refusedCollections Collections the sender could not serve or whose admission failed
     * @param bool $admissionRefused Whether the local enqueue failed
     * @return Generator<int, void, mixed, list<string>> The exact debt walk, producing newly confirmed collections
     */
    public function noteAnsweredDelivery(
        PeerNodeSession $session, int $version, array $refusedCollections, bool $admissionRefused = false,
    ): Generator
    {
        $confirmed = [];
        $refused = [];
        foreach ($refusedCollections as $collectionKey) {
            if ($session->session->endReason() !== null) {
                return $confirmed;
            }
            $refused[$collectionKey] = true;
            yield;
        }
        foreach ($this->read as $collectionKey => $reading) {
            if ($session->session->endReason() !== null) {
                return $confirmed;
            }
            yield;
            if (($this->read[$collectionKey] ?? null) !== $reading || $session->session->endReason() !== null) {
                continue;
            }
            $wait = $this->incomplete[$collectionKey][$session] ?? null;
            if ($wait instanceof PeerRtSnapshotWait && $wait->version === $version) {
                if (isset($refused[$collectionKey])) {
                    $wait->answer($admissionRefused ? PeerRtSnapshotOutcome::AdmissionRefused : PeerRtSnapshotOutcome::ProducerRefused);
                } elseif (!$admissionRefused) {
                    $wait->answer(PeerRtSnapshotOutcome::Answered);
                    array_push($confirmed, ...$this->strike((string)$collectionKey, $session, $wait));
                }
            }
        }

        return $confirmed;
    }

    /**
     * @param PeerNodeSession $session Generation whose rows have been frozen by its end
     * @return list<string> Collections confirmed by that end
     */
    public function noteUnreachable(PeerNodeSession $session): array
    {
        $delivery = $this->noteUnreachableDelivery($session);
        foreach ($delivery as $_) {
        }
        return $delivery->getReturn();
    }

    /**
     * @param PeerNodeSession $session Generation whose rows have been frozen by its end
     * @return Generator<int, void, mixed, list<string>> Exact cleanup and newly confirmed collections
     */
    public function noteUnreachableDelivery(PeerNodeSession $session): Generator
    {
        if ($session->rtReplicaLossAt !== null && !$session->rtReplicasFrozen) {
            return [];
        }
        $confirmed = [];
        foreach ($this->read as $collectionKey => $_) {
            if (isset($this->holderQueries[$collectionKey][$session])) {
                $this->forgetHolderQuery($session, (string)$collectionKey);
            }
            $asked = $this->firstHolderQueries[$collectionKey] ?? null;
            if ($asked !== null) {
                unset($asked[$session]);
                if (count($asked) === 0) {
                    unset($this->firstHolderQueries[$collectionKey]);
                }
            }
            if (isset($this->deferredRepairs[$collectionKey][$session])) {
                $this->takeDeferredRepairs($session, (string)$collectionKey);
                if (!$this->isAwaited((string)$collectionKey)) {
                    $confirmed[] = (string)$collectionKey;
                }
            }
            $wait = $this->incomplete[$collectionKey][$session] ?? null;
            if ($wait !== null) {
                if ($wait instanceof PeerRtSnapshotWait) {
                    $wait->finish(PeerRtSnapshotOutcome::SessionEnded);
                }
                array_push($confirmed, ...$this->strike((string)$collectionKey, $session, $wait));
            }
            yield;
        }

        return $confirmed;
    }

    /**
     * Restores the debt of a publication whose collection slot ran under a full local claim.
     *
     * @param PeerNodeSession $session Candidate source of the collection
     * @param string $collectionKey Collection no longer fully owned here
     * @return bool Whether an exact version already covers this transition
     */
    public function versionCoversRelease(PeerNodeSession $session, string $collectionKey): bool
    {
        $existing = $this->incomplete[$collectionKey][$session] ?? null;
        if ($existing === false) {
            return true;
        }
        if ($existing?->version !== null) {
            $existing->expireIfDue();
            if ($existing->admission?->snapshot === false) {
                $this->awaitedSomebody[$collectionKey] = true;
            }
            return true;
        }
        return false;
    }

    /**
     * @param PeerNodeSession $session Exact session not yet ready to serve the collection
     * @param string $collectionKey Collection still owed an area
     * @param PeerRtSnapshotRepairCause $cause Independent reason for holding this repair
     * @param Closure(): void $resume Rechecks the original cause and registers any repair before sending
     */
    public function deferRepair(PeerNodeSession $session, string $collectionKey, PeerRtSnapshotRepairCause $cause, Closure $resume): void
    {
        ++$this->readRevision;
        $this->replicated[$collectionKey] = true;
        $repairs = $this->deferredRepairs[$collectionKey] ??= new WeakMap();
        $waiting = $repairs[$session] ?? [];
        $waiting[$cause->name] = $resume;
        $repairs[$session] = $waiting;
    }

    /**
     * @param PeerNodeSession $session Exact session whose stream recovered
     * @param string $collectionKey Collection whose rows have a new base
     * @return bool Whether a held-row repair cue was retired
     */
    public function forgetHeldRowsRepair(PeerNodeSession $session, string $collectionKey): bool
    {
        $repairs = $this->deferredRepairs[$collectionKey] ?? null;
        $waiting = $repairs[$session] ?? [];
        $cause = PeerRtSnapshotRepairCause::HeldRows->name;
        if (!isset($waiting[$cause])) {
            return false;
        }
        unset($waiting[$cause]);
        if ($waiting !== []) {
            $repairs[$session] = $waiting;
        } else {
            unset($repairs[$session]);
            if (count($repairs) === 0) {
                unset($this->deferredRepairs[$collectionKey]);
            }
        }
        return true;
    }

    /**
     * @param PeerNodeSession $session Exact session that can now serve the collection or has ended
     * @param string $collectionKey Collection whose deferred repairs are being considered
     * @return list<Closure(): void> Original continuations, with cancellation before independent repair cues
     */
    public function takeDeferredRepairs(PeerNodeSession $session, string $collectionKey): array
    {
        $repairs = $this->deferredRepairs[$collectionKey] ?? null;
        $waiting = $repairs[$session] ?? [];
        if ($waiting !== []) {
            unset($repairs[$session]);
            if (count($repairs) === 0) {
                unset($this->deferredRepairs[$collectionKey]);
            }
        }
        $retry = $waiting[PeerRtSnapshotRepairCause::CanceledImport->name] ?? null;
        if ($retry !== null) {
            unset($waiting[PeerRtSnapshotRepairCause::CanceledImport->name]);

            return [$retry, ...array_values($waiting)];
        }

        return array_values($waiting);
    }

    /**
     * Ends cues on a generation with an irreparable gap, keeping any missing confirmation.
     *
     * @param PeerNodeSession $session Exact generation whose outgoing interest became stale
     * @return Generator<int, void> One collection per step
     */
    public function retireStaleSessionCues(PeerNodeSession $session): Generator
    {
        foreach ($this->read as $collectionKey => $_) {
            if (isset($this->holderQueries[$collectionKey][$session])) {
                $this->forgetHolderQuery($session, (string)$collectionKey);
            }
            if (isset($this->deferredRepairs[$collectionKey][$session])) {
                $this->markUnserviceableCopy($session, (string)$collectionKey);
                $this->takeDeferredRepairs($session, (string)$collectionKey);
            }
            yield;
        }
    }

    /**
     * @param PeerNodeSession $session Generation with a permanently unavailable interest copy
     * @param string $collectionKey Collection whose missing area still prevents readiness
     */
    public function markUnserviceableCopy(PeerNodeSession $session, string $collectionKey): void
    {
        ++$this->readRevision;
        $this->replicated[$collectionKey] = true;
        $waits = $this->incomplete[$collectionKey] ??= new WeakMap();
        $waits[$session] ??= false;
    }

    /**
     * @param PeerNodeSession $session Session asked to restore its area
     * @param PeerRtSnapshotWait $repair Repair taken by that session before sending
     */
    public function reopen(PeerNodeSession $session, PeerRtSnapshotWait $repair): void
    {
        $collectionKey = $repair->collectionKey;
        if (!$this->awaitsPeers || !isset($this->read[$collectionKey])) {
            return;
        }
        ++$this->readRevision;
        $this->replicated[$collectionKey] = true;
        $waits = $this->incomplete[$collectionKey] ??= new WeakMap();
        $previous = $waits[$session] ?? null;
        if ($previous instanceof PeerRtSnapshotWait && $previous !== $repair) {
            $previous->expireIfDue();
            $previous->finish(PeerRtSnapshotOutcome::Superseded);
        }
        $waits[$session] = $repair;
    }

    /**
     * @param PeerNodeSession $session Generation answering the repair
     * @param PeerRtSnapshotWait $repair Matching attempt taken from that session
     * @param bool $refused Whether the producer could not prepare or queue its area
     * @return list<string> Collection newly confirmed, if any
     */
    public function noteRepairAnswered(PeerNodeSession $session, PeerRtSnapshotWait $repair, bool $refused): array
    {
        $repair->answer($refused ? PeerRtSnapshotOutcome::ProducerRefused : PeerRtSnapshotOutcome::Answered);
        return $refused ? [] : $this->strike($repair->collectionKey, $session, $repair);
    }

    /**
     * @param PeerNodeSession $session Exact session whose unsent repair was canceled
     * @param PeerRtSnapshotWait $repair Reserved but unsent coordinate
     */
    public function forgetUnsentRepair(PeerNodeSession $session, PeerRtSnapshotWait $repair): void
    {
        $this->strike($repair->collectionKey, $session, $repair);
    }

    /**
     * Notes a snapshot of a collection published here.
     *
     * @param string $collectionKey RT collection the snapshot was of
     * @param string $originNodeId Node whose area the snapshot carried
     */
    public function notePublished(string $collectionKey, string $originNodeId): void
    {
        if (isset($this->read[$collectionKey])) {
            $this->handedOver[$collectionKey][$originNodeId] = true;
        }
    }

    /**
     * Names, of the collections just confirmed, those confirmed for the first time since the
     * announcement that added them reached somebody. Their holders are asked for what they keep: the
     * owners' snapshots carry what the linked owners write, and nothing of a node whose session ended
     * meanwhile - a node that never held that node's rows has no other way to get them - and an owner
     * short of an operation hands nothing over at all (HIL-696). A wait reopened later is not a first
     * confirmation, and asks nobody.
     *
     * @param list<string> $confirmed Collections just confirmed
     * @return list<string> Those whose holders are asked
     */
    public function takeFirstConfirmed(array $confirmed): array
    {
        $first = [];
        foreach ($confirmed as $collectionKey) {
            if (isset($this->awaitedSomebody[$collectionKey])) {
                $first[] = $collectionKey;
            }
            unset($this->awaitedSomebody[$collectionKey]);
        }

        return $first;
    }

    /**
     * A node's snapshot speaks for that node's rows alone: its area may be part of the collection - its own
     * rows or sets - and a co-owner short of an operation hands nothing over (HIL-696), so the rows such a
     * node wrote reach this copy from the holders.
     *
     * @param string $collectionKey RT collection read here
     * @param string $originNodeId Node that wrote the rows asked about
     * @return bool Whether a snapshot of it from that node was published since it was added: the node spoke for
     *     its rows of it, and while it is linked they reach this copy from that node alone
     */
    public function wasHandedOver(string $collectionKey, string $originNodeId): bool
    {
        return isset($this->handedOver[$collectionKey][$originNodeId]);
    }

    /**
     * Whether a worker taking a collection up may be sent its snapshot now. When it may not, the
     * worker waits for the copy's confirmation ({@see self::takeWaitingWorkers()}).
     *
     * @param string $collectionKey RT collection the worker reads
     * @param int $workerIndex Worker that reads it
     * @param int $announcement Number of the worker's interest report the snapshot answers, which its head carries
     * @param ?WorkerClient $worker Original local transport, when checking an IPC request
     * @return bool True when the copy is confirmed, or no mesh is there to answer
     */
    public function admits(string $collectionKey, int $workerIndex, int $announcement, ?WorkerClient $worker = null): bool
    {
        if (!$this->isAwaited($collectionKey) && (!$this->awaitsPeers || isset($this->read[$collectionKey]))) {
            return true;
        }
        $reading = $this->readInterest($collectionKey);
        $previous = $this->waitingWorkers[$collectionKey][$workerIndex] ?? null;
        if ($previous === null || $previous->reading !== $reading || !$previous->belongsTo($worker)
            || $announcement > $previous->announcement) {
            $this->waitingWorkers[$collectionKey][$workerIndex] = new RtWorkerSnapshotRequest(
                $announcement, $reading, $this->readRevision, $worker === null ? null : WeakReference::create($worker),
            );
        }

        return false;
    }

    /**
     * @param string $collectionKey RT collection just confirmed
     * @return array<int, RtWorkerSnapshotRequest> Original requests no longer waiting, by worker index
     */
    public function takeWaitingWorkers(string $collectionKey): array
    {
        $workers = $this->waitingWorkers[$collectionKey] ?? [];
        unset($this->waitingWorkers[$collectionKey]);

        return $workers;
    }

    /**
     * @param int $workerIndex Worker whose link closed
     */
    public function forgetWorker(int $workerIndex): void
    {
        // This walk is synchronous. The array's live cursor avoids copying the other worker slots.
        foreach ($this->waitingWorkers as $collectionKey => &$workers) {
            unset($workers[$workerIndex]);
            if ($workers === []) {
                unset($this->waitingWorkers[$collectionKey]);
            }
        }
        unset($workers);
    }

    /**
     * @param PeerNodeSession $session Exact recipient owing the confirmation
     * @param int $version Version expected in its answer
     * @param string $collectionKey Collection covered by the version
     * @param ?PeerSourceInterestAdmission $attempt Physical publication, when backed by the peer transport
     * @param bool $snapshot Whether a new initial admission may replace a previously refused one
     */
    private function registerVersionWait(
        PeerNodeSession $session, int $version, string $collectionKey, ?PeerSourceInterestAdmission $attempt, bool $snapshot = false,
    ): void {
        $waits = $this->incomplete[$collectionKey] ??= new WeakMap();
        $previous = $waits[$session] ?? null;
        if ($previous instanceof PeerRtSnapshotWait) {
            $previous->expireIfDue();
        }
        if ($previous === null && $session->sourceInterestIsStale()) {
            $waits[$session] = false;
        } elseif ($previous === null || ($snapshot && $previous instanceof PeerRtSnapshotWait && $previous->version !== null
            && $previous->refused && ($version > $previous->version
                || ($attempt !== null && $previous->admission !== $attempt && $previous->admission?->refusedAt !== null)))) {
            $waits[$session] = $session->startRtSnapshotWait($collectionKey, version: $version, admission: $attempt);
        }
        if (isset($this->replicated[$collectionKey])
            && (($this->unaddressed[$collectionKey]->addressing ?? false)
                || (!$snapshot && $this->readInterest($collectionKey)?->version === $version))) {
            $this->awaitedSomebody[$collectionKey] = true;
        }
    }

    /**
     * @param string $collectionKey Collection no longer awaiting remote confirmation
     * @param PeerRtSnapshotOutcome $outcome Why an active obligation ends
     * @return Generator<int, void> Retires the captured exact waits in portions
     */
    private function retireObligations(string $collectionKey, PeerRtSnapshotOutcome $outcome): Generator
    {
        $waits = $this->incomplete[$collectionKey] ?? null;
        $superseded = $outcome === PeerRtSnapshotOutcome::Superseded;
        if ($outcome === PeerRtSnapshotOutcome::InterestRemoved) {
            unset($this->unaddressed[$collectionKey], $this->incomplete[$collectionKey]);
        }
        ++$this->readRevision;
        unset(
            $this->deferredRepairs[$collectionKey],
            $this->replicated[$collectionKey],
            $this->awaitedSomebody[$collectionKey],
        );
        $slots = $waits?->getIterator();
        while ($slots?->valid()) {
            $session = $slots->key();
            $wait = $slots->current();
            $slots->next();
            yield;
            if ($superseded && ($this->incomplete[$collectionKey][$session] ?? null) !== $wait) {
                continue;
            }
            if (!$wait instanceof PeerRtSnapshotWait) {
                if (!$superseded) {
                    unset($waits[$session]);
                }
                continue;
            }
            $wait->expireIfDue();
            if ($superseded && $wait->version !== null && $wait->admission !== null) {
                continue;
            }
            if (($waits[$session] ?? null) !== $wait) {
                continue;
            }
            unset($waits[$session]);
            if ($wait->repairId !== null) {
                $session->takeRtSnapshotRepair($wait->repairId);
            }
            $wait->finish($outcome);
        }
        if ($waits !== null && count($waits) === 0 && ($this->incomplete[$collectionKey] ?? null) === $waits) {
            unset($this->incomplete[$collectionKey]);
        }
    }

    /**
     * @param string $collection RT collection that a first snapshot would serve
     * @return bool Whether an exact worker freeze still holds the remote-backed copy
     */
    private function awaitsReplicaFreeze(string $collection): bool
    {
        $through = $this->uncheckedReplicaFreezeTail($collection);
        if ($through !== null && $this->checkReplicaFreezeReadiness !== null && !isset($this->replicaFreezeChecksQueued[$collection])) {
            $this->replicaFreezeChecksQueued[$collection] = true;
            ($this->checkReplicaFreezeReadiness)($collection, $through);
        }
        return $this->hasReplicaFreezeBlocker($collection)
            || ($through !== null && ($this->replicaFreezeChecked[$collection] ?? 0) < $through);
    }

    /**
     * @param string $collection Address of a previous readiness check
     * @return bool Whether the same exact worker freeze still holds the copy
     */
    private function hasReplicaFreezeBlocker(string $collection): bool
    {
        $loss = $this->replicaFreezeBlockers[$collection] ?? null;
        return $loss !== null && (($this->replicaFreezeCohorts[$loss] ?? null)?->holdsCopy($collection) ?? false);
    }

    /**
     * @param PeerNodeSession $session Exact holder whose ready slot this pass wants to reserve
     * @param string $collectionKey Collection the slot is waiting for
     * @return array<int, RtHolderQuery> Original cues taken atomically from the ready slot
     */
    private function takeHolderQueries(PeerNodeSession $session, string $collectionKey): array
    {
        if ($this->isAwaited($collectionKey)) {
            return [];
        }
        $queries = $this->holderQueries[$collectionKey][$session] ?? [];
        if ($queries !== []) {
            $this->forgetHolderQuery($session, $collectionKey);
        }

        return $queries;
    }

    /**
     * @param PeerNodeSession $session Exact holder no longer owed a query
     * @param string $collectionKey Collection the query was about
     */
    private function forgetHolderQuery(PeerNodeSession $session, string $collectionKey): void
    {
        $queries = $this->holderQueries[$collectionKey] ?? null;
        if ($queries === null) {
            return;
        }
        unset($queries[$session]);
        if (count($queries) === 0) {
            unset($this->holderQueries[$collectionKey]);
        }
    }

    /**
     * @param string $collectionKey RT collection a node is struck out of
     * @param PeerNodeSession $session Generation struck out
     * @param PeerRtSnapshotWait|false $wait Original obligation still present in the slot
     * @return list<string> The collection, when nothing is awaited of it any more
     */
    private function strike(string $collectionKey, PeerNodeSession $session, PeerRtSnapshotWait|false $wait): array
    {
        if (($this->incomplete[$collectionKey][$session] ?? null) !== $wait) {
            return [];
        }
        unset($this->incomplete[$collectionKey][$session]);
        if (count($this->incomplete[$collectionKey]) > 0) {
            return [];
        }
        unset($this->incomplete[$collectionKey]);

        return isset($this->replicated[$collectionKey]) && !$this->isAwaited($collectionKey) ? [$collectionKey] : [];
    }
}
