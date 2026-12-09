<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Random\RandomException;
use Generator;
use SplQueue;
use stdClass;
use Closure;
use Hilos\Constants\TimeConstants;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\ReadyWork;
use Throwable;
use WeakMap;
use WeakReference;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Cluster\Exception\ClusterConfigurationException;
use Hilos\Cluster\Exception\ClusterDisabledException;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeReadyDTO;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Topic\FreezeApplied;
use Hilos\Cluster\Peer\Topic\FreezeBarrierRoster;
use Hilos\Cluster\Peer\Topic\FreezeGeneration;
use Hilos\Cluster\Peer\Topic\FreezeIntent;
use Hilos\Cluster\Peer\Topic\FreezeIntentPosition;
use Hilos\Cluster\Peer\Topic\FreezePayloadRetirement;
use Hilos\Cluster\Peer\Topic\FreezeReleaseEvidence;
use Hilos\Cluster\Peer\Topic\FreezeTarget;
use Hilos\Cluster\Peer\Topic\FreezeWindowSnapshot;
use Hilos\Constants\EnvConstants;
use Hilos\Database\DTO\ReHydrateVerdict;
use Hilos\Mail\Template\ProtectedModeSlaveAlertMailTemplate;
use Hilos\Cluster\Placement\AgentLocationKind;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\ProtectedMode\DTO\ProtectedModeCircleSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeDisableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeEnableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModePassSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeProgressSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\ProtectedMode\DTO\ProtectedModeRefreezeSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeVerifySignalData;
use Hilos\ProtectedMode\Exception\ProtectedModeException;
use Hilos\ProtectedMode\ProtectedModeRefusalCopy;
use Hilos\Runtime\Exception\Actions\RtActionsCollectionNameNullException;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\View\Item\ProtectedModeRuntime;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Utils\Logger;
use Hilos\Utils\Helpers\RandomHelper;

/**
 * Owns this daemon's protected-mode effects and, while elected, the cluster freeze intent.
 * A local roster walk and a numbered DB barrier report only the effects this daemon ran.
 * The peer topic retains the latest target and reports local completion on the exact session.
 */
final class ClusterProtectedMode implements
    ProtectedModeCoordinator,
    ProtectedModeSwitch,
    ProtectedModeLeadership,
    ProtectedModeQuiesceRoster,
    ProtectedModeSyncScheduler
{
    /** Bytes of collision-resistant identity; a generation grants no access and carries no secret. */
    private const int FREEZE_ID_BYTES = 16;

    private const int SYNC_REQUESTS_PER_STEP = 32;

    /** @var string Id of the node this coordinator runs on, for log context */
    private string $selfNodeId;

    /** @var ProtectedModeMesh Outbound peer port for the freeze frames */
    private ProtectedModeMesh $mesh;

    /** @var ProtectedModeExecutor Local-node port that writes the phase and stops or resumes agents */
    private ProtectedModeExecutor $executor;

    /** One issuer for both kinds of cluster entry and every refreeze in this daemon. */
    private readonly FreezeGeneration $generations;

    /** @var bool True while this node holds leadership and owns the freeze orchestration */
    private bool $isLeader = false;

    private ?Closure $changeWake = null;

    /** @var ?ProtectedModeQuiesceData Freeze the leader is driving, or null when the leader is idle */
    private ?ProtectedModeQuiesceData $activeFreeze = null;

    /**
     * @var array<string, true> Selected nodes whose local effect is still outstanding,
     *     including this node during a full freeze until its roster stops ({@see onRosterStopped()})
     */
    private array $pendingNodes = [];

    /** Process-local revision of the pending set visible to diagnostics. */
    private int $pendingNodesRevision = 0;

    /** Published participants of this leader's round, or null outside a round. */
    private ?FreezeBarrierRoster $quiesceRoster = null;

    private ?ProtectedModeRosterAdmissions $lateFullPeers = null;

    /** @var ?Generator<int, void, ?bool, ?FreezeBarrierRoster> Preparation of the next open full publication */
    private ?Generator $rosterExtension = null;

    /** @var bool True once the current barrier closes */
    private bool $active = false;

    /** Exact session to answer for a remote enable. */
    private ?PeerNodeSession $readySession = null;

    /** Answer owned by the exact peer request awaiting this barrier. */
    private ?PeerRequestReply $leaderReadyReply = null;

    /** Term in which the leader accepted the enable that still awaits ready. */
    private ?int $readyTerm = null;

    /** Existing full generation named by the conditional enable awaiting ready. */
    private ?string $readyExpectedFreezeId = null;

    /** Generation for which this daemon holds an accepted photograph. */
    private ?string $directCircleGeneration = null;

    private ?VerifierCircleSnapshot $directCircle = null;

    /** @var ?WeakReference<PeerNodeSession> Authority session that supplied the addressed photograph */
    private ?WeakReference $directCircleSource = null;

    private ?int $directCircleTerm = null;

    /** Generation whose photograph completed the local direct window. */
    private ?string $finishedDirectWindow = null;

    /** @var WeakMap<PeerNodeSession, int> Terms in which the current photograph was sent on each session */
    private WeakMap $directCircleSent;

    /** Generation accepted from this node's own worker, with the photograph in the runtime row. */
    private ?string $localCircleSourceGeneration = null;

    /** Exact authority session that delivered a full photograph whose local write failed. */
    private ?PeerNodeSession $failedCircleSession = null;

    private ?FreezeWindowAuthority $failedCircleAuthority = null;

    /** @var WeakMap<PeerNodeSession, true> Sessions still able to deliver an enable reply */
    private readonly WeakMap $enableReplies;

    private ?ProtectedModeEnableSignalData $pendingEnable = null;

    private ?PeerRequestReply $pendingEnableReply = null;

    private ?PeerNodeSession $requestSession = null;

    private ?int $requestTerm = null;

    private ?string $readyGeneration = null;

    private ?FreezeIntent $leaderIntent = null;

    /** Latest checked decision and explicit releases retained across authority changes. */
    private ?FreezeIntent $knownIntent = null;

    /** Complete open full roster known only by the leader that selected it. */
    private ?FreezeBarrierRoster $ownedOpenFullRoster = null;

    /** Inherited decision awaiting this leader's local effect before publication. */
    private ?FreezeIntent $promotionIntent = null;

    /** Full generation entered under this node's uninterrupted authority. */
    private ?string $locallyLedFullGeneration = null;

    private ?FreezeApplied $localApplied = null;

    /** Last slave window snapshot installed for the local verifying generation. */
    private ?FreezeWindowSnapshot $installedSlaveWindow = null;

    /** Generation removed from RT, awaiting local completion and publication. */
    private ?string $localLiftGeneration = null;

    private ?string $unknownReleaseGeneration = null;

    private ?EventLoop $slaveSyncLoop = null;

    private ?EventLoopTimer $slaveSyncTimer = null;

    private ?ReadyWork $slaveSyncWork = null;

    private int $slaveSyncBindingGeneration = 0;

    private bool $slaveSyncReady = false;

    private bool $slaveSyncContinuation = false;

    private bool $slaveSyncDirty = false;

    /** Only the existing diagnostic queue is serviced after shutdown begins. */
    private bool $slaveSyncDraining = false;

    private ProtectedModeCatchUpPeers $catchUpPeers;

    /** @var iterable<?PeerNodeSession> Original sessions at the latest acquisition of leadership */
    private iterable $initialObservers = [];

    /** @var ?Generator<int, void> Discovery of original routes and inherited participants */
    private ?Generator $observerPreparation = null;

    private ?FreezeBarrierRoster $inheritedObservers = null;

    /** @var SplQueue<Generator<int, void>> Verified replacement evidence for this leadership */
    private SplQueue $replacementProofs;

    /** @var SplQueue<Generator<int, void>> Detached diagnostic state and pending diagnostic mail */
    private SplQueue $diagnosticWork;

    /** @var ?Generator<int, void> Finite cohort for the current outgoing pass */
    private ?Generator $slaveSyncScan = null;

    /** @var array<string, true> Selected peers whose current fact has not confirmed the target */
    private array $scanPending = [];

    private bool $scanPendingChanged = false;

    private float $slaveSyncNow = 0.0;

    private ?float $slaveSyncNextDeadline = null;

    private bool $slaveSyncAdvancing = false;

    private ?FreezeIntent $acceptedIntent = null;

    private ?PeerNodeSession $acceptedSession = null;

    private ?FreezeTarget $workTarget = null;

    /** @var SplQueue<Closure(): void> Window actions waiting for the accepted phase to take effect */
    private SplQueue $pendingWindowActions;

    private ?FreezeWindowAuthority $pendingWindowAuthority = null;

    private ?PeerNodeSession $pendingWindowSession = null;

    /** Identity changes on authority loss, including temporary loss of quorum in the same term. */
    private stdClass $windowAuthorityEpoch;

    /** @var Closure(Generator<int, void>): void Retirement on this coordinator's existing budget */
    private readonly Closure $deferFreezeRelease;

    /** @var ?ProtectedModeCatchUpWork Instance of the latest accepted local application */
    private ?ProtectedModeCatchUpWork $slaveSyncLocalWork = null;

    /** @var ?ProtectedModeCatchUpWork Attempt whose local DB barrier still owes a result */
    private ?ProtectedModeCatchUpWork $localDatabaseWork = null;

    /** @var ?string Generation observed by this coordinator across pending snapshot replacements */
    private ?string $slaveWarningGeneration = null;

    /** Full generation that passed its database boundary and still owes window notifications. */
    private ?string $fullWindowNotificationGeneration = null;

    /** @var bool A real local stop callback is still outstanding */
    private bool $rosterStopping = false;

    /** @var bool A real local resume callback is still outstanding */
    private bool $rosterResuming = false;

    /** @var bool This process has observed completion of the current stop */
    private bool $rosterStopped = false;

    /**
     * @param string $selfNodeId Id of the node this coordinator runs on
     * @param ProtectedModeMesh $mesh Outbound peer port for the freeze frames
     * @param ProtectedModeExecutor $executor Local-node port that writes the phase and stops agents
     * @param ?Closure(bool): void $reportFreshness Publishes this master's RT freshness verdict for its workers
     */
    public function __construct(
        string $selfNodeId,
        ProtectedModeMesh $mesh,
        ProtectedModeExecutor $executor,
        private readonly ?Closure $reportFreshness = null,
    ) {
        $this->selfNodeId = $selfNodeId;
        $this->mesh = $mesh;
        $this->executor = $executor;
        $this->generations = new FreezeGeneration();
        $this->directCircleSent = new WeakMap();
        $this->enableReplies = new WeakMap();
        $this->catchUpPeers = new ProtectedModeCatchUpPeers();
        $this->replacementProofs = new SplQueue();
        $this->diagnosticWork = new SplQueue();
        $this->pendingWindowActions = new SplQueue();
        $this->windowAuthorityEpoch = new stdClass();
        $owner = WeakReference::create($this);
        $this->deferFreezeRelease = static fn (Generator $release) => $owner->get()?->queueDiagnosticRetirement($release);
    }

    /**
     * Takes ownership of new decisions and cues recovery from previously checked evidence.
     * A standing row can identify the operator for an explicit disable.
     *
     * @throws ProtectedModeException When the legacy identity cannot be persisted
     * @throws RtActionsCollectionNameNullException When the collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When the master cannot write the row
     */
    public function onBecameLeader(): void
    {
        if ($this->slaveSyncDraining) {
            return;
        }
        $this->reportFreshness?->__invoke(false);
        $this->isLeader = true;
        $this->retireCatchUpBook();
        $this->clearAcceptedAuthority();
        $this->initialObservers = $this->mesh->freezeObserverCandidates();
        $this->resetLeaderState();
        $this->adoptStandingFreeze();
        $this->noteSlaveSyncChanged();
    }

    /** Cues guarded work after incoming topic state, an assigned position or authority changes. */
    public function onFreezeTopicChanged(): void
    {
        if ($this->reportFreshness !== null && !$this->hasInstalledDecision($this->currentLocalAuthority())) {
            ($this->reportFreshness)(false);
        }
        $held = $this->pendingWindowSession;
        if ($held !== null && ($this->mesh->freezeSession($held->nodeId) !== $held
            || $this->pendingWindowAuthority?->term !== $this->mesh->freezeTerm()
            || $this->pendingWindowAuthority?->matches($this->mesh->freezePicture($held)?->intent) !== true)) {
            $this->retireWindowActions();
        }
        $this->noteSlaveSyncChanged();
    }

    /**
     * Keeps a terminal or replacement fact while it is still fresh on its exact session.
     *
     * @param PeerNodeSession $held Exact source of the accepted snapshot or change
     * @param FreezeApplied $fact Applied fact just accepted into the fresh copy
     * @throws EnvException When current leadership cannot be read
     */
    public function onFreezeAppliedAccepted(PeerNodeSession $held, FreezeApplied $fact): void
    {
        $intent = $this->leaderIntent;
        if ($intent === null || !$this->ownsIntent($intent) || $this->mesh->freezeSession($held->nodeId) !== $held
            || $this->mesh->freezePicture($held)?->applied !== $fact) {
            return;
        }
        $peer = $this->catchUpPeers->peer($held->nodeId);
        if ($peer === null) {
            return;
        }
        if ($fact->phase === StateProtectedModeRuntime::PHASE_INACTIVE) {
            if ($intent->target?->descriptor->freezeId !== $fact->freezeId && $intent->allowsRelease($fact->freezeId)) {
                $peer->settle($fact->freezeId);
            }
            return;
        }
        if (!$this->slaveSyncDraining && $intent->releases->hasReleases() && !$intent->allowsRelease($fact->freezeId)
            && $this->appliedCatchUpTargetMatches($intent->target, $fact)) {
            $proof = $this->walkReplacementProof($peer, $intent->term, $intent->releases, $fact->freezeId, $peer->boundary());
            // Enter the effect-free first yield so revocation before the first visit still runs cleanup.
            $proof->current();
            $this->replacementProofs->enqueue($proof);
        }
    }

    /**
     * @param ProtectedModeCatchUpPeer $peer Original observer in this authority's book
     * @param int $term Authority verified when its target was confirmed
     * @param FreezeReleaseEvidence $releases Explicit releases carried by the accepted decision
     * @param string $successor Generation the peer confirmed occupied
     * @param string $boundary Last admission existing when the fact was accepted
     * @return Generator<int, void> One examination of a still-live original obligation per step
     * @throws EnvException When current leadership cannot be read
     */
    private function walkReplacementProof(
        ProtectedModeCatchUpPeer $peer,
        int $term,
        FreezeReleaseEvidence $releases,
        string $successor,
        string $boundary,
    ): Generator {
        $cursor = '';
        try {
            yield;
            while ($this->holdsFreezeTerm($term) && $this->catchUpPeers->peer($peer->id) === $peer
                && ($generation = $peer->next($cursor)) !== null && strcmp($generation->position, $boundary) <= 0) {
                $cursor = $generation->position;
                if ($generation->id !== $successor && $releases->allowsRelease($generation->id)) {
                    $peer->settle($generation->id);
                }
                yield;
            }
        } finally {
            // The proof pays if it was the last reader. A surviving copy or publication keeps its own registration.
            $defer = $this->deferFreezeRelease;
            if (FreezePayloadRetirement::isOwnerAvailable($defer)) {
                $proofOwner = static fn (Generator $release) => $defer($release);
                FreezePayloadRetirement::bind($releases, $proofOwner, prefer: true);
            }
            unset($releases);
        }
    }

    /**
     * Keeps the evidence of possible application after the publication or exact session moves on.
     *
     * @param PeerNodeSession $held Authenticated recipient when the position was assigned
     * @param ?FreezeIntentPosition $intent Decision identity and generation carried by that position
     */
    public function onFreezeIntentPositioned(PeerNodeSession $held, ?FreezeIntentPosition $intent): void
    {
        if ($intent?->generation !== null && $this->isLeader && $intent->term === $this->leaderIntent?->term
            && $intent->term === $this->mesh->freezeTerm()) {
            $this->catchUpPeers->remember($held->nodeId, $held->identity?->role)->remember($intent->generation, $intent->operation);
        }
        $this->noteSlaveSyncChanged();
    }

    /** @param PeerNodeSession $held Exact recipient whose full photograph acquired a position or was refused */
    public function onFreezeCircleSettled(PeerNodeSession $held): void
    {
        if ($this->readySession === $held) {
            $this->noteSlaveSyncChanged();
        }
    }

    /** @param PeerNodeSession $held Peer admitted on a fresh or resumed session */
    public function onFreezeSessionReady(PeerNodeSession $held): void
    {
        if ($this->slaveSyncDraining) {
            return;
        }
        if ($this->isLeader) {
            $this->catchUpPeers->remember($held->nodeId, $held->identity?->role);
            $roster = $this->quiesceRoster ?? $this->ownedOpenFullRoster;
            $target = $this->quiesceRoster === null ? $this->knownIntent?->target : $this->leaderIntent?->target;
            if ($held->identity?->role === NodeRole::Slave && !$this->active && $roster !== null
                && $target?->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE && !$target->barrierClosed
                && !$roster->contains($held->nodeId) && $this->mesh->workingFreezeSession($held->nodeId) === $held
                && $this->runtimeView()?->freezeId === $target->descriptor->freezeId) {
                $this->lateFullPeers ??= new ProtectedModeRosterAdmissions($target->descriptor->freezeId);
                $this->lateFullPeers->admit($held->nodeId);
            }
        }
        $this->noteSlaveSyncChanged();
    }

    /**
     * @param int $now Explicit time observation for the deterministic state-machine fixture
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     * @throws RtActionsCollectionNameNullException When the protected-mode collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     * @throws EventLoopException When the native deadline or local roster work cannot be scheduled
     */
    public function tickSlaveSync(int $now): void
    {
        if ($this->slaveSyncDraining) {
            $this->advanceDiagnosticWork(self::SYNC_REQUESTS_PER_STEP);
            return;
        }
        if (!$this->isLeader) {
            $this->advanceSlaveSync();
            return;
        }
        $this->advanceSlaveSyncRequests($now);
    }

    /** @param EventLoop $loop Existing master loop; rebinding retains protocol and original due */
    public function attachSlaveSyncEventLoop(EventLoop $loop): void
    {
        if ($this->slaveSyncLoop === $loop) {
            return;
        }
        $this->detachSlaveSyncEventLoop();
        $this->slaveSyncLoop = $loop;
        $this->slaveSyncDraining = false;
        FreezePayloadRetirement::setOwnerAvailable($this->deferFreezeRelease, true);
        $owner = WeakReference::create($this);
        $generation = $this->slaveSyncBindingGeneration;
        $this->slaveSyncWork = $loop->createReadyWork(static function () use ($owner, $generation): void {
            $sync = $owner->get();
            if ($sync !== null && $sync->slaveSyncBindingGeneration === $generation) {
                $sync->slaveSyncContinuation = false;
                $sync->slaveSyncReady = true;
            }
        });
        $this->noteSlaveSyncChanged();
    }

    /**
     * Releases old activations without losing requests, latest target or original deadlines.
     * Nothing is ready without a loop: the next binding notes the change again.
     */
    public function detachSlaveSyncEventLoop(): void
    {
        ++$this->slaveSyncBindingGeneration;
        $this->slaveSyncWork?->close();
        $this->slaveSyncWork = null;
        $this->slaveSyncTimer?->close();
        $this->slaveSyncTimer = null;
        $this->slaveSyncLoop = null;
        $this->slaveSyncReady = false;
        $this->slaveSyncContinuation = false;
    }

    /** Stops catch-up and keeps only the native continuation for accepted diagnostic work. */
    public function prepareSlaveSyncShutdown(): void
    {
        $this->slaveSyncDraining = true;
        $this->reportFreshness?->__invoke(false);
        $this->retireLeaderReady();
        $this->slaveSyncTimer?->close();
        $this->slaveSyncTimer = null;
        if (!$this->hasSlaveSyncDiagnosticWork()) {
            $this->slaveSyncWork?->cancel();
            $this->slaveSyncReady = false;
            $this->slaveSyncContinuation = false;
        } elseif (!$this->slaveSyncContinuation && !$this->slaveSyncAdvancing) {
            $this->slaveSyncReady = true;
            $this->slaveSyncWork?->markReady();
        }
    }

    /**
     * Withdraws the registered receiver even if the displaced coordinator remains alive.
     *
     * @return ?Generator<int, void> Cursor transferring the already accepted queue in order
     */
    public function retireSlaveSync(): ?Generator
    {
        FreezePayloadRetirement::setOwnerAvailable($this->deferFreezeRelease, false);
        $this->slaveSyncDraining = true;
        $this->retireLeaderReady();
        $this->detachSlaveSyncEventLoop();
        if ($this->diagnosticWork->isEmpty()) {
            return null;
        }
        $departing = $this->diagnosticWork;
        $this->diagnosticWork = new SplQueue();
        return self::walkDiagnosticHandoff($departing);
    }

    /** @return bool Whether the native loop still owes work already accepted by this owner */
    public function hasSlaveSyncDiagnosticWork(): bool
    {
        return $this->slaveSyncLoop !== null && !$this->diagnosticWork->isEmpty();
    }

    /**
     * Coalesces actual source, installed-link and internal protocol facts.
     * Unbound - on the way out, after the loop is released - a change only stays dirty: a ready
     * flag nothing can dispatch would keep the master polling until it exits.
     */
    public function noteSlaveSyncChanged(): void
    {
        if ($this->slaveSyncDraining) {
            return;
        }
        $this->slaveSyncDirty = true;
        if ($this->slaveSyncLoop !== null && !$this->slaveSyncContinuation && !$this->slaveSyncAdvancing) {
            $this->slaveSyncReady = true;
            $this->slaveSyncWork?->markReady();
        }
    }

    /** Leaves the next portion behind all owners that already have a ticket. */
    private function continueSlaveSync(): void
    {
        $this->slaveSyncReady = false;
        $this->slaveSyncContinuation = $this->slaveSyncWork !== null;
        $this->slaveSyncWork?->markReady();
    }

    /** @return bool Finite unfinished work, never request/target occupancy by itself */
    public function hasSlaveSyncReadyWork(): bool
    {
        return $this->slaveSyncReady;
    }

    /**
     * Native callbacks only cue this existing guarded peer phase.
     *
     * @param ?float $monotonicNow Process time in seconds, current clock by default
     * @throws EventLoopException When the nearest original deadline cannot be armed
     * @throws EnvException When leadership or timeout configuration is invalid
     * @throws PeerTransportException When a snapshot or acknowledgement is invalid
     * @throws RtActionsCollectionNameNullException When the collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the freeze row
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function dispatchSlaveSyncReady(?float $monotonicNow = null): void
    {
        if (!$this->slaveSyncReady || $this->slaveSyncContinuation || $this->slaveSyncLoop === null || $this->slaveSyncAdvancing) {
            return;
        }
        $this->slaveSyncReady = false;
        $this->slaveSyncWork?->cancel();
        $this->slaveSyncAdvancing = true;
        try {
            if ($this->slaveSyncDraining) {
                $this->advanceDiagnosticWork(self::SYNC_REQUESTS_PER_STEP);
                if (!$this->diagnosticWork->isEmpty()) {
                    $this->continueSlaveSync();
                }
            } elseif ($this->isLeader) {
                $monotonicNow ??= hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
                $this->advanceSlaveSyncRequests($monotonicNow);
            } else {
                $applyTarget = $this->slaveSyncDirty;
                $this->slaveSyncDirty = false;
                $this->advanceFollowerSync($applyTarget);
                if (!$this->slaveSyncContinuation && $this->slaveSyncDirty) {
                    $this->slaveSyncReady = true;
                    $this->slaveSyncWork?->markReady();
                }
            }
        } finally {
            $this->slaveSyncAdvancing = false;
        }
    }

    /** @param Closure(): void $wake Concrete protected source fan-out */
    public function setChangeWake(Closure $wake): void
    {
        $this->changeWake = $wake;
    }

    /** @param Closure(): void $wake Exact departing source binding */
    public function removeChangeWake(Closure $wake): void
    {
        if ($this->changeWake === $wake) {
            $this->changeWake = null;
        }
    }

    /**
     * Names the nodes this leader is still waiting on for the freeze it is driving.
     *
     * The watchdog's one question that the freeze row cannot answer: a round that never closed is
     * only actionable once the operator knows which node to go and look at. A node that leads
     * nothing answers empty, which reads correctly as "nobody is outstanding here".
     *
     * @return list<string> Selected nodes that have not published the required local effect
     */
    public function pendingNodeIds(): array
    {
        if (!$this->isLeader) {
            return [];
        }

        return array_keys($this->pendingNodes);
    }

    /** @return int Revision of the pending set last published by this coordinator */
    public function pendingNodesRevision(): int
    {
        return $this->pendingNodesRevision;
    }

    /**
     * @return ?list<string> Full participant snapshot, or null when this node leads no round
     */
    public function quiesceNodeIds(): ?array
    {
        return $this->quiesceRoster()?->nodeIds;
    }

    /** @return ?FreezeBarrierRoster The locally selected participants for an in-process report */
    public function quiesceRoster(): ?FreezeBarrierRoster
    {
        return $this->isLeader ? $this->quiesceRoster : null;
    }

    /** Revokes the old authority before consensus finishes writing its replacement. */
    public function onLostLeadership(): void
    {
        $this->reportFreshness?->__invoke(false);
        $this->isLeader = false;
        $this->retireLeaderReady();
        $this->retireCatchUpBook();
        $this->slaveSyncTimer?->close();
        $this->slaveSyncTimer = null;
        $this->clearAcceptedAuthority();
        $this->resetLeaderState();
        $this->noteSlaveSyncChanged();
    }

    /** Revokes access to the old book immediately and releases its entries in paid work. */
    private function retireCatchUpBook(): void
    {
        $this->invalidateCatchUpScan();
        if ($this->catchUpPeers->inOrder !== []) {
            $this->queueDiagnosticRetirement($this->catchUpPeers->retire());
            $this->catchUpPeers = new ProtectedModeCatchUpPeers();
        }
        if (!$this->replacementProofs->isEmpty()) {
            $this->queueDiagnosticRetirement(self::retireEntries($this->replacementProofs));
            $this->replacementProofs = new SplQueue();
        }
        $this->initialObservers = [];
        $this->observerPreparation = null;
        $this->inheritedObservers = null;
    }

    /** Discards pending effects and ready observations when the local quorum disappears. */
    public function onFreezeAuthorityLost(): void
    {
        $this->reportFreshness?->__invoke(false);
        $this->clearAcceptedAuthority();
        $this->retireLeaderReady();
        $this->invalidateCatchUpScan();
        $this->noteSlaveSyncChanged();
    }

    /**
     * Entry point on the initiator's own node: routes this node's freeze request to the leader.
     *
     * When this node is itself the leader the request is handled locally through {@see onEnable()};
     * otherwise it needs a working leader session and a current term. Without that route, the
     * initiator receives the known non-delivery (HIL-909).
     *
     * @param ProtectedModeEnableSignalData $data Initiator identity and the operation the freeze protects
     * @param ?int $deadlineAtMs Absolute upper bound supplied by the initiator
     * @param ?PeerRequestReply $reply Exact originating request's response
     * @throws EnvException When the cluster-enabled flag value is invalid
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws PeerTransportException When the cluster descriptor has no barrier generation
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function requestEnable(ProtectedModeEnableSignalData $data, ?int $deadlineAtMs = null, ?PeerRequestReply $reply = null): void
    {
        if ($deadlineAtMs !== null && $deadlineAtMs <= TimeHelper::nowMs()) {
            $reply?->expired();
            return;
        }
        if ($this->slaveSyncDraining) {
            $this->refuseEnable($this->selfNodeId, $data, $reply, DeliveryRefusalReason::NotLeader, ProtectedModeRefusalCopy::NO_LEADER);
            return;
        }
        if ($this->isLeader) {
            $this->onEnable($this->selfNodeId, $data, reply: $reply);
            return;
        }

        $leaderNodeId = $this->mesh->leaderNodeId();
        $held = $leaderNodeId === null ? null : $this->mesh->workingFreezeSession($leaderNodeId);
        $term = $this->mesh->freezeTerm();
        if ($held === null || $term === null) {
            Logger::warning("Protected mode: dropping enable request on '{$this->selfNodeId}' — no leader can take it");
            $this->relayEnableOutcome($data, new PeerRequestOutcome(DeliveryOutcome::NotDelivered), $reply);
            return;
        }

        if ($this->pendingEnable !== null && $this->requestSession !== $held) {
            $this->finishEnableRequest(new PeerRequestOutcome(DeliveryOutcome::Unknown));
        }
        if ($this->readyGeneration !== null) {
            $this->clearRevokedReady($this->requestTerm === $term ? $this->readAuthority($held)?->target : null);
        }
        if (isset($this->enableReplies[$held]) || $this->requestSession === $held) {
            if ($reply !== null || $this->requestTerm !== $term || $this->pendingEnable?->initiatorAgentType !== $data->initiatorAgentType
                || $this->pendingEnable?->initiatorAgentIndex !== $data->initiatorAgentIndex
                || $this->pendingEnable?->freezeAttemptId !== $data->freezeAttemptId) {
                $this->refuseEnable(
                    $this->selfNodeId, $data, $reply, DeliveryRefusalReason::FreezeConflict, ProtectedModeRefusalCopy::ANOTHER_OPERATION,
                );
            }
            return;
        }

        $this->requestSession = $held;
        $this->requestTerm = $term;
        $this->pendingEnable = $data;
        $this->pendingEnableReply = $reply;
        $this->enableReplies[$held] = true;
        $this->mesh->sendEnable($held, $term, $data, fn (PeerRequestOutcome $outcome) => $this->onEnableOutcome($held, $outcome), $deadlineAtMs);
    }

    /**
     * @param ProtectedModeDisableSignalData $data Initiator identity and release condition
     * @param ?int $deadlineAtMs Absolute upper bound supplied by the initiator
     * @param ?PeerRequestReply $reply Exact originating request's response
     * @throws EnvException When the cluster-enabled flag value is invalid
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function requestDisable(ProtectedModeDisableSignalData $data, ?int $deadlineAtMs = null, ?PeerRequestReply $reply = null): void
    {
        if ($deadlineAtMs !== null && $deadlineAtMs <= TimeHelper::nowMs()) {
            $reply?->expired();
            return;
        }
        if (!$data->hasReleaseCondition(clustered: true)) {
            $reply?->refuse(DeliveryRefusalReason::FreezeMismatch);
            return;
        }
        if ($this->slaveSyncDraining) {
            $reply?->notDelivered();
            return;
        }
        $term = $this->mesh->freezeTerm();
        $observedFreezeId = $this->runtimeView()?->freezeId;
        if ($data->expectedFreezeId === null && $observedFreezeId !== null) {
            $data = $data->withExpectedFreezeId($observedFreezeId);
        }
        if ($this->isLeader) {
            $outcome = $this->releaseFreeze($data, $term, deadlineAtMs: $deadlineAtMs);
            $reply?->relay($outcome);
            return;
        }

        $leaderNodeId = $this->mesh->leaderNodeId();
        $held = $leaderNodeId === null ? null : $this->mesh->workingFreezeSession($leaderNodeId);
        if ($held === null || $term === null) {
            Logger::warning("Protected mode: dropping disable request on '{$this->selfNodeId}' — no leader can take it");
            $reply?->notDelivered();
            return;
        }

        $observedTarget = $data->expectedFreezeId === null ? $this->readAuthority($held)?->target : null;
        if ($observedTarget?->descriptor->freezeId !== null) {
            $data = $data->withExpectedFreezeId($observedTarget->descriptor->freezeId);
        }
        $this->mesh->sendDisable($held, $term, $data, static function (PeerRequestOutcome $outcome) use ($reply): void {
            if ($reply !== null) {
                $reply->relay($outcome);
            } elseif ($outcome->outcome !== DeliveryOutcome::Done) {
                Logger::warning('Protected mode: ' . ProtectedModeRefusalCopy::forOutcome($outcome));
            }
        }, $deadlineAtMs);
    }

    /**
     * Entry point on the initiator's own node: routes the request for the verification window.
     *
     * Mirrors {@see requestDisable()} in routing and in authorization; the phase check that makes
     * it fail-closed lives on the leader ({@see onVerify()}), where the freeze being driven is.
     *
     * @param ProtectedModeVerifySignalData $data Identity of the agent asking for the window
     * @throws EnvException When the cluster-enabled flag value is invalid
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function requestVerify(ProtectedModeVerifySignalData $data): void
    {
        if ($this->slaveSyncDraining) {
            return;
        }
        if ($this->isLeader) {
            $this->onVerify($this->selfNodeId, $data->initiatorAgentType, $data->initiatorAgentIndex);
            return;
        }

        $leaderNodeId = $this->mesh->freezeAuthorityId();
        $held = $leaderNodeId === null ? null : $this->mesh->freezeSession($leaderNodeId);
        if ($held === null) {
            Logger::warning("Protected mode: dropping verify request on '{$this->selfNodeId}' — no leader is known");
            return;
        }

        $intent = $this->readAuthority($held);
        $generation = $intent?->target?->descriptor->freezeId;
        $agentType = $data->initiatorAgentType;
        $agentIndex = $data->initiatorAgentIndex;
        if ($generation === null || !$this->maySendVerify($held, $intent->term, $generation, $agentType, $agentIndex)) {
            return;
        }
        $term = $intent->term;
        if ($this->mesh->freezeCirclePosition($held, $term, $generation) === null) {
            $this->offerFullCircle($held, $intent);
        }
        $circle = $this->mesh->freezeCirclePosition($held, $term, $generation);
        $this->mesh->sendVerify($held, $agentType, $agentIndex, $generation,
            fn (): bool => ($circle === null || is_int($circle->position))
                && $this->maySendVerify($held, $term, $generation, $agentType, $agentIndex),
        );
    }

    /**
     * @param PeerNodeSession $held Original authority session
     * @param int $term Term that authorized the request
     * @param string $generation Closed full freeze the operation completed
     * @param string $agentType Initiator agent type
     * @param ?int $agentIndex Initiator index, or null for a singleton
     * @return bool Whether the exact closed active round is still eligible for verify
     * @throws EnvException When current leadership cannot be read
     */
    private function maySendVerify(PeerNodeSession $held, int $term, string $generation, string $agentType, ?int $agentIndex): bool
    {
        $intent = $this->readAuthority($held);
        $view = $this->runtimeView();
        return !$this->slaveSyncDraining && $intent?->term === $term
            && $intent->target?->phase === StateProtectedModeRuntime::PHASE_ACTIVE
            && self::fullCircleMatchesTarget($intent->target, $agentType, $agentIndex, $generation)
            && $view?->phase === StateProtectedModeRuntime::PHASE_ACTIVE
            && $this->localApplied?->phase === StateProtectedModeRuntime::PHASE_ACTIVE
            && $this->fullCircleMatchesRow($view, $agentType, $agentIndex, $generation);
    }

    /**
     * Entry point on the initiator's own node: routes a progress mark to the leader.
     *
     * The mark belongs on the leader's row and nowhere else, because the leader is the only node
     * that runs the watchdog reading it - so unlike the pass, which every node needs in order to
     * admit a verifier that lands on it, this frame is never fanned out to the followers.
     *
     * A mark raised while no leader is known is dropped silently, where its siblings log: this
     * frame repeats for every line the operation prints, and a warning apiece would drown the
     * channel to report a condition the watchdog states better anyway - a freeze that nobody
     * leads is a freeze whose row stops being refreshed, which is precisely what gets reported.
     *
     * @param ProtectedModeProgressSignalData $data Identity of the agent reporting progress
     * @throws EnvException When the cluster-enabled flag value is invalid
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     */
    public function requestProgress(ProtectedModeProgressSignalData $data): void
    {
        if ($this->slaveSyncDraining) {
            return;
        }
        if ($this->isLeader) {
            $this->onProgress($this->selfNodeId, $data->initiatorAgentType, $data->initiatorAgentIndex);
            return;
        }

        $leaderNodeId = $this->mesh->leaderNodeId();
        if ($leaderNodeId === null) {
            return;
        }

        $this->mesh->sendProgress($leaderNodeId, $data->initiatorAgentType, $data->initiatorAgentIndex);
    }

    /**
     * Entry point on the initiator's own node: routes one minted pass to the leader.
     *
     * @param ProtectedModePassSignalData $data Minting agent identity and the hash of the pass
     * @throws EnvException When the cluster-enabled flag value is invalid
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function requestPass(ProtectedModePassSignalData $data): void
    {
        if ($this->slaveSyncDraining) {
            return;
        }
        if ($this->isLeader) {
            $this->onPass($this->selfNodeId, $data->initiatorAgentType, $data->initiatorAgentIndex, $data->passHash);
            return;
        }

        $leaderNodeId = $this->mesh->leaderNodeId();
        if ($leaderNodeId === null) {
            Logger::warning("Protected mode: dropping pass request on '{$this->selfNodeId}' — no leader is known");
            return;
        }

        $this->mesh->sendPass($leaderNodeId, $data->initiatorAgentType, $data->initiatorAgentIndex, $data->passHash);
    }

    /**
     * Records on the 101 master first, then sends the earned admission through the leader.
     *
     * @param string $passHash Hash of the pass accepted at 101
     * @param string $sessionTokenHash Hash of the verifier session
     * @throws EnvException When leader lookup is unavailable
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function requestAdmit(string $passHash, string $sessionTokenHash): void
    {
        if ($this->slaveSyncDraining) {
            return;
        }
        if ($this->isLeader) {
            $this->onAdmit($this->selfNodeId, $passHash, $sessionTokenHash);
            return;
        }

        $this->executor->admitVerifier($sessionTokenHash);
        $leaderNodeId = $this->mesh->leaderNodeId();
        if ($leaderNodeId === null) {
            Logger::warning("Protected mode: the admission of a verifier stays on node '{$this->selfNodeId}' — no leader is known");
            return;
        }

        $this->mesh->sendAdmit($leaderNodeId, $passHash, $sessionTokenHash);
    }

    /**
     * Entry point on the initiator's own node: routes the photographed circle to every node.
     *
     * The photograph is fanned the way a pass is - this node to the leader, the leader to every
     * follower node - and for the reason the pass is: a member's tab connects to whichever node
     * the balancer hands it, and each node decides admission against its own copy of the row. The
     * leader takes the photograph through the same door a frame from another node does
     * ({@see onCircle()}). A follower writes its own row first and then sends, so the node the
     * initiator sits on does not wait on a round trip to recognize a member already attached to it;
     * with no leader known that row is all there is, and the rest of the cluster lets the circle in
     * by code alone.
     *
     * A full photograph belongs to a locally applied generation. Its source may offer the saved
     * photograph again when that generation is confirmed on a new authority session.
     *
     * @param ProtectedModeCircleSignalData $data Initiator identity and the circle photographed for it
     * @throws EnvException When the cluster-enabled flag value is invalid
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws HilosException When the photograph cannot be committed to local runtime
     */
    public function requestCircle(ProtectedModeCircleSignalData $data): void
    {
        if ($this->slaveSyncDraining) {
            return;
        }
        $view = $this->runtimeView();
        if ($data->freezeId !== null && $view?->freezeId !== $data->freezeId) {
            return;
        }
        $snapshot = new VerifierCircleSnapshot($data->namedCount, $data->sessionTokenHashes, $data->freezeId);
        $leaderNodeId = $this->mesh->leaderNodeId();
        if ($view?->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE) {
            FreezePayloadRetirement::bind($snapshot, $this->deferFreezeRelease);
            $intent = $this->currentLocalAuthority();
            if ($this->isLeader && $intent !== null) {
                $this->onCircle(null, $data->initiatorAgentType, $data->initiatorAgentIndex, $snapshot);
                return;
            }
            $held = $leaderNodeId === null ? null : $this->mesh->freezeSession($leaderNodeId);
            $observed = $held === null ? null : $this->readAuthority($held);
            if (!$this->fullCircleMatchesRow($view, $data->initiatorAgentType, $data->initiatorAgentIndex, $data->freezeId)
                || ($observed !== null && !self::fullCircleMatchesTarget(
                    $observed->target, $data->initiatorAgentType, $data->initiatorAgentIndex, $data->freezeId,
                ))
                || $this->mesh->locateAgent($data->initiatorAgentType, $data->initiatorAgentIndex)->kind !== AgentLocationKind::Here) {
                return;
            }
            $this->applyFullCircle($view, $snapshot);
            $this->localCircleSourceGeneration = $data->freezeId;
            if ($held !== null && $intent !== null) {
                $this->offerFullCircle($held, $intent);
            }
            return;
        }

        if ($this->isLeader) {
            $this->onCircle(null, $data->initiatorAgentType, $data->initiatorAgentIndex, $snapshot);
            return;
        }
        if ($view !== null && $view->phase !== StateProtectedModeRuntime::PHASE_INACTIVE) {
            // The generation check above also authorizes the local direct circle. Keep the
            // generation on the forwarded frame so the leader can check it independently.
            $view->actions->admitCircle($view->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW
                && $snapshot->freezeId !== null ? new VerifierCircleSnapshot($snapshot->namedCount, $snapshot->sessionTokenHashes) : $snapshot);
            if ($leaderNodeId === null) {
                Logger::warning("Protected mode: the circle from agent '{$data->initiatorAgentType}'"
                    . " stays on node '{$this->selfNodeId}' — no leader is known");
                return;
            }

            $this->mesh->sendCircle($leaderNodeId, $data->initiatorAgentType, $data->initiatorAgentIndex, $snapshot);
            return;
        }

        if ($leaderNodeId === null) {
            Logger::warning("Protected mode: dropping circle from agent '{$data->initiatorAgentType}'"
                . " — node '{$this->selfNodeId}' holds no freeze and no leader is known");
            return;
        }

        $this->mesh->sendCircle($leaderNodeId, $data->initiatorAgentType, $data->initiatorAgentIndex, $snapshot);
    }

    /**
     * Entry point on the initiator's own node: routes the request to close back out of the window.
     *
     * @param ProtectedModeRefreezeSignalData $data Identity of the agent asking to close back
     * @throws EnvException When the cluster-enabled flag value is invalid
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws PeerTransportException When the cluster descriptor has no barrier generation
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function requestRefreeze(ProtectedModeRefreezeSignalData $data): void
    {
        if ($this->slaveSyncDraining) {
            return;
        }
        if ($this->isLeader) {
            $this->onRefreeze($this->selfNodeId, $data->initiatorAgentType, $data->initiatorAgentIndex);
            return;
        }

        $leaderNodeId = $this->mesh->leaderNodeId();
        if ($leaderNodeId === null) {
            Logger::warning("Protected mode: dropping refreeze request on '{$this->selfNodeId}' — no leader is known");
            return;
        }

        $this->mesh->sendRefreeze($leaderNodeId, $data->initiatorAgentType, $data->initiatorAgentIndex);
    }

    /**
     * @param string $fromNodeId Node id of the initiator that sent the request
     * @param ProtectedModeEnableSignalData $data Initiator identity and the operation the freeze protects
     * @param ?PeerNodeSession $held Exact requesting session for a peer enable
     * @param ?PeerRequestReply $reply Original peer request's answer
     * @throws EnvException When the cluster-enabled flag value is invalid during initiator placement lookup
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws PeerTransportException When the cluster descriptor has no barrier generation
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function onEnable(
        string $fromNodeId, ProtectedModeEnableSignalData $data, ?PeerNodeSession $held = null, ?PeerRequestReply $reply = null,
    ): void {
        if ($this->slaveSyncDraining) {
            $this->refuseEnable($fromNodeId, $data, $reply, DeliveryRefusalReason::NotLeader, ProtectedModeRefusalCopy::NO_LEADER);
            return;
        }
        if (!$this->isLeader || $this->mesh->freezeTerm() === null || $this->mesh->freezeAuthorityId() !== $this->selfNodeId) {
            Logger::warning("Protected mode: dropping enable from '{$fromNodeId}' — node '{$this->selfNodeId}' is not the leader");
            $this->refuseEnable($fromNodeId, $data, $reply, DeliveryRefusalReason::NotLeader, ProtectedModeRefusalCopy::NO_LEADER);
            return;
        }
        // A clustered enable needs an entry node for the row's history.
        if ($data->initiatorNodeId === null) {
            Logger::warning("Protected mode: dropping enable from '{$fromNodeId}' — the request names no initiator node");
            $this->refuseEnable(
                $fromNodeId, $data, $reply, DeliveryRefusalReason::FreezeConflict, ProtectedModeRefusalCopy::ANOTHER_OPERATION,
            );
            return;
        }
        if ($data->expectedFreezeId !== null) {
            $intent = $this->leaderIntent;
            if ($intent === null || !$this->ownsIntent($intent) || !$this->matchesEnableReadyTarget($intent->target, $data)
                || $this->activeFreeze?->freezeId !== $data->expectedFreezeId) {
                $this->refuseEnable(
                    $fromNodeId, $data, $reply, DeliveryRefusalReason::FreezeMismatch, ProtectedModeRefusalCopy::ENABLE_FREEZE_MISMATCH,
                );
                return;
            }
            $this->queueReady($fromNodeId, $held, $reply, $data->expectedFreezeId);
            return;
        }
        if ($this->activeFreeze !== null) {
            $this->answerFreezeAlreadyLed($fromNodeId, $this->activeFreeze, $data, $held, $reply);
            return;
        }
        // Last of the entry checks, and deliberately above every trace of entry: a leader that
        // recorded the freeze before refusing would stay half-frozen forever, dropping each later
        // attempt as already in flight, and a disable cannot clear that - it needs a live initiator.
        if ($this->runtimeView() === null) {
            Logger::error(
                "Protected mode: cannot enter for '{$data->operation}' requested by agent "
                . "'{$data->initiatorAgentType}' — node '{$this->selfNodeId}' holds no protected mode runtime state"
            );
            $this->refuseEnable(
                $fromNodeId, $data, $reply, DeliveryRefusalReason::FreezeUnavailable, ProtectedModeRefusalCopy::NO_RUNTIME_ROW,
            );
            return;
        }
        if ($this->rosterResuming || !$this->phaseIs(StateProtectedModeRuntime::PHASE_INACTIVE)
            || ($this->leaderIntent?->term !== $this->mesh->freezeTerm() && $this->knownIntent?->target !== null)) {
            $this->refuseEnable(
                $fromNodeId, $data, $reply, DeliveryRefusalReason::FreezeConflict, ProtectedModeRefusalCopy::ANOTHER_OPERATION,
            );
            return;
        }

        if (!$this->queueReady($fromNodeId, $held, $reply)) {
            return;
        }
        $this->activeFreeze = new ProtectedModeQuiesceData(
            $data->operation,
            $data->initiatorAgentType,
            $data->initiatorAgentIndex,
            $data->initiatorNodeId,
            $data->initiatorSessionTokenHash,
            freezeAttemptId: $data->freezeAttemptId,
        );
        $this->noteOrchestrationChanged();
        if ($data->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW) {
            $this->enterWindowRound($this->activeFreeze, $data->initiatorAcceptKey);
            return;
        }

        $this->enterRound($this->activeFreeze, $data->initiatorAcceptKey);
    }

    /**
     * @param string $fromNodeId Node of the operator's call
     * @param string $agentType Initiator agent type
     * @param ?int $agentIndex Initiator index
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     * @throws RtActionsCollectionNameNullException When the protected-mode collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     */
    public function onDisable(string $fromNodeId, string $agentType, ?int $agentIndex): void
    {
        $this->releaseFreeze(new ProtectedModeDisableSignalData($agentType, $agentIndex), $this->mesh->freezeTerm());
    }

    /**
     * @param PeerNodeSession $held Exact requesting session
     * @param int $term Authority selected by the requester
     * @param ProtectedModeDisableSignalData $data Initiator identity and release condition
     * @return PeerRequestOutcome Publication outcome
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     * @throws RtActionsCollectionNameNullException When the protected-mode collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     */
    public function onPeerDisable(PeerNodeSession $held, int $term, ProtectedModeDisableSignalData $data): PeerRequestOutcome
    {
        return $this->releaseFreeze($data, $term, $held);
    }

    /**
     * @param ProtectedModeDisableSignalData $data Initiator identity and release condition
     * @param ?int $term Authority selected before dispatch
     * @param ?PeerNodeSession $held Original peer session when the request arrived over the mesh
     * @param ?int $deadlineAtMs Recipient deadline for a local IPC request
     * @return PeerRequestOutcome Publication outcome for this request
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     * @throws RtActionsCollectionNameNullException When the protected-mode collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     */
    private function releaseFreeze(
        ProtectedModeDisableSignalData $data,
        ?int $term,
        ?PeerNodeSession $held = null,
        ?int $deadlineAtMs = null,
    ): PeerRequestOutcome {
        if (!$this->holdsReleaseAuthority($term, $held)) {
            return new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader);
        }
        $local = $this->activeFreeze;
        if (!$this->matchesRelease($data, $local)) {
            return new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::FreezeMismatch);
        }

        if ($deadlineAtMs !== null && $deadlineAtMs <= TimeHelper::nowMs()) {
            return new PeerRequestOutcome(DeliveryOutcome::Expired);
        }
        $this->cancelLeaderReady(DeliveryRefusalReason::FreezeCanceledByDisable);
        if (!$this->holdsReleaseAuthority($term, $held)) {
            return new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader);
        }
        if ($this->activeFreeze !== $local || !$this->matchesRelease($data, $local)) {
            return new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::FreezeMismatch);
        }

        $generation = $local->freezeId;
        $intent = $this->newIntent($term, null)->withRelease($generation, null);
        $known = $this->knownIntent;
        $next = $known?->target?->descriptor;
        // An operator may release a successor already accepted by peers while we still hold its predecessor.
        if ($data->releaseMode === ProtectedModeDisableSignalData::RELEASE_OPERATOR
            && $next?->freezeId !== null && !$intent->allowsRelease($next->freezeId) && $known->allowsRelease($generation)
            && $next->initiatorAgentType === $local->initiatorAgentType && $next->initiatorAgentIndex === $local->initiatorAgentIndex
            && $next->initiatorNodeId === $local->initiatorNodeId) {
            $intent = $intent->withRelease($next->freezeId, null);
        }
        $this->resetLeaderState(notify: false);
        $this->publishIntent($intent);
        try {
            $this->noteOrchestrationChanged();
            $this->applyRelease($intent, null);
        } catch (Throwable $failure) {
            Logger::warning("Protected mode: local application of the published release failed: {$failure->getMessage()}");
        }
        return new PeerRequestOutcome(DeliveryOutcome::Done);
    }

    /**
     * @param ?int $term Original authority term
     * @param ?PeerNodeSession $held Requester's exact session when the call came through a peer
     * @return bool Whether the release may still act under the original authority
     * @throws EnvException When current leadership cannot be read
     */
    private function holdsReleaseAuthority(?int $term, ?PeerNodeSession $held): bool
    {
        return !$this->slaveSyncDraining && $term !== null && $this->holdsFreezeTerm($term)
            && ($held === null || $this->mesh->freezeSession($held->nodeId) === $held);
    }

    /**
     * @param ProtectedModeDisableSignalData $data Initiator identity and all supplied conditions
     * @param ?ProtectedModeQuiesceData $local Generation the leader is driving
     * @return bool Whether this request can release the current generation
     */
    private function matchesRelease(ProtectedModeDisableSignalData $data, ?ProtectedModeQuiesceData $local): bool
    {
        if (!$data->hasReleaseCondition(clustered: true) || $local?->freezeId === null
            || $data->initiatorAgentType !== $local->initiatorAgentType || $data->initiatorAgentIndex !== $local->initiatorAgentIndex
            || ($data->expectedFreezeAttemptId !== null && $data->expectedFreezeAttemptId !== $local->freezeAttemptId)
            || ($data->expectedFreezeId !== null && $data->expectedFreezeId !== $local->freezeId)) {
            return false;
        }
        if ($data->releaseMode === ProtectedModeDisableSignalData::RELEASE_OPERATOR) {
            return true;
        }

        $target = $this->knownIntent?->target?->descriptor;
        return $target !== null && $target->freezeId === $local->freezeId && $target->freezeAttemptId === $local->freezeAttemptId
            && $target->initiatorAgentType === $local->initiatorAgentType && $target->initiatorAgentIndex === $local->initiatorAgentIndex
            && $target->initiatorNodeId === $local->initiatorNodeId;
    }

    /** Records completion of the current physical stop walk and cues the topic duty. */
    public function onRosterStopped(): void
    {
        if ($this->rosterStopping) {
            $this->rosterStopping = false;
            $this->rosterStopped = true;
            $this->noteOrchestrationChanged();
        }
    }

    /** Returns the current physical resume slot and cues the latest usable decision. */
    public function onRosterResumed(): void
    {
        if ($this->rosterResuming) {
            $this->rosterResuming = false;
            $this->rosterStopped = false;
            $this->noteOrchestrationChanged();
        }
    }

    /**
     * @param PeerNodeSession $held Session that owned the numbered request
     * @param PeerRequestOutcome $outcome The exact peer request's terminal result
     * @throws EnvException When current leadership cannot be read
     */
    private function onEnableOutcome(PeerNodeSession $held, PeerRequestOutcome $outcome): void
    {
        unset($this->enableReplies[$held]);
        if ($this->pendingEnable === null || $this->requestSession !== $held) {
            return;
        }
        if ($outcome->outcome !== DeliveryOutcome::Done) {
            $this->finishEnableRequest($outcome);
            return;
        }

        $intent = $this->readAuthority($held);
        $target = $intent?->target;
        if ($intent?->term !== $this->requestTerm || !$outcome->reply instanceof PeerProtectedModeReadyDTO
            || !$this->matchesEnableReadyTarget($target, $this->pendingEnable)
            || $target->descriptor->freezeId !== $outcome->reply->freezeId || $this->circleWriteFailed($held, $intent)) {
            $this->finishEnableRequest(new PeerRequestOutcome(DeliveryOutcome::Unknown));
            return;
        }
        $this->readyGeneration = $outcome->reply->freezeId;
        $this->noteSlaveSyncChanged();
    }

    /**
     * Releases the local wait before handing its result to the initiator.
     *
     * @param PeerRequestOutcome $outcome Enable result after accounting for local application
     */
    private function finishEnableRequest(PeerRequestOutcome $outcome): void
    {
        $request = $this->pendingEnable;
        $reply = $this->pendingEnableReply;
        $this->clearEnableRequest();
        if ($request !== null) {
            $this->relayEnableOutcome($request, $outcome, $reply);
        }
    }

    /**
     * @param ProtectedModeEnableSignalData $request Address of the current initiator
     * @param PeerRequestOutcome $outcome Result ready to hand to the initiator
     * @param ?PeerRequestReply $reply Original local request's response
     */
    private function relayEnableOutcome(ProtectedModeEnableSignalData $request, PeerRequestOutcome $outcome, ?PeerRequestReply $reply): void
    {
        if ($reply !== null) {
            $reply->relay($outcome);
            return;
        }
        if ($outcome->outcome === DeliveryOutcome::Done) {
            $this->executor->notifyInitiatorReady();
            return;
        }
        $this->signalInitiatorRefused($request, ProtectedModeRefusalCopy::forOutcome($outcome, enable: true));
    }

    /**
     * @param string $fromNodeId Node sending the initiator's verification request
     * @param string $agentType Initiator agent type
     * @param ?int $agentIndex Initiator index
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     * @throws RtActionsCollectionNameNullException When the protected-mode collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     */
    public function onVerify(string $fromNodeId, string $agentType, ?int $agentIndex): void
    {
        if (!$this->isLeader || !$this->leadsFreezeFor($fromNodeId, $agentType, $agentIndex, 'verify')
            || !$this->active || !$this->phaseIs(StateProtectedModeRuntime::PHASE_ACTIVE)) {
            return;
        }
        $freeze = $this->activeFreeze;
        $term = $this->mesh->freezeTerm();
        $this->cancelLeaderReady(DeliveryRefusalReason::FreezeCanceledByVerify);
        if ($term === null || !$this->holdsFreezeTerm($term) || $this->activeFreeze !== $freeze) {
            return;
        }
        $this->rosterStopping = false;
        $this->rosterResuming = true;
        $this->fullWindowNotificationGeneration = $freeze->freezeId;
        $this->executor->enterVerifying();
        $this->publishLeaderTarget();
        $mayVerify = $this->windowAdmission(StateProtectedModeRuntime::PHASE_VERIFYING);
        $this->mesh->broadcastVerify($freeze->initiatorAgentType, $freeze->initiatorAgentIndex, $freeze->freezeId,
            fn (): bool => $this->leaderIntent?->term === $term && $this->leaderIntent->target?->descriptor == $freeze && $mayVerify(),
        );
        $this->noteOrchestrationChanged();
    }

    /**
     * Stamps this leader's freeze row with a progress mark the initiator's node reported.
     *
     * The freeze survives a leader change with its clock, not with its history: whoever leads
     * reads the row it already carries, so a mark landing here is what keeps that row from
     * looking silent while the operation behind it is fine.
     *
     * Authorized exactly as {@see onDisable()} authorizes the release: only the agent that asked
     * for the freeze may say anything about it, regardless of its current node. A
     * mark for a freeze this node is not leading is dropped without a log, because it is the
     * ordinary tail of an operation whose last marks outlived its freeze, and this frame arrives
     * once per line of the operation's output. A mark from a node that does NOT own a freeze that
     * IS being led is logged: that one is a stranger refreshing somebody else's row, and it could
     * keep a hung operation looking alive indefinitely.
     *
     * @param string $fromNodeId Node id the frame came from
     * @param string $agentType Initiator agent type
     * @param ?int $agentIndex Initiator index, or null for a singleton
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws EnvException When current leadership cannot be read
     */
    public function onProgress(string $fromNodeId, string $agentType, ?int $agentIndex): void
    {
        if (!$this->isLeader || $this->activeFreeze === null) {
            return;
        }
        if (!$this->leadsFreezeFor($fromNodeId, $agentType, $agentIndex, 'progress')) {
            return;
        }

        $this->runtimeView()?->actions->markProgress();
    }

    /**
     * @param string $fromNodeId Node id the frame came from
     * @param string $agentType Initiator agent type
     * @param ?int $agentIndex Initiator index, or null for a singleton
     * @param string $passHash SHA-256 of the minted pass
     * @throws EnvException When the cluster-enabled flag value is invalid during leader lookup
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function onPass(string $fromNodeId, string $agentType, ?int $agentIndex, string $passHash): void
    {
        if ($this->slaveSyncDraining) {
            return;
        }
        $held = $this->mesh->freezeSession($fromNodeId);
        $intent = $held === null ? null : $this->readAuthority($held);
        if ($intent?->target?->phase === StateProtectedModeRuntime::PHASE_VERIFYING) {
            $this->applyWindowAction($held, $intent, fn () => $this->issuePassAndAnnounceFirst($passHash));
            return;
        }

        if (!$this->leadsFreezeFor($fromNodeId, $agentType, $agentIndex, 'pass')) {
            return;
        }
        if (!$this->phaseIs(StateProtectedModeRuntime::PHASE_VERIFYING)) {
            Logger::warning("Protected mode: dropping pass from '{$fromNodeId}' — the mode is not verifying");
            return;
        }

        $isCurrent = $this->windowAdmission(StateProtectedModeRuntime::PHASE_VERIFYING);
        $this->issuePassAndAnnounceFirst($passHash);
        $this->mesh->broadcastPass($agentType, $agentIndex, $passHash, $isCurrent);
        $this->publishLeaderTarget();
    }

    /**
     * Admits only a pass minted in the current verification window, then forwards the verdict.
     *
     * @param string $fromNodeId Node id that sent the admission
     * @param string $passHash Hash of the presented pass
     * @param string $sessionTokenHash Hash of the verifier session
     * @throws EnvException When leader lookup is unavailable
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function onAdmit(string $fromNodeId, string $passHash, string $sessionTokenHash): void
    {
        if ($this->slaveSyncDraining) {
            return;
        }
        $held = $this->mesh->freezeSession($fromNodeId);
        $intent = $held === null ? null : $this->readAuthority($held);
        if ($intent?->target?->phase === StateProtectedModeRuntime::PHASE_VERIFYING) {
            $this->applyWindowAction($held, $intent, function () use ($passHash, $sessionTokenHash): void {
                if ($this->passStandsOnRow($passHash)) {
                    $this->executor->admitVerifier($sessionTokenHash);
                }
            });
            return;
        }

        if (!$this->isLeader || $this->activeFreeze === null || $this->mesh->freezeTerm() === null
            || $this->mesh->freezeAuthorityId() !== $this->selfNodeId) {
            Logger::warning("Protected mode: dropping admission from '{$fromNodeId}' — no freeze is being led here");
            return;
        }
        if (!$this->phaseIs(StateProtectedModeRuntime::PHASE_VERIFYING)) {
            Logger::warning("Protected mode: dropping admission from '{$fromNodeId}' — the mode is not verifying");
            return;
        }
        if (!$this->passStandsOnRow($passHash)) {
            Logger::warning("Protected mode: dropping admission from '{$fromNodeId}' — its code was not minted in this window");
            return;
        }

        $isCurrent = $this->windowAdmission(StateProtectedModeRuntime::PHASE_VERIFYING);
        $this->executor->admitVerifier($sessionTokenHash);
        $this->mesh->broadcastAdmit($passHash, $sessionTokenHash, $isCurrent);
        $this->publishLeaderTarget();
    }

    /**
     * @param string $passHash Hash of the pass to find on this master's row
     * @return bool Whether this window minted that pass
     */
    private function passStandsOnRow(string $passHash): bool
    {
        foreach ($this->runtimeView()?->passHashes ?? [] as $minted) {
            if (hash_equals($minted, $passHash)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Records the photographed circle on this node's row, and on the leader fans it to every node.
     *
     * A follower applies the photograph for the locally installed closed target. The leader
     * authorizes it against the current initiator. A direct window accepts its first photograph,
     * including an empty one, and finishes the open window's browser delivery.
     *
     * @param ?PeerNodeSession $held Exact peer source, or null for this node's worker
     * @param string $agentType Initiator agent type
     * @param ?int $agentIndex Initiator index, or null for a singleton
     * @param VerifierCircleSnapshot $snapshot The circle as the initiator's node photographed it
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws EnvException When the cluster-enabled flag value is invalid during leader lookup
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws HilosException When the photograph cannot be committed to local runtime
     */
    public function onCircle(?PeerNodeSession $held, string $agentType, ?int $agentIndex, VerifierCircleSnapshot $snapshot): void
    {
        if ($this->slaveSyncDraining) {
            return;
        }
        $intent = $held === null ? null : $this->readAuthority($held);
        $target = $intent?->target;
        if ($target?->barrierClosed && ($snapshot->freezeId === null || $snapshot->freezeId === $target->descriptor->freezeId)
            && $target->descriptor->initiatorAgentType === $agentType
            && $target->descriptor->initiatorAgentIndex === $agentIndex) {
            if ($target->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW) {
                if ($snapshot->freezeId !== null) {
                    $snapshot = new VerifierCircleSnapshot($snapshot->namedCount, $snapshot->sessionTokenHashes);
                }
                $this->rememberDirectCircle($target->descriptor->freezeId, $snapshot);
                if ($this->directCircle == $snapshot) {
                    $this->directCircleSource = WeakReference::create($held);
                    $this->directCircleTerm = $intent->term;
                    $this->noteSlaveSyncChanged();
                    $this->finishDirectWindow($intent, $held);
                }
            } elseif (self::fullCircleMatchesTarget($target, $agentType, $agentIndex, $snapshot->freezeId)) {
                FreezePayloadRetirement::bind($snapshot, $this->deferFreezeRelease);
                $term = $intent->term;
                $this->applyWindowAction($held, $intent, function () use ($held, $term, $agentType, $agentIndex, $snapshot): void {
                    $view = $this->runtimeView();
                    if (!$this->fullCircleMatchesRow($view, $agentType, $agentIndex, $snapshot->freezeId)) {
                        return;
                    }
                    try {
                        $this->applyFullCircle($view, $snapshot);
                    } catch (Throwable $failure) {
                        if (!$view->circlePhotographed) {
                            $this->recordCircleWriteFailure($held, $term, $snapshot->freezeId);
                        }
                        throw $failure;
                    }
                    if ($view->circlePhotographed && $this->circleWriteFailed($held, $this->readAuthority($held))) {
                        $this->clearCircleWriteFailure();
                    }
                });
            }
            return;
        }

        if (!$this->leadsFreezeFor($held?->nodeId ?? $this->selfNodeId, $agentType, $agentIndex, 'circle')) {
            return;
        }

        $view = $this->runtimeView();
        if ($snapshot->freezeId !== null && $view?->freezeId !== $snapshot->freezeId) {
            return;
        }
        $intent = $this->leaderIntent;
        if ($view?->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW) {
            if ($snapshot->freezeId !== null) {
                $snapshot = new VerifierCircleSnapshot($snapshot->namedCount, $snapshot->sessionTokenHashes);
            }
            if (!$intent?->target?->barrierClosed || !$this->ownsIntent($intent)
                || $intent->target->descriptor->freezeId !== $view->freezeId || $this->finishedDirectWindow === $view->freezeId
                || ($this->directCircleGeneration === $view->freezeId && $this->directCircle != $snapshot)) {
                return;
            }
            $this->rememberDirectCircle($view->freezeId, $snapshot);
            $this->noteSlaveSyncChanged();
            $this->finishDirectWindow($intent, null);
            return;
        }

        if (!self::fullCircleMatchesTarget($intent?->target, $agentType, $agentIndex, $snapshot->freezeId)
            || !$this->fullCircleMatchesRow($view, $agentType, $agentIndex, $snapshot->freezeId)) {
            return;
        }
        $location = $this->mesh->locateAgent($agentType, $agentIndex);
        $atSource = $held === null ? $location->kind === AgentLocationKind::Here
            : $location->kind === AgentLocationKind::Node && $location->nodeId === $held->nodeId
                && $this->mesh->freezeSession($held->nodeId) === $held;
        if (!$atSource || !$this->ownsIntent($intent)) {
            return;
        }
        FreezePayloadRetirement::bind($snapshot, $this->deferFreezeRelease);
        if ($view->circlePhotographed) {
            if ($held === null) {
                $this->localCircleSourceGeneration = $snapshot->freezeId;
            }
            return;
        }
        $this->applyFullCircle($view, $snapshot);
        if ($held === null) {
            $this->localCircleSourceGeneration = $snapshot->freezeId;
        }
        $this->broadcastFullCircle($intent, $view);
        $this->publishLeaderTarget();
    }

    /**
     * @param PeerNodeSession $held Authority that supplied the numbered photograph
     * @param int $term Authority term when the photograph was received
     * @param string $generation Round whose local write failed
     * @throws EnvException When current leadership cannot be read
     */
    private function recordCircleWriteFailure(PeerNodeSession $held, int $term, string $generation): void
    {
        $intent = $this->readAuthority($held);
        $window = FreezeWindowAuthority::fromIntent($intent);
        if ($window?->term !== $term || $window->generation !== $generation) {
            return;
        }
        $this->failedCircleSession = $held;
        $this->failedCircleAuthority = $window;
        if ($this->requestSession === $held && $this->requestTerm === $window->term && $this->pendingEnable !== null
            && ($this->readyGeneration === $generation || $this->matchesEnableReadyTarget($intent->target, $this->pendingEnable))) {
            $this->finishEnableRequest(new PeerRequestOutcome(DeliveryOutcome::Unknown));
        }
    }

    /**
     * @param ?PeerNodeSession $held Authority that supplied the numbered photograph
     * @param ?FreezeIntent $intent Current authority decision
     * @return bool Whether that authority's full photograph failed its local write
     */
    private function circleWriteFailed(?PeerNodeSession $held, ?FreezeIntent $intent): bool
    {
        return $this->failedCircleSession === $held && $this->failedCircleAuthority?->matches($intent) === true;
    }

    /** Releases the failed write when the photograph succeeds or its authority leaves. */
    private function clearCircleWriteFailure(): void
    {
        $this->failedCircleSession = null;
        $this->failedCircleAuthority = null;
    }

    /**
     * @param ?FreezeTarget $target Decision whose closed full round authorizes the photograph
     * @param string $agentType Photographer's agent type
     * @param ?int $agentIndex Photographer's agent index
     * @param ?string $generation Generation carried by the photograph
     * @return bool Whether the decision authorizes this exact photograph
     */
    private static function fullCircleMatchesTarget(?FreezeTarget $target, string $agentType, ?int $agentIndex, ?string $generation): bool
    {
        return $generation !== null && $target?->barrierClosed === true
            && $target->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE
            && in_array($target->phase, [StateProtectedModeRuntime::PHASE_ACTIVE, StateProtectedModeRuntime::PHASE_VERIFYING], true)
            && $target->descriptor->freezeId === $generation && $target->descriptor->initiatorAgentType === $agentType
            && $target->descriptor->initiatorAgentIndex === $agentIndex;
    }

    /**
     * @param ?ProtectedModeRuntime $view Row holding the locally applied freeze
     * @param string $agentType Photographer's agent type
     * @param ?int $agentIndex Photographer's agent index
     * @param ?string $generation Generation carried by the photograph
     * @return bool Whether the exact full round earned local application
     */
    private function fullCircleMatchesRow(?ProtectedModeRuntime $view, string $agentType, ?int $agentIndex, ?string $generation): bool
    {
        return $generation !== null && $view?->freezeId === $generation && $view->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE
            && $view->initiatorAgentType === $agentType && $view->initiatorAgentIndex === $agentIndex
            && in_array($view->phase, [StateProtectedModeRuntime::PHASE_ACTIVE, StateProtectedModeRuntime::PHASE_VERIFYING], true)
            && $this->localApplied?->freezeId === $generation
            && ($this->localApplied->barrierReady || $this->localApplied->phase === StateProtectedModeRuntime::PHASE_VERIFYING);
    }

    /**
     * @param ProtectedModeRuntime $view Installed full generation
     * @param VerifierCircleSnapshot $snapshot Exact photograph authorized for that generation
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws HilosException When the photograph cannot be committed to local runtime
     */
    private function applyFullCircle(ProtectedModeRuntime $view, VerifierCircleSnapshot $snapshot): void
    {
        if ($view->circlePhotographed) {
            return;
        }
        $view->actions->admitCircle($snapshot);
        if ($view->phase === StateProtectedModeRuntime::PHASE_VERIFYING && $view->circlePhotographed && !$this->rosterResuming
            && $this->fullWindowNotificationGeneration === null) {
            $this->executor->announceVerifierCircle($snapshot->freezeId);
        }
    }

    /**
     * @param PeerNodeSession $held Authority for the local round just installed
     * @param FreezeIntent $intent Decision that applies on that session
     * @throws EnvException When current authority or placement cannot be read
     */
    private function offerFullCircle(PeerNodeSession $held, FreezeIntent $intent): void
    {
        $freeze = $intent->target?->descriptor;
        $window = FreezeWindowAuthority::fromIntent($intent);
        $view = $this->runtimeView();
        if ($window === null || $this->localCircleSourceGeneration !== $window->generation
            || $view?->circlePhotographed !== true || !$this->windowEffectIsInstalled($intent)
            || !self::fullCircleMatchesTarget($intent->target, $freeze->initiatorAgentType, $freeze->initiatorAgentIndex, $freeze->freezeId)
            || $this->mesh->workingFreezeSession($held->nodeId) !== $held) {
            return;
        }
        $previous = $this->mesh->freezeCirclePosition($held, $window->term, $window->generation);
        if ($previous !== null && $previous->position !== false) {
            return;
        }
        $owner = WeakReference::create($this);
        $epoch = $this->windowAuthorityEpoch;
        $isCurrent = static function () use ($owner, $held, $window, $freeze, $epoch): bool {
            $mode = $owner->get();
            if ($mode === null || $mode->slaveSyncDraining || $mode->windowAuthorityEpoch !== $epoch
                || $mode->localCircleSourceGeneration !== $window->generation
                || !$mode->fullCircleMatchesRow(
                    $mode->runtimeView(), $freeze->initiatorAgentType, $freeze->initiatorAgentIndex, $window->generation,
                )
                || $mode->mesh->locateAgent($freeze->initiatorAgentType, $freeze->initiatorAgentIndex)->kind !== AgentLocationKind::Here) {
                return false;
            }
            $current = $mode->readAuthority($held);
            return $window->matches($current) && self::fullCircleMatchesTarget(
                $current->target, $freeze->initiatorAgentType, $freeze->initiatorAgentIndex, $window->generation,
            );
        };
        if (!$isCurrent()) {
            return;
        }
        $this->mesh->sendCircleToSession(
            $held,
            $freeze,
            new VerifierCircleSnapshot($view->circleNamedCount, $view->circleSessionTokenHashes, $window->generation),
            $isCurrent,
        );
    }

    /**
     * @param FreezeIntent $intent Closed full target on this leader
     * @param ProtectedModeRuntime $view Row holding the accepted photograph
     * @throws EnvException When current leadership cannot be read
     * @throws PeerTransportException When the photograph cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function broadcastFullCircle(FreezeIntent $intent, ProtectedModeRuntime $view): void
    {
        $window = FreezeWindowAuthority::fromIntent($intent);
        $freeze = $intent->target?->descriptor;
        if ($window === null || !$view->circlePhotographed || !$this->ownsIntent($intent)
            || !self::fullCircleMatchesTarget($intent->target, $freeze->initiatorAgentType, $freeze->initiatorAgentIndex, $view->freezeId)) {
            return;
        }
        $this->mesh->broadcastCircle(
            $freeze->initiatorAgentType,
            $freeze->initiatorAgentIndex,
            new VerifierCircleSnapshot($view->circleNamedCount, $view->circleSessionTokenHashes, $window->generation),
            $this->windowAdmission(),
        );
    }

    /**
     * Closes the cluster back from the verification window, on the leader.
     *
     * The frame travels one way only, from the initiator's node to the leader. The close is the same
     * quiesce round as an entry (HIL-1128): this node and every follower stop their rosters again,
     * and active is written only once all of them have reported. It owes the initiator no ready -
     * the close is answered by the row reaching active. A follower no longer applies a refreeze from
     * its own leader, because none is sent; the frame falls to {@see leadsFreezeFor()} and is dropped.
     * The accept key and the session hash come off the leader's row, so the next window lets the
     * same operator in.
     *
     * @param string $fromNodeId Node id the frame came from
     * @param string $agentType Initiator agent type
     * @param ?int $agentIndex Initiator index, or null for a singleton
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws PeerTransportException When the cluster descriptor has no barrier generation
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     */
    public function onRefreeze(string $fromNodeId, string $agentType, ?int $agentIndex): void
    {
        if (!$this->leadsFreezeFor($fromNodeId, $agentType, $agentIndex, 'refreeze')) {
            return;
        }
        if (!$this->phaseIs(StateProtectedModeRuntime::PHASE_VERIFYING)) {
            Logger::warning("Protected mode: dropping refreeze from '{$fromNodeId}' — the mode is not verifying");
            return;
        }
        if ($this->runtimeView()?->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW) {
            Logger::warning("Protected mode: dropping refreeze from '{$fromNodeId}' — a direct verification window cannot be frozen");
            return;
        }

        $view = $this->runtimeView();
        $freeze = $this->activeFreeze;
        if ($view === null || $freeze === null) {
            return;
        }

        $term = $this->mesh->freezeTerm();
        $this->cancelLeaderReady(DeliveryRefusalReason::FreezeCanceledByRefreeze);
        if ($term === null || !$this->holdsFreezeTerm($term) || $this->activeFreeze !== $freeze) {
            return;
        }
        $this->activeFreeze = $freeze->withInitiatorSessionTokenHash($view->initiatorSessionTokenHash)->withFreezeAttemptId(null);
        $this->noteOrchestrationChanged();
        $this->enterRound($this->activeFreeze, $view->initiatorAcceptKey);
    }

    /**
     * Opens the direct window locally and waits only for follower nodes, without a roster walk.
     *
     * @param ProtectedModeQuiesceData $freeze Window this round is entering
     * @param ?string $initiatorAcceptKey Initiating connection, or null for a remote initiator
     * @throws EnvException When the cluster-enabled flag value is invalid during initiator placement lookup
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws PeerTransportException When the cluster descriptor has no barrier generation
     */
    private function enterWindowRound(ProtectedModeQuiesceData $freeze, ?string $initiatorAcceptKey): void
    {
        $this->pendingNodes = array_fill_keys($this->mesh->followerNodeIds(), true);
        ++$this->pendingNodesRevision;
        $this->noteOrchestrationChanged();
        $this->quiesceRoster = FreezeBarrierRoster::fromNodes(array_map(strval(...), array_keys($this->pendingNodes)));
        $this->retireRosterAdmissions();
        foreach ($this->quiesceRoster->participants() as $nodeId) {
            if ($nodeId !== $this->selfNodeId) {
                $this->catchUpPeers->remember($nodeId, $this->mesh->freezeSession($nodeId)?->identity?->role);
            }
        }
        $this->initialObservers = [];
        $this->active = false;

        $freeze = $freeze->withFreezeId($this->generations->nextId());
        $this->activeFreeze = $freeze;
        $this->noteOrchestrationChanged();
        $this->executor->enterVerificationWindow($freeze, $initiatorAcceptKey);
        $this->publishLeaderTarget();
        $intent = $this->leaderIntent;
        if ($intent?->target?->descriptor === $freeze && $this->ownsIntent($intent)) {
            $this->publishApplied($freeze->freezeId, StateProtectedModeRuntime::PHASE_VERIFYING, true);
        }
    }

    /**
     * Starts a quiesce round for the freeze already held: this node plus every follower.
     *
     * Shared by the first entry, a repeat enable from the verification window (HIL-1057) and the
     * close back from it (HIL-1128). The leader waits for itself as it waits for any follower:
     * its own roster stops over several master passes, and a follower with a shorter one reports
     * back before it has. Counted only among the followers, that report would activate a freeze
     * the leader's own node was still serving clients under (HIL-1012).
     *
     * @param ProtectedModeQuiesceData $freeze Freeze this round is entering
     * @param ?string $initiatorAcceptKey Accept key of the initiator connection when the leader
     *                                    freezes itself; null when the initiator sits on another node
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws PeerTransportException When the cluster descriptor has no barrier generation
     */
    private function enterRound(
        ProtectedModeQuiesceData $freeze,
        ?string $initiatorAcceptKey,
    ): void {
        $this->pendingNodes = array_fill_keys([...$this->mesh->followerNodeIds(), $this->selfNodeId], true);
        ++$this->pendingNodesRevision;
        $this->noteOrchestrationChanged();
        $this->quiesceRoster = FreezeBarrierRoster::fromNodes(array_map(strval(...), array_keys($this->pendingNodes)));
        $this->retireRosterAdmissions();
        foreach ($this->quiesceRoster->participants() as $nodeId) {
            if ($nodeId !== $this->selfNodeId) {
                $this->catchUpPeers->remember($nodeId, $this->mesh->freezeSession($nodeId)?->identity?->role);
            }
        }
        $this->initialObservers = [];
        $this->active = false;

        // Every new destructive round has its own identity, even when the window stayed closed.
        $previousGeneration = $freeze->freezeId;
        $freeze = $freeze->withFreezeId($this->generations->nextId());
        $this->activeFreeze = $freeze;
        $this->locallyLedFullGeneration = $freeze->freezeId;
        $this->noteOrchestrationChanged();
        $this->rosterStopping = true;
        $this->noteOrchestrationChanged();
        $this->rosterResuming = false;
        $this->noteOrchestrationChanged();
        $this->rosterStopped = false;
        $this->noteOrchestrationChanged();
        $this->fullWindowNotificationGeneration = null;
        $this->noteOrchestrationChanged();
        $this->executor->enterActivating($freeze, $initiatorAcceptKey);
        $this->publishLeaderTarget($previousGeneration);
        if ($this->rosterStopped && $this->leaderIntent !== null && $this->ownsIntent($this->leaderIntent)) {
            $this->publishApplied($freeze->freezeId, StateProtectedModeRuntime::PHASE_ACTIVATING, true);
        } else {
            $this->publishApplied(null, StateProtectedModeRuntime::PHASE_ACTIVATING, false);
        }
    }

    /**
     * Answers an enable raised against the freeze this leader is already driving.
     *
     * The leader half of {@see StandaloneProtectedMode::answerFreezeAlreadyHeld()}, and it exists
     * for the same operator: closing the verification window leaves the whole cluster frozen on
     * active so another attempt can run, and that attempt's enable would otherwise be refused as a
     * freeze in flight, leaving its initiator waiting for a ready nobody was going to send. The
     * quiesce round is not replayed for a freeze that already stands on active - the followers
     * are still frozen, and re-ordering it would re-roll the stopped-agent roster each of them
     * resumes against - so what the initiator gets is the ready the settled freeze already earns it.
     * Active means every node has stopped, after a close as after an entry: the close back runs the
     * same round and the leader writes active only at its end (HIL-1128).
     *
     * An enable that arrives while the verification window is open is an entry again (HIL-1057):
     * the quiesce round runs once more, and ready comes from the closed barrier once
     * this node and every follower have reported. Any other asker is refused
     * with a stated reason ({@see ProtectedModeRefusalCopy}) instead of being left to its timeout.
     *
     * Authorized by agent type and index alone. The initiator is a singleton cluster-wide,
     * enforced by topology validation, so the identity still names one actor after it moves.
     * A repeat entry from the verification window runs another quiesce round, letting the
     * operator keep the system closed while checking the restored data.
     *
     * @param string $fromNodeId Node id of the initiator that sent the request
     * @param ProtectedModeQuiesceData $freeze Freeze this leader is driving
     * @param ProtectedModeEnableSignalData $data Initiator identity and the operation the enable names
     * @param ?PeerNodeSession $held Exact requesting session for a peer enable
     * @param ?PeerRequestReply $reply Original peer request's answer
     * @throws EnvException When the cluster-enabled flag value is invalid
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws EventLoopException When local work cannot be scheduled
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function answerFreezeAlreadyLed(
        string $fromNodeId,
        ProtectedModeQuiesceData $freeze,
        ProtectedModeEnableSignalData $data,
        ?PeerNodeSession $held,
        ?PeerRequestReply $reply,
    ): void {
        if (!$this->active) {
            Logger::warning("Protected mode: dropping enable from '{$fromNodeId}'"
                . " — a '{$freeze->operation}' freeze is already in flight");
            $this->refuseEnable(
                $fromNodeId, $data, $reply, DeliveryRefusalReason::FreezeConflict, ProtectedModeRefusalCopy::ANOTHER_OPERATION,
            );
            return;
        }

        if (
            $data->initiatorAgentType !== $freeze->initiatorAgentType
            || $data->initiatorAgentIndex !== $freeze->initiatorAgentIndex
        ) {
            Logger::warning("Protected mode: dropping enable from '{$fromNodeId}'"
                . " — a '{$freeze->operation}' freeze is already in flight");
            $this->refuseEnable(
                $fromNodeId, $data, $reply, DeliveryRefusalReason::FreezeConflict, ProtectedModeRefusalCopy::FOREIGN_FREEZE,
            );
            return;
        }

        if ($this->runtimeView()?->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW) {
            if (
                $data->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW
                && $data->operation === $freeze->operation
                && ($data->freezeAttemptId === null || $data->freezeAttemptId === $freeze->freezeAttemptId)
            ) {
                $this->queueReady($fromNodeId, $held, $reply);
            } else {
                $this->refuseEnable(
                    $fromNodeId, $data, $reply, DeliveryRefusalReason::FreezeConflict, ProtectedModeRefusalCopy::ANOTHER_OPERATION,
                );
            }
            return;
        }
        if ($data->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW) {
            $this->refuseEnable(
                $fromNodeId, $data, $reply, DeliveryRefusalReason::FreezeConflict, ProtectedModeRefusalCopy::ANOTHER_OPERATION,
            );
            return;
        }

        if ($this->phaseIs(StateProtectedModeRuntime::PHASE_ACTIVE)
            && ($data->freezeAttemptId === null || $data->freezeAttemptId === $freeze->freezeAttemptId)) {
            $this->queueReady($fromNodeId, $held, $reply);
            return;
        }

        if ($this->phaseIs(StateProtectedModeRuntime::PHASE_VERIFYING)) {
            if (!$this->queueReady($fromNodeId, $held, $reply)) {
                return;
            }
            $this->activeFreeze = $freeze->withInitiatorSessionTokenHash($data->initiatorSessionTokenHash)
                ->withFreezeAttemptId($data->freezeAttemptId);
            $this->noteOrchestrationChanged();
            $this->enterRound($this->activeFreeze, $data->initiatorAcceptKey);
            return;
        }

        Logger::warning("Protected mode: dropping enable from '{$fromNodeId}'"
            . " — a '{$freeze->operation}' freeze is already in flight");
        $this->refuseEnable(
            $fromNodeId, $data, $reply, DeliveryRefusalReason::FreezeConflict, ProtectedModeRefusalCopy::ANOTHER_OPERATION,
        );
    }

    /**
     * @param string $fromNodeId Node that asked to enter protected mode
     * @param ProtectedModeEnableSignalData $data Rejected enable
     * @param ?PeerRequestReply $reply Answer for a peer caller
     * @param DeliveryRefusalReason $reason Framework refusal for the peer request
     * @param string $copy Message for a local caller on the legacy IPC
     */
    private function refuseEnable(
        string $fromNodeId, ProtectedModeEnableSignalData $data, ?PeerRequestReply $reply, DeliveryRefusalReason $reason, string $copy,
    ): void {
        if ($reply !== null) {
            $reply->refuse($reason);
        } elseif ($fromNodeId === $this->selfNodeId) {
            $this->signalInitiatorRefused($data, $copy);
        }
    }

    /**
     * @param ProtectedModeEnableSignalData $data Original enable data
     * @param string $reason Operator-facing reason sent over the current local IPC
     */
    private function signalInitiatorRefused(ProtectedModeEnableSignalData $data, string $reason): void
    {
        Hilos::$cluster?->protectedModeInitiatorRelay()?->deliverProtectedModeRefused(
            $data->initiatorAgentType,
            $data->initiatorAgentIndex === null ? null : (string)$data->initiatorAgentIndex,
            $reason,
        );
    }

    private function noteOrchestrationChanged(): void
    {
        $this->noteSlaveSyncChanged();
        $this->changeWake?->__invoke();
    }

    /**
     * Serializes local effects. Neither a newer target nor an ordinary verify/lift overtakes a walk.
     * A restored activating row without a completion remains unfinished; no callback is invented.
     *
     * @throws EnvException When leadership or timeout configuration is invalid
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master is not the truth source
     * @throws PeerTransportException When the acknowledgement is invalid
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    private function advanceSlaveSync(): void
    {
        if ($this->slaveSyncAdvancing) {
            $this->noteSlaveSyncChanged();
            return;
        }
        $this->slaveSyncAdvancing = true;
        try {
            $this->advanceFollowerSync(true);
        } finally {
            $this->slaveSyncAdvancing = false;
        }
    }

    /**
     * @param bool $applyTarget Whether changed inputs require another local target application
     * @throws PeerTransportException When a snapshot or acknowledgement is invalid
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     * @throws RtActionsCollectionNameNullException When the protected-mode collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     * @throws EventLoopException When the native deadline or local roster work cannot be scheduled
     */
    private function advanceFollowerSync(bool $applyTarget): void
    {
        $remaining = self::SYNC_REQUESTS_PER_STEP;
        if (!$this->diagnosticWork->isEmpty()) {
            $this->advanceDiagnosticWork(1);
            --$remaining;
        }
        if ($applyTarget) {
            $this->applySlaveSyncTarget($remaining);
            $this->refreshLocalFreshness();
        } elseif ($this->pendingWindowSession !== null) {
            $this->advanceWindowActions($this->pendingWindowSession, $remaining);
        }
        $this->advanceDiagnosticWork($remaining);
        if (!$this->diagnosticWork->isEmpty()) {
            $this->continueSlaveSync();
        }
    }

    /**
     * The callback returns the physical barrier result to its own attempt and wakes the latest
     * target. Only the guarded application pass can use that result to advance the phase.
     *
     * @param ProtectedModeCatchUpWork $work Attempt awaiting all selected local processes
     */
    private function startLocalDatabaseCatchUp(ProtectedModeCatchUpWork $work): void
    {
        if ($this->localDatabaseWork !== null || $work->databaseVerdict !== null) {
            return;
        }
        $this->localDatabaseWork = $work;
        $this->executor->catchUpLocalDatabase(function (ReHydrateVerdict $verdict) use ($work): void {
            if ($this->localDatabaseWork !== $work) {
                return;
            }
            $this->localDatabaseWork = null;
            $work->recordDatabaseVerdict($verdict);
            $this->noteSlaveSyncChanged();
        });
    }

    /**
     * @return int Existing quiesce deadline in seconds
     * @throws EnvException When the configured timeout is invalid
     */
    private function slaveSyncTimeoutSeconds(): int
    {
        return Hilos::$env[EnvConstants::HILOS_PROTECTED_MODE_QUIESCE_TIMEOUT]->int();
    }

    /**
     * Whether this node leads the freeze the sending agent initiated.
     *
     * The leader half of every verification frame shares this authorization with
     * {@see onDisable()}: only the agent that asked for the freeze may drive it.
     *
     * @param string $fromNodeId Node id the frame came from, for logging
     * @param string $agentType Agent type in the frame
     * @param ?int $agentIndex Agent index in the frame
     * @param string $frame Frame name for the refusal log line
     * @return bool Whether the agent may drive the freeze
     */
    private function leadsFreezeFor(string $fromNodeId, string $agentType, ?int $agentIndex, string $frame): bool
    {
        if ($this->slaveSyncDraining) {
            return false;
        }
        $label = self::agentLabel($agentType, $agentIndex);
        if (!$this->isLeader || $this->activeFreeze === null || $this->mesh->freezeTerm() === null
            || $this->mesh->freezeAuthorityId() !== $this->selfNodeId) {
            Logger::warning("Protected mode: dropping {$frame} from agent '{$label}' on '{$fromNodeId}' — no freeze is being led here");
            return false;
        }
        if (
            $agentType !== $this->activeFreeze->initiatorAgentType
            || $agentIndex !== $this->activeFreeze->initiatorAgentIndex
        ) {
            $initiatorLabel = self::agentLabel(
                $this->activeFreeze->initiatorAgentType,
                $this->activeFreeze->initiatorAgentIndex,
            );
            Logger::warning("Protected mode: dropping {$frame} from agent '{$label}' on '{$fromNodeId}'"
                . " — freeze was initiated by agent '{$initiatorLabel}'");
            return false;
        }

        return true;
    }

    /**
     * @param string $agentType Agent type
     * @param ?int $agentIndex Agent index, or null for a singleton
     * @return string Human-readable agent identity
     */
    private static function agentLabel(string $agentType, ?int $agentIndex): string
    {
        return $agentIndex === null ? $agentType : $agentType . '#' . $agentIndex;
    }

    /**
     * Whether this node's freeze row stands on a given phase.
     *
     * @param string $expected Phase to test for
     * @return bool Whether the row reads that phase right now
     */
    private function phaseIs(string $expected): bool
    {
        return $this->runtimeView()?->phase === $expected;
    }

    /**
     * Records a minted pass on this node's row and tells the locked-out browsers about the first one.
     *
     * Both ways a pass reaches the leader end here, and both owe the same announcement: the browsers
     * frozen on this node are showing a stub that says nothing has been minted yet, and only the
     * zero-to-one step makes that sentence false. A later mint changes nothing any of them display,
     * so it is written to the row and left unannounced.
     *
     * @param string $passHash SHA-256 of the minted pass
     */
    private function issuePassAndAnnounceFirst(string $passHash): void
    {
        $view = $this->runtimeView();
        if ($view === null) {
            return;
        }

        $view->actions->issuePass($passHash);

        if (count($view->passHashes) === 1) {
            $this->executor->announcePassIssued();
        }
    }

    /**
     * Takes over the freeze this node is already under, as its leader rather than as its follower.
     *
     * Read off the freeze row, which every node keeps a copy of, because that is the only record of
     * the freeze that outlived the leader that ordered it. A row that names no operation or no
     * initiator agent cannot be led - there would be nobody to authorize the disable against - so it
     * is reported and left alone; the watchdog reports the same freeze as stuck, and the operator
     * ends it.
     *
     * The local row establishes the operation and its initiator for an explicit disable.
     * Recovery of a predecessor's barrier needs evidence beyond that row.
     *
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master is not the truth source
     * @throws ProtectedModeException When the legacy identity cannot be persisted
     */
    private function adoptStandingFreeze(): void
    {
        $view = $this->runtimeView();
        if ($view === null || $view->phase === StateProtectedModeRuntime::PHASE_INACTIVE) {
            return;
        }

        $operation = $view->operation;
        $initiatorAgentType = $view->initiatorAgentType;
        if ($operation === null || trim($operation) === '' || $initiatorAgentType === null || trim($initiatorAgentType) === '') {
            Logger::error(
                "Protected mode: node '{$this->selfNodeId}' became leader under a freeze on phase "
                . "'{$view->phase}' that names no operation or initiator, and cannot lead it"
            );
            return;
        }

        $this->executor->bootstrapFreezeId($view->freezeId ?? RandomHelper::hex(self::FREEZE_ID_BYTES));
        $this->activeFreeze = new ProtectedModeQuiesceData(
            $operation,
            $initiatorAgentType,
            $view->initiatorAgentIndex,
            $view->initiatorNodeId,
            $view->initiatorSessionTokenHash,
            $view->freezeId,
            $view->freezeAttemptId,
        );
        $this->noteOrchestrationChanged();
        // Local storage identifies the operator for an explicit disable.
        // Barrier composition and closure require evidence from current peer facts.

        Logger::warning(
            "Protected mode: node '{$this->selfNodeId}' became leader under a standing freeze for "
            . "'{$operation}' on phase '{$view->phase}'; it now leads it"
        );
    }

    /**
     * @param bool $notify Whether observers can run before the next publication
     */
    private function resetLeaderState(bool $notify = true): void
    {
        $this->activeFreeze = null;
        $this->retirePending($this->pendingNodes);
        $this->pendingNodes = [];
        ++$this->pendingNodesRevision;
        $this->quiesceRoster = null;
        $this->detachRosterPreparation();
        $this->active = false;
        $this->clearLeaderReady();
        $this->promotionIntent = null;
        $this->slaveSyncLocalWork = null;
        if ($notify) {
            $this->noteOrchestrationChanged();
        }
    }

    /**
     * @param int $term Current term of this leader
     * @param ?FreezeTarget $target Desired phase and barrier for this term
     * @return FreezeIntent Decision with all explicit releases this process knows
     * @throws PeerTransportException When the term or its evidence is invalid
     */
    private function newIntent(int $term, ?FreezeTarget $target): FreezeIntent
    {
        return new FreezeIntent($term, $target, $this->knownIntent?->releases ?? []);
    }

    /**
     * @param FreezeIntent $intent Current authority, target and explicit releases
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function publishIntent(FreezeIntent $intent): void
    {
        if ($this->leaderIntent?->target?->roster === $intent->target?->roster && $this->leaderIntent == $intent) {
            return;
        }
        FreezePayloadRetirement::bind($intent->releases, $this->deferFreezeRelease);
        $this->leaderIntent = $intent;
        $this->invalidateCatchUpScan();
        $this->detachRosterPreparation();
        $this->rememberDecision($intent, $this->quiesceRoster);
        $this->mesh->publishFreezeIntent($intent);
        $this->refreshLocalFreshness();
        $this->noteSlaveSyncChanged();
    }

    /**
     * Keeps a previously proved target through an empty decision that carries no release for it.
     * Only the process that selected an open full roster can vouch for its completeness.
     *
     * @param FreezeIntent $intent Locally taken or checked while the source held authority
     * @param ?FreezeBarrierRoster $ownRoster Locally selected participants, or null for a received intent
     * @throws PeerTransportException When the combined release evidence is invalid
     */
    private function rememberDecision(FreezeIntent $intent, ?FreezeBarrierRoster $ownRoster): void
    {
        $previous = $this->knownIntent;
        $known = $previous === null ? $intent : $intent->withKnownReleases($previous);
        FreezePayloadRetirement::bind($known->releases, $this->deferFreezeRelease);
        if ($this->directCircleGeneration !== null && $known->target?->descriptor->freezeId !== $this->directCircleGeneration
            && $known->allowsRelease($this->directCircleGeneration)) {
            $this->directCircleGeneration = null;
            $this->directCircle = null;
            $this->directCircleSource = null;
            $this->directCircleTerm = null;
        }
        $previousTarget = $previous?->target;
        if ($intent->target === null && $previousTarget !== null && !$known->allowsRelease($previousTarget->descriptor->freezeId)) {
            $this->knownIntent = new FreezeIntent($previous->term, $previousTarget, $known->releases);
            return;
        }
        $this->knownIntent = $known;
        $target = $intent->target;
        $this->ownedOpenFullRoster = $target?->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE
            && !$target->barrierClosed ? $ownRoster : null;
        if ($this->ownedOpenFullRoster === null || $this->lateFullPeers?->generation !== $target->descriptor->freezeId) {
            $this->retireRosterAdmissions();
        }
        $snapshot = $target?->slaveWindow;
        if ($target?->barrierClosed && $target->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW
            && $target->descriptor->freezeId !== $this->directCircleGeneration && $snapshot?->hasCircleEvidence()) {
            $this->rememberDirectCircle(
                $target->descriptor->freezeId,
                new VerifierCircleSnapshot($snapshot->circleNamedCount, $snapshot->circleSessionTokenHashes),
            );
        }
    }

    /**
     * @param ?string $previousGeneration Generation explicitly continued by a new full round
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     */
    private function publishLeaderTarget(?string $previousGeneration = null): void
    {
        $term = $this->mesh->freezeTerm();
        $view = $this->runtimeView();
        if (!$this->isLeader || $this->mesh->freezeAuthorityId() !== $this->selfNodeId || $term === null
            || $view === null || $this->activeFreeze === null || $this->quiesceRoster === null
            || $this->activeFreeze->freezeId !== $view->freezeId || $view->entryMode === null
            || $view->phase === StateProtectedModeRuntime::PHASE_DEACTIVATING) {
            return;
        }
        $target = new FreezeTarget(
            $view->phase,
            $view->entryMode,
            $this->active,
            $this->quiesceRoster,
            $this->activeFreeze,
            $view->phase === StateProtectedModeRuntime::PHASE_VERIFYING ? $this->windowFromRow($view) : null,
        );
        $intent = $this->newIntent($term, $target);
        $this->publishIntent($previousGeneration === null ? $intent : $intent->withRelease($previousGeneration, $target));
    }

    /**
     * @param FreezeIntent $intent Exact locally published decision
     * @return bool Whether local leadership still authorizes the decision
     * @throws EnvException When current leadership cannot be read
     */
    private function ownsIntent(FreezeIntent $intent): bool
    {
        return $intent === $this->leaderIntent && $this->holdsFreezeTerm($intent->term);
    }

    /**
     * @param int $term Expected authority term
     * @return bool Whether this daemon can still make a freeze decision
     * @throws EnvException When current leadership cannot be read
     */
    private function holdsFreezeTerm(int $term): bool
    {
        return $this->isLeader && $term === $this->mesh->freezeTerm() && $this->mesh->freezeAuthorityId() === $this->selfNodeId;
    }

    /**
     * @param ?string $phase Required published phase, or either live phase for a photograph
     * @return Closure(): bool Admission from the current term and phase, valid across rights updates
     */
    private function windowAdmission(?string $phase = null): Closure
    {
        $window = FreezeWindowAuthority::fromIntent($this->leaderIntent);
        if ($phase !== null && $window?->phase !== $phase) {
            return static fn (): bool => false;
        }
        $epoch = $this->windowAuthorityEpoch;
        $owner = WeakReference::create($this);
        return static function () use ($window, $epoch, $owner): bool {
            $mode = $owner->get();
            return $window !== null && $mode !== null && $mode->windowAuthorityEpoch === $epoch && $mode->holdsFreezeTerm($window->term)
                && $window->matches($mode->leaderIntent) && $mode->activeFreeze?->freezeId === $window->generation;
        };
    }

    /**
     * @param ?string $generation Locally applied freeze, or null until its effect is known
     * @param string $phase Actual local phase
     * @param bool $ready Local stop or direct window effect
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function publishApplied(?string $generation, string $phase, bool $ready): void
    {
        if ($this->localCircleSourceGeneration !== null && ($phase === StateProtectedModeRuntime::PHASE_INACTIVE
            || $this->runtimeView()?->freezeId !== $this->localCircleSourceGeneration)) {
            $this->localCircleSourceGeneration = null;
        }
        $applied = $generation === null ? null : new FreezeApplied($generation, $phase, $ready);
        if ($applied == $this->localApplied) {
            return;
        }
        $this->localApplied = $applied;
        $this->mesh->publishFreezeApplied($applied);
        $this->noteSlaveSyncChanged();
    }

    /**
     * @param FreezeIntent $intent Leader decision already checked against consensus
     * @throws PeerTransportException When the local fact is invalid or cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When leadership is unavailable
     * @throws RtActionsCollectionNameNullException When the protected-mode collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     */
    private function completeLeaderLocalEffect(FreezeIntent $intent): void
    {
        if ($this->rosterResuming || !$this->ownsIntent($intent)) {
            return;
        }
        $target = $intent->target;
        if ($target?->phase === StateProtectedModeRuntime::PHASE_ACTIVATING && $this->rosterStopped
            && $target->descriptor->freezeId === $this->runtimeView()?->freezeId) {
            $this->publishApplied($target->descriptor->freezeId, $target->phase, true);
            return;
        }
        if ($target?->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW) {
            $this->finishDirectWindow($intent, null);
            return;
        }
        $view = $this->runtimeView();
        if ($target?->phase === StateProtectedModeRuntime::PHASE_VERIFYING
            && $this->fullWindowNotificationGeneration !== null
            && $this->fullWindowNotificationGeneration === $target->descriptor->freezeId
            && $view?->freezeId === $target->descriptor->freezeId && $view->phase === $target->phase && $view->entryMode === $target->entryMode) {
            $this->fullWindowNotificationGeneration = null;
            $this->executor->finishVerifying();
            if ($this->ownsIntent($intent)) {
                $this->publishApplied($target->descriptor->freezeId, $target->phase, false);
            }
            return;
        }
        if ($target === null) {
            $this->applyRelease($intent, null);
        }
    }

    /**
     * @param int $term Current leader term
     * @return ?FreezeTarget Inherited target with a roster whose completeness is known
     * @throws PeerTransportException When the inherited target is invalid
     */
    private function promotionTarget(int $term): ?FreezeTarget
    {
        $known = $this->knownIntent;
        $target = $known?->target;
        $view = $this->runtimeView();
        if ($target === null || $view === null || $known->term >= $term || $known->allowsRelease($target->descriptor->freezeId)) {
            return null;
        }
        if ($view->phase !== StateProtectedModeRuntime::PHASE_INACTIVE) {
            $generation = $view->freezeId;
            // Catch-up installs the accepted attempt ID even if the local row predates it.
            $same = $view->entryMode === $target->entryMode
                && $this->activeFreeze?->withFreezeAttemptId($target->descriptor->freezeAttemptId) == $target->descriptor;
            if ($same && $view->phase === StateProtectedModeRuntime::PHASE_VERIFYING && $target->phase !== $view->phase) {
                return null;
            }
            if (!$same && (
                $generation === null || $generation === $target->descriptor->freezeId
                || (!$known->allowsRelease($generation) && !$this->isRefreeze($view, $target, $known))
            )) {
                return null;
            }
        }
        if ($target->barrierClosed || $target->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW) {
            return $target;
        }
        // A follower's copy cannot certify the last version of a roster that could still grow.
        if ($this->ownedOpenFullRoster === null) {
            Logger::warning("Protected mode: node '{$this->selfNodeId}' cannot prove the full barrier roster for '{$target->descriptor->freezeId}'");
            return null;
        }
        return new FreezeTarget($target->phase, $target->entryMode, false, $this->ownedOpenFullRoster, $target->descriptor, null);
    }

    /**
     * Settles the local phase of a known target before publishing a decision in this term.
     * A stopped roster remains stopped and an outstanding walk reports through its existing slot.
     *
     * @param int $term Current leader term
     * @param int $remaining Unspent diagnostic steps of this dispatch
     * @throws PeerTransportException When the target or applied fact cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     * @throws RtActionsCollectionNameNullException When the protected-mode collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     * @throws EventLoopException When the local roster work cannot be scheduled
     */
    private function advanceLeaderPromotion(int $term, int &$remaining): void
    {
        if ($this->promotionIntent?->term !== $term) {
            $this->promotionIntent = $this->newIntent($term, $this->promotionTarget($term));
            $this->slaveSyncLocalWork = new ProtectedModeCatchUpWork();
        }
        $intent = $this->promotionIntent;
        $target = $intent->target;
        if ($target === null) {
            $this->promotionIntent = null;
            // Evidence accompanying an occupied target may authorize replacement only.
            // Keep it for a proven target or explicit disable instead of publishing a lift.
            $this->publishIntent($this->knownIntent?->target === null ? $intent : new FreezeIntent($term, null, [], []));
            return;
        }
        $view = $this->runtimeView();
        if ($view === null || $this->rosterStopping || $this->rosterResuming || $this->localDatabaseWork !== null) {
            return;
        }
        $work = $this->slaveSyncLocalWork;
        $this->applyOccupiedTarget(null, $intent, $target, $view, $work, $remaining);
        $needsBarrierFact = $target->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW
            || $target->phase !== StateProtectedModeRuntime::PHASE_VERIFYING;
        if (!$this->isLocalWorkCurrent(null, $intent, $work) || $this->localApplied?->freezeId !== $target->descriptor->freezeId
            || $this->localApplied->phase !== $target->phase || ($needsBarrierFact && !$this->localApplied->barrierReady)) {
            return;
        }
        $roster = $target->roster;
        if (!$target->barrierClosed && $this->lateFullPeers?->generation === $target->descriptor->freezeId) {
            $roster = $this->prepareOpenRoster($roster, $remaining);
            if ($roster === null) {
                return;
            }
        }
        $this->activeFreeze = $target->descriptor;
        $this->active = $target->barrierClosed;
        $this->quiesceRoster = $roster;
        $this->inheritedObservers = $roster;
        $this->promotionIntent = null;
        $this->slaveSyncLocalWork = null;
        $this->publishLeaderTarget();
        if ($this->leaderIntent !== null && $this->leaderIntent->term === $term) {
            $this->broadcastFullCircle($this->leaderIntent, $view);
        }
        $this->noteOrchestrationChanged();
    }

    /**
     * Scans a finite cohort. A changed input cues another pass before it can close a barrier.
     *
     * @param float $monotonicNow Current process time in seconds
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     * @throws RtActionsCollectionNameNullException When the protected-mode collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     * @throws EventLoopException When the native deadline or local roster work cannot be scheduled
     */
    private function advanceSlaveSyncRequests(float $monotonicNow): void
    {
        $remaining = self::SYNC_REQUESTS_PER_STEP;
        if (!$this->diagnosticWork->isEmpty()) {
            $this->advanceDiagnosticWork(1);
            --$remaining;
        }
        $reply = $this->leaderReadyReply;
        try {
            $this->advanceLeaderCatchUp($monotonicNow, $remaining);
        } catch (Throwable $failure) {
            if ($reply !== null && $this->leaderReadyReply === $reply && $reply->isPendingDeferred()) {
                $this->clearLeaderReady();
                $reply->handlerFailed();
            }
            throw $failure;
        }
        $this->advanceDiagnosticWork($remaining);
        $term = $this->mesh->freezeTerm();
        $ownsTerm = $term !== null && $this->holdsFreezeTerm($term);
        $unfinished = $this->slaveSyncScan !== null || $this->observerPreparation !== null || $this->rosterExtension !== null
            || !$this->replacementProofs->isEmpty() || ($remaining === 0 && $this->slaveSyncDirty);
        if (!$this->diagnosticWork->isEmpty() || ($ownsTerm && $unfinished)) {
            $this->continueSlaveSync();
        } elseif ($ownsTerm && $this->slaveSyncDirty && $this->slaveSyncLoop !== null) {
            $this->slaveSyncReady = true;
            $this->slaveSyncWork?->markReady();
        }
    }

    /**
     * @param float $monotonicNow Current process time in seconds
     * @param int $remaining Unspent diagnostic steps of this dispatch
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     * @throws RtActionsCollectionNameNullException When the protected-mode collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     * @throws EventLoopException When the native deadline or local roster work cannot be scheduled
     */
    private function advanceLeaderCatchUp(float $monotonicNow, int &$remaining): void
    {
        $term = $this->mesh->freezeTerm();
        if ($term === null || $this->mesh->freezeAuthorityId() !== $this->selfNodeId) {
            $this->reportFreshness?->__invoke(false);
            $this->retireLeaderReady();
            $this->invalidateCatchUpScan();
            $this->slaveSyncDirty = false;
            $this->slaveSyncTimer?->armAt(null);
            return;
        }
        if ($this->leaderIntent?->term !== $term) {
            $this->slaveSyncDirty = false;
            $this->advanceLeaderPromotion($term, $remaining);
        }
        $intent = $this->leaderIntent;
        if ($intent === null || !$this->ownsIntent($intent)) {
            return;
        }
        $this->completeLeaderLocalEffect($intent);
        $this->refreshLocalFreshness();
        if (!$this->ownsIntent($intent) || !$this->advanceObservationSetup($intent, $remaining)) {
            return;
        }
        $target = $intent->target;
        if ($this->lateFullPeers !== null) {
            $this->extendOpenRoster($intent, $remaining);
            if (!$this->ownsIntent($intent) || $this->rosterExtension !== null) {
                return;
            }
        }
        $this->sendLeaderReady();
        if (!$this->ownsIntent($intent)) {
            return;
        }
        if ($this->slaveSyncScan === null && $this->slaveSyncDirty) {
            $this->slaveSyncDirty = false;
            $this->slaveSyncNextDeadline = null;
            $this->slaveSyncTimer?->armAt(null);
            $this->scanPendingChanged = false;
            $this->slaveSyncScan = $this->walkCatchUpPeers($intent, count($this->catchUpPeers->inOrder));
        }
        $scan = $this->slaveSyncScan;
        if ($scan === null) {
            return;
        }

        $this->slaveSyncNow = $monotonicNow;
        self::advanceWalk($scan, $remaining);
        if ($scan !== $this->slaveSyncScan || !$this->ownsIntent($intent) || $scan->valid()) {
            return;
        }
        if ($this->slaveSyncDirty) {
            $this->invalidateCatchUpScan();
            return;
        }
        $this->slaveSyncScan = null;
        if ($this->scanPendingChanged || count($this->pendingNodes) !== count($this->scanPending)) {
            $this->retirePending($this->pendingNodes);
            $this->pendingNodes = $this->scanPending;
            ++$this->pendingNodesRevision;
            $this->noteOrchestrationChanged();
        } else {
            $this->retirePending($this->scanPending);
        }
        $this->scanPending = [];
        if ($target !== null && !$target->barrierClosed && $this->pendingNodes === [] && !$this->slaveSyncDirty
            && $this->barrierFactMatches($target, $this->localApplied) && $this->ownsIntent($intent)) {
            $this->closeBarrier($intent);
        }
        $this->sendLeaderReady();
        $this->armCatchUpDeadline();
    }

    /**
     * @param FreezeIntent $intent Current authority and target
     * @param int $remaining Unspent diagnostic steps
     * @return bool Whether discovery and previously accepted proof are caught up
     * @throws EnvException When current leadership cannot be read
     */
    private function advanceObservationSetup(FreezeIntent $intent, int &$remaining): bool
    {
        while ($remaining > 0 && !$this->replacementProofs->isEmpty()) {
            $proof = $this->replacementProofs->bottom();
            self::advanceWalk($proof, $remaining);
            if ($proof->valid()) {
                return false;
            }
            $this->replacementProofs->dequeue();
        }
        if ($this->observerPreparation === null && ($this->initialObservers !== [] || $this->inheritedObservers !== null)) {
            $this->observerPreparation = $this->prepareObservers($intent->term, $this->initialObservers, $this->inheritedObservers);
            $this->initialObservers = [];
            $this->inheritedObservers = null;
        }
        $setup = $this->observerPreparation;
        if ($setup !== null) {
            self::advanceWalk($setup, $remaining);
            if ($setup->valid()) {
                return false;
            }
            $this->observerPreparation = null;
        }
        return $this->replacementProofs->isEmpty();
    }

    /**
     * @param int $term Authority that acquired these observers
     * @param iterable<?PeerNodeSession> $sessions Original finite slots
     * @param ?FreezeBarrierRoster $inherited Participants of the proved inherited target
     * @return Generator<int, void> One route or inherited participant per step
     * @throws EnvException When current leadership cannot be read
     */
    private function prepareObservers(int $term, iterable $sessions, ?FreezeBarrierRoster $inherited): Generator
    {
        yield;
        foreach ($sessions as $held) {
            if (!$this->holdsFreezeTerm($term)) {
                return;
            }
            if ($held !== null && $this->mesh->workingFreezeSession($held->nodeId) === $held) {
                $this->catchUpPeers->remember($held->nodeId, $held->identity?->role);
            }
            yield;
        }
        foreach ($inherited?->participants() ?? [] as $nodeId) {
            if (!$this->holdsFreezeTerm($term)) {
                return;
            }
            if ($nodeId !== $this->selfNodeId) {
                $this->catchUpPeers->remember($nodeId, $this->mesh->freezeSession($nodeId)?->identity?->role);
            }
            yield;
        }
    }

    /**
     * @param FreezeIntent $intent Current decision whose roster may still grow
     * @param int $remaining Unspent diagnostic steps
     * @throws PeerTransportException When the expanded target cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     */
    private function extendOpenRoster(FreezeIntent $intent, int &$remaining): void
    {
        $target = $intent->target;
        if ($target === null || $target->barrierClosed || $target->entryMode !== StateProtectedModeRuntime::ENTRY_MODE_FREEZE
            || $this->lateFullPeers?->generation !== $target->descriptor->freezeId) {
            $this->retireRosterAdmissions();
            return;
        }
        $roster = $this->prepareOpenRoster($target->roster, $remaining);
        if ($roster !== null && $this->ownsIntent($intent) && $roster->count() !== $target->roster->count()) {
            $this->quiesceRoster = $roster;
            $this->publishLeaderTarget();
            $this->noteOrchestrationChanged();
        }
    }

    /**
     * @param FreezeBarrierRoster $original Published full participants
     * @param int $remaining Unspent diagnostic steps
     * @return ?FreezeBarrierRoster Completed roster, or null until the finite walk completes
     * @throws PeerTransportException When the expanded roster is invalid
     */
    private function prepareOpenRoster(FreezeBarrierRoster $original, int &$remaining): ?FreezeBarrierRoster
    {
        if ($this->rosterExtension === null) {
            $original->deferRelease($this->deferFreezeRelease);
            $this->rosterExtension = FreezeBarrierRoster::prepare($this->walkOpenRoster($original, $this->lateFullPeers), allowSkipped: true);
        }
        $extension = $this->rosterExtension;
        self::advanceWalk($extension, $remaining);
        if ($extension->valid()) {
            return null;
        }
        $roster = $extension->getReturn();
        $this->rosterExtension = null;
        $this->retireRosterAdmissions();
        return $roster;
    }

    /**
     * @param FreezeBarrierRoster $original Published full participants
     * @param ProtectedModeRosterAdmissions $late Confirmed ready slaves for the same open round
     * @return Generator<int, ?string> Each original member or admission examined for the expansion
     */
    private function walkOpenRoster(FreezeBarrierRoster $original, ProtectedModeRosterAdmissions $late): Generator
    {
        yield from $original->participants();
        for ($offset = 0; $offset < count($late->nodeIds); ++$offset) {
            $nodeId = $late->nodeIds[$offset];
            yield $original->contains($nodeId) ? null : $nodeId;
        }
    }

    /** Detaches admissions that either took their place or can no longer join this round. */
    private function retireRosterAdmissions(): void
    {
        if ($this->lateFullPeers !== null) {
            $this->queueDiagnosticRetirement($this->lateFullPeers->retire());
            $this->lateFullPeers = null;
        }
        $this->detachRosterPreparation();
    }

    /** Detaches a partially prepared roster and leaves its payload to paid retirement. */
    private function detachRosterPreparation(): void
    {
        if ($this->rosterExtension !== null) {
            $this->queueDiagnosticRetirement(self::retireRosterPreparation($this->rosterExtension));
            $this->rosterExtension = null;
        }
    }

    /** @param Generator<int, void> $release Detached freeze storage to retire in later portions */
    private function queueDiagnosticRetirement(Generator $release): void
    {
        $this->diagnosticWork->enqueue($release);
        if ($this->slaveSyncLoop !== null && !$this->slaveSyncContinuation && !$this->slaveSyncAdvancing) {
            $this->slaveSyncReady = true;
            $this->slaveSyncWork?->markReady();
        }
    }

    /**
     * @param Generator<int, void, ?bool, ?FreezeBarrierRoster> $preparation Abandoned roster preparation
     * @return Generator<int, void> Release one prepared member per step
     */
    private static function retireRosterPreparation(Generator $preparation): Generator
    {
        yield;
        if ($preparation->valid()) {
            $preparation->send(false);
            while ($preparation->valid()) {
                yield;
                $preparation->next();
            }
        }
    }

    /**
     * @param FreezeIntent $intent Current target and release evidence
     * @param int $limit Observer cohort size at the start of this pass
     * @return Generator<int, void> One peer or live generation per step
     * @throws EnvException When current leadership or timeout cannot be read
     */
    private function walkCatchUpPeers(FreezeIntent $intent, int $limit): Generator
    {
        $target = $intent->target;
        yield;
        if ($target !== null && !$target->barrierClosed) {
            if ($target->roster->contains($this->selfNodeId) && !$this->barrierFactMatches($target, $this->localApplied)) {
                $this->recordPendingNode($this->selfNodeId);
            }
            yield;
        }
        for ($offset = 0; $offset < $limit && $this->ownsIntent($intent); ++$offset) {
            $peer = $this->catchUpPeers->inOrder[$offset];
            $this->beginPeerCatchUpVisit($peer, $intent);
            $boundary = $peer->boundary();
            $cursor = '';
            yield;
            while ($this->replacementProofs->isEmpty() && $this->ownsIntent($intent) && ($generation = $peer->next($cursor)) !== null
                && strcmp($generation->position, $boundary) <= 0) {
                $cursor = $generation->position;
                $this->observePeerCatchUp($peer, $generation, $intent, $this->slaveSyncNow);
                yield;
            }
        }
    }

    /** @param string $nodeId Selected node still owed a physical fact */
    private function recordPendingNode(string $nodeId): void
    {
        $this->scanPending[$nodeId] = true;
        $this->scanPendingChanged = $this->scanPendingChanged || !isset($this->pendingNodes[$nodeId]);
    }

    /** Detaches an incomplete result before the next authority or target can use it. */
    private function invalidateCatchUpScan(): void
    {
        $this->slaveSyncScan = null;
        $this->retirePending($this->scanPending);
        $this->scanPending = [];
    }

    /** @param array<string, true> $pending Detached barrier result */
    private function retirePending(array $pending): void
    {
        if ($pending !== []) {
            $this->queueDiagnosticRetirement(self::walkPendingRetirement($pending));
        }
    }

    /**
     * @param array<string, true> $pending Detached barrier result
     * @return Generator<int, void> Release one member per step
     */
    private static function walkPendingRetirement(array $pending): Generator
    {
        yield;
        while ($pending !== []) {
            array_pop($pending);
            yield;
        }
    }

    /**
     * @param SplQueue<Generator<int, void>|Closure(): void> $queue Work detached from its authority
     * @return Generator<int, void> Release one entry per step
     */
    private static function retireEntries(SplQueue $queue): Generator
    {
        yield;
        while (!$queue->isEmpty()) {
            $queue->dequeue();
            yield;
        }
    }

    /** @param int $remaining Steps left for independent diagnostic work */
    private function advanceDiagnosticWork(int $remaining): void
    {
        $queue = $this->diagnosticWork;
        while ($remaining > 0 && $this->diagnosticWork === $queue && !$queue->isEmpty()) {
            $work = $queue->bottom();
            self::advanceWalk($work, $remaining);
            if (!$work->valid()) {
                $queue->dequeue();
            }
        }
    }

    /**
     * @param SplQueue<Generator<int, void>> $departing Original diagnostic queue with cursors at their accepted positions
     * @return Generator<int, void> Each dispatch step advances one cursor or removes a completed entry
     */
    private static function walkDiagnosticHandoff(SplQueue $departing): Generator
    {
        yield;
        while (!$departing->isEmpty()) {
            $work = $departing->bottom();
            while ($work->valid()) {
                $work->next();
                yield;
            }
            $departing->dequeue();
            yield;
        }
    }

    /**
     * @param Generator<int, void> $walk Prepared walk beginning with an effect-free yield
     * @param int $remaining Unspent diagnostic steps
     */
    private static function advanceWalk(Generator $walk, int &$remaining): void
    {
        while ($remaining > 0 && $walk->valid()) {
            --$remaining;
            $walk->next();
        }
    }

    /**
     * A fresh session takes the same circle frame as a live participant once its target has a position.
     *
     * @param PeerNodeSession $held Exact recipient of the photograph
     * @param FreezeIntent $intent Current leader decision being served to that recipient
     * @throws EnvException When current leadership cannot be read
     */
    private function sendDirectCircle(PeerNodeSession $held, FreezeIntent $intent): void
    {
        $target = $intent->target;
        if ($this->directCircle === null || !$target?->barrierClosed
            || $target->entryMode !== StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW
            || $target->descriptor->freezeId !== $this->directCircleGeneration
            || ($this->directCircleSent[$held] ?? null) === $intent->term
            || !$this->mesh->hasPositionedFreezeIntent($held, $intent)) {
            return;
        }
        $this->directCircleSent[$held] = $intent->term;
        $window = FreezeWindowAuthority::fromIntent($intent);
        $owner = WeakReference::create($this);
        $this->mesh->sendCircleToSession(
            $held,
            $target->descriptor,
            $this->directCircle,
            static function () use ($window, $owner): bool {
                $mode = $owner->get();
                return $window !== null && $mode !== null && $mode->holdsFreezeTerm($window->term) && $window->matches($mode->leaderIntent);
            },
        );
    }

    /**
     * @param ?FreezeTarget $target Current barrier decision
     * @param ?FreezeApplied $fact Local effect as reported by the selected owner's exact session
     * @return bool Whether this generation has the required physical effect
     */
    private function barrierFactMatches(?FreezeTarget $target, ?FreezeApplied $fact): bool
    {
        if ($target === null || $fact === null || !$fact->barrierReady || $target->descriptor->freezeId !== $fact->freezeId) {
            return false;
        }
        return $target->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW
            ? $fact->phase === StateProtectedModeRuntime::PHASE_VERIFYING
            : in_array($fact->phase, [StateProtectedModeRuntime::PHASE_ACTIVATING, StateProtectedModeRuntime::PHASE_ACTIVE], true);
    }

    /**
     * @param ProtectedModeCatchUpPeer $peer Observed peer
     * @param FreezeIntent $intent Current topic decision
     * @throws EnvException When current leadership cannot be read
     */
    private function beginPeerCatchUpVisit(ProtectedModeCatchUpPeer $peer, FreezeIntent $intent): void
    {
        $held = $this->mesh->freezeSession($peer->id);
        if ($held !== null) {
            $this->sendDirectCircle($held, $intent);
        }
        if ($this->slaveSyncScan === null || !$this->ownsIntent($intent)) {
            return;
        }
        // The send can end the exact session before the scan returns to its fact.
        $fact = $held !== null && $this->mesh->freezeSession($peer->id) === $held ? $this->mesh->freezePicture($held)?->applied : null;
        if ($fact !== null && $fact->phase !== StateProtectedModeRuntime::PHASE_INACTIVE) {
            $peer->remember($fact->freezeId, null);
        }
        $target = $intent->target;
        $selected = $target?->roster->contains($peer->id) ?? false;
        $targetGeneration = $target?->descriptor->freezeId;
        if ($targetGeneration !== null && ($selected || $peer->generation($targetGeneration) !== null)) {
            $peer->remember($targetGeneration, $target->descriptor->operation);
        }
        if ($selected && !$target->barrierClosed && !$this->barrierFactMatches($target, $fact)) {
            $this->recordPendingNode($peer->id);
        }
    }

    /**
     * @param ProtectedModeCatchUpPeer $peer Observed peer
     * @param ProtectedModeCatchUpGeneration $generation One generation justified for that peer
     * @param FreezeIntent $intent Current topic decision
     * @param float $now Current monotonic time
     * @throws EnvException When the timeout configuration cannot be read
     */
    private function observePeerCatchUp(
        ProtectedModeCatchUpPeer $peer,
        ProtectedModeCatchUpGeneration $generation,
        FreezeIntent $intent,
        float $now,
    ): void {
        $target = $intent->target;
        $isTarget = $target?->descriptor->freezeId === $generation->id;
        if (!$isTarget && !$intent->allowsRelease($generation->id)) {
            $generation->deadline = null;
            $generation->alerted = false;
            return;
        }
        // A continuation can return to this generation after either the session or its copy changed.
        $held = $this->mesh->freezeSession($peer->id);
        $fact = $held === null ? null : $this->mesh->freezePicture($held)?->applied;
        if (!$isTarget && $fact?->freezeId === $generation->id && $fact->phase === StateProtectedModeRuntime::PHASE_INACTIVE) {
            $peer->settle($generation->id);
            return;
        }
        $phase = $isTarget ? $target->phase : StateProtectedModeRuntime::PHASE_INACTIVE;
        if ($isTarget && $fact?->phase === $phase && $this->appliedCatchUpTargetMatches($target, $fact)) {
            $generation->deadline = null;
            $generation->alerted = false;
            return;
        }

        $generation->phase = $phase;
        $generation->deadline ??= $now + $this->slaveSyncTimeoutSeconds();
        if ($generation->alerted) {
            return;
        }
        if ($now >= $generation->deadline) {
            $generation->alerted = true;
            $this->warnCatchUp($peer->id, $peer->role, $generation->id, $phase,
                ProtectedModeSlaveAlertMailTemplate::REASON_SYNC_OVERDUE, $generation->operation);
            return;
        }
        $this->slaveSyncNextDeadline = $this->slaveSyncNextDeadline === null
            ? $generation->deadline : min($this->slaveSyncNextDeadline, $generation->deadline);
    }

    /**
     * @param ?FreezeTarget $target Leader's occupied decision
     * @param ?FreezeApplied $fact Exact peer's latest fresh fact
     * @return bool Whether the peer has applied this generation
     */
    private function appliedCatchUpTargetMatches(?FreezeTarget $target, ?FreezeApplied $fact): bool
    {
        return $this->barrierFactMatches($target, $fact)
            || ($target !== null && $fact?->freezeId === $target->descriptor->freezeId
                && $target->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE
                && $target->phase === StateProtectedModeRuntime::PHASE_VERIFYING
                && $fact->phase === StateProtectedModeRuntime::PHASE_VERIFYING);
    }

    /** @throws EventLoopException When the nearest original deadline cannot be armed */
    private function armCatchUpDeadline(): void
    {
        if ($this->slaveSyncDraining) {
            return;
        }
        if ($this->slaveSyncTimer === null && $this->slaveSyncLoop !== null) {
            $owner = WeakReference::create($this);
            $generation = $this->slaveSyncBindingGeneration;
            $this->slaveSyncTimer = $this->slaveSyncLoop->createTimer(static function () use ($owner, $generation): void {
                $sync = $owner->get();
                if ($sync !== null && $sync->slaveSyncBindingGeneration === $generation) {
                    $sync->noteSlaveSyncChanged();
                }
            });
        }
        $this->slaveSyncTimer?->armAt($this->slaveSyncNextDeadline);
    }

    /**
     * @param FreezeIntent $intent Open decision whose selected members and local effect are confirmed
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     * @throws RtActionsCollectionNameNullException When the protected-mode collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     */
    private function closeBarrier(FreezeIntent $intent): void
    {
        $target = $intent->target;
        // The selected set is closed from this decision, including during local RT publication.
        $this->active = true;
        if ($target?->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE) {
            try {
                $this->executor->enterActive();
            } catch (Throwable $failure) {
                if ($this->leaderIntent === $intent && $this->runtimeView()?->phase === StateProtectedModeRuntime::PHASE_ACTIVATING) {
                    $this->active = false;
                }
                throw $failure;
            }
        }
        if (!$this->ownsIntent($intent)) {
            return;
        }
        $this->publishLeaderTarget();
        $closed = $this->leaderIntent;
        if ($target?->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE && $closed?->target?->barrierClosed
            && $closed->target->descriptor === $target->descriptor && $this->ownsIntent($closed)) {
            $this->publishApplied($target->descriptor->freezeId, StateProtectedModeRuntime::PHASE_ACTIVE, true);
        }
    }

    /**
     * @param string $fromNodeId Node whose enable can be answered after closure
     * @param ?PeerNodeSession $held Session that admitted a peer enable
     * @param ?PeerRequestReply $reply Original peer request's answer
     * @param ?string $expectedFreezeId Standing full generation named by a conditional enable
     * @return bool Whether the authority and reply were retained for the barrier
     * @throws EnvException When current leadership cannot be read
     */
    private function queueReady(string $fromNodeId, ?PeerNodeSession $held, ?PeerRequestReply $reply, ?string $expectedFreezeId = null): bool
    {
        if ($held === null && $reply?->deadlineAtMs !== null && $reply->deadlineAtMs <= TimeHelper::nowMs()) {
            $reply->expired();
            return false;
        }
        $term = $this->mesh->freezeTerm();
        $freeze = $this->activeFreeze;
        if ($this->readyTerm !== null && $this->leaderReadyReply !== $reply) {
            $this->cancelLeaderReady(DeliveryRefusalReason::FreezeRequestReplaced);
        }
        if ($term === null || !$this->holdsFreezeTerm($term)
            || ($held !== null && $this->mesh->freezeSession($held->nodeId) !== $held)) {
            $reply?->refuse(DeliveryRefusalReason::NotLeader);
            return false;
        }
        if ($this->activeFreeze !== $freeze) {
            $reply?->refuse(DeliveryRefusalReason::FreezeConflict);
            return false;
        }
        if ($held === null && $fromNodeId !== $this->selfNodeId) {
            return true;
        }
        $this->readySession = $held;
        $this->readyTerm = $term;
        $this->readyExpectedFreezeId = $expectedFreezeId;
        $this->leaderReadyReply = $reply;
        $reply?->defer(function () use ($reply): void {
            if ($this->leaderReadyReply === $reply) {
                $this->clearLeaderReady();
            }
        });
        $this->noteSlaveSyncChanged();
        return true;
    }

    /** Clears the leader slot before any reply can run callbacks. */
    private function clearLeaderReady(): void
    {
        $this->readySession = null;
        $this->readyTerm = null;
        $this->readyExpectedFreezeId = null;
        $this->leaderReadyReply = null;
    }

    /** Ends a pending peer answer when the leader can no longer establish readiness. */
    private function retireLeaderReady(): void
    {
        $reply = $this->leaderReadyReply;
        $this->clearLeaderReady();
        if ($reply?->isPendingDeferred()) {
            $reply->unknown();
        }
    }

    /**
     * @param DeliveryRefusalReason $reason Why this enable can no longer earn ready
     */
    private function cancelLeaderReady(DeliveryRefusalReason $reason): void
    {
        $term = $this->readyTerm;
        $reply = $this->leaderReadyReply;
        $this->clearLeaderReady();
        if ($reply !== null) {
            if ($reply->isPendingDeferred()) {
                $reply->refuse($reason);
            }
            return;
        }
        $freeze = $this->activeFreeze;
        if ($term !== null && $freeze !== null) {
            Hilos::$cluster?->protectedModeInitiatorRelay()?->deliverProtectedModeRefused(
                $freeze->initiatorAgentType,
                $freeze->initiatorAgentIndex === null ? null : (string)$freeze->initiatorAgentIndex,
                ProtectedModeRefusalCopy::forReason($reason),
            );
        }
    }

    /**
     * @param ?FreezeTarget $target Current topic target
     * @param ?string $mode Entry mode the requester expects to complete
     * @return bool Whether the decision still carries the phase that can earn ready
     */
    private function isClosedReadyTarget(?FreezeTarget $target, ?string $mode): bool
    {
        return $target?->barrierClosed === true && $target->entryMode === $mode
            && $target->phase === ($mode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW
                ? StateProtectedModeRuntime::PHASE_VERIFYING : StateProtectedModeRuntime::PHASE_ACTIVE);
    }

    /**
     * @param ?FreezeTarget $target Current topic target
     * @param ProtectedModeEnableSignalData $request Enable waiting for ready
     * @return bool Whether the owner and the requested attempt or generation match a closed target
     */
    private function matchesEnableReadyTarget(?FreezeTarget $target, ProtectedModeEnableSignalData $request): bool
    {
        if (!$this->isClosedReadyTarget($target, $request->entryMode)
            || $target->descriptor->initiatorAgentType !== $request->initiatorAgentType
            || $target->descriptor->initiatorAgentIndex !== $request->initiatorAgentIndex) {
            return false;
        }
        if ($request->expectedFreezeId !== null) {
            return $request->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE
                && $target->descriptor->freezeId === $request->expectedFreezeId;
        }
        return $request->freezeAttemptId === null || $target->descriptor->freezeAttemptId === $request->freezeAttemptId;
    }

    /**
     * @throws EnvException When current authority or initiator placement is unavailable
     * @throws PeerTransportException When a ready reply has an invalid delivery declaration
     */
    private function sendLeaderReady(): void
    {
        $intent = $this->leaderIntent;
        $target = $intent?->target;
        if ($this->readyTerm === null || $target === null || !$this->ownsIntent($intent)) {
            return;
        }
        if ($intent->term !== $this->readyTerm || ($this->readySession !== null
            && $this->mesh->freezeSession($this->readySession->nodeId) !== $this->readySession)) {
            $this->retireLeaderReady();
            return;
        }
        $freeze = $target->descriptor;
        $held = $this->readySession;
        $location = $this->mesh->locateAgent($freeze->initiatorAgentType, $freeze->initiatorAgentIndex);
        if (!$this->ownsIntent($intent) || $intent->term !== $this->readyTerm || $held !== $this->readySession) {
            return;
        }
        $atRequester = $held === null ? $location->kind === AgentLocationKind::Here
            : $location->kind === AgentLocationKind::Node && $location->nodeId === $held->nodeId;
        if (!$atRequester) {
            $this->cancelLeaderReady(DeliveryRefusalReason::FreezeInitiatorMoved);
            $label = self::agentLabel($freeze->initiatorAgentType, $freeze->initiatorAgentIndex);
            Logger::warning("Protected mode: node '{$this->selfNodeId}' cannot locate '{$label}' for ready for '{$freeze->freezeId}'");
            return;
        }
        if (!$this->isClosedReadyTarget($target, $target->entryMode)
            || $this->localApplied?->freezeId !== $freeze->freezeId || $this->localApplied->phase !== $target->phase
            || !$this->localApplied->barrierReady) {
            return;
        }
        if ($held === null) {
            $reply = $this->leaderReadyReply;
            $this->clearLeaderReady();
            if ($reply === null) {
                $this->executor->notifyInitiatorReady();
            } elseif ($freeze->freezeId !== null) {
                $reply->done(new PeerProtectedModeReadyDTO($freeze->freezeId), $this->readyAdmission($intent, null));
            } else {
                $reply->unknown();
            }
            return;
        }
        $generation = $freeze->freezeId;
        if ($generation === null || !$this->mesh->hasPositionedFreezeIntent($held, $intent)) {
            return;
        }
        $reply = $this->leaderReadyReply;
        if (!$reply?->isPendingDeferred()) {
            $this->clearLeaderReady();
            return;
        }
        $position = $intent->position;
        $isLocallyReady = $this->readyAdmission($intent, null);
        $mayAdmit = function () use ($held, $position, $freeze, $isLocallyReady): bool {
            $current = $this->leaderIntent;
            if ($current?->position !== $position || !$isLocallyReady()
                || $this->mesh->freezeSession($held->nodeId) !== $held || !$this->mesh->hasPositionedFreezeIntent($held, $current)) {
                return false;
            }
            $location = $this->mesh->locateAgent($freeze->initiatorAgentType, $freeze->initiatorAgentIndex);
            return $location->kind === AgentLocationKind::Node && $location->nodeId === $held->nodeId;
        };
        $isFull = $target->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE;
        $circle = $isFull ? $this->mesh->freezeCirclePosition($held, $intent->term, $generation) : null;
        if ($circle === null && $isFull && $this->readyExpectedFreezeId === $generation) {
            $view = $this->runtimeView();
            if ($view?->circlePhotographed === true && $view->freezeId === $generation) {
                $this->mesh->sendCircleToSession(
                    $held, $freeze, new VerifierCircleSnapshot($view->circleNamedCount, $view->circleSessionTokenHashes, $generation),
                    $mayAdmit,
                );
                $circle = $this->mesh->freezeCirclePosition($held, $intent->term, $generation);
            }
        }
        if ($this->leaderReadyReply !== $reply || ($circle !== null && $circle->position === null)) {
            return;
        }
        $this->clearLeaderReady();
        if ($circle?->position === false) {
            $reply->unknown();
            return;
        }
        $reply->done(new PeerProtectedModeReadyDTO($generation),
            static fn (): bool => ($circle === null || is_int($circle->position)) && $mayAdmit(),
        );
    }

    /** Discards callbacks and a requested ready tied to authority that is gone. */
    private function clearAcceptedAuthority(): void
    {
        $this->windowAuthorityEpoch = new stdClass();
        $this->retireWindowActions();
        $this->clearCircleWriteFailure();
        $this->acceptedSession = null;
        $this->acceptedIntent = null;
        $this->workTarget = null;
        $this->locallyLedFullGeneration = null;
        $this->promotionIntent = null;
        $this->slaveSyncLocalWork = null;
        $this->clearRevokedReady(null);
    }

    /** Discards the live relay. A sent enable still reserves its session until its reply is read. */
    private function clearEnableRequest(): void
    {
        $this->requestSession = null;
        $this->requestTerm = null;
        $this->pendingEnable = null;
        $this->pendingEnableReply = null;
        $this->readyGeneration = null;
    }

    /** @param ?FreezeTarget $target Latest decision checked for the request's authority */
    private function clearRevokedReady(?FreezeTarget $target): void
    {
        if ($this->readyGeneration !== null && ($this->readyGeneration !== $target?->descriptor->freezeId
            || !$this->isClosedReadyTarget($target, $this->pendingEnable?->entryMode))) {
            $this->finishEnableRequest(new PeerRequestOutcome(DeliveryOutcome::Unknown));
        }
    }

    /**
     * @param PeerNodeSession $held Session whose freeze intent may drive this node
     * @return ?FreezeIntent Fresh intent of the authority for the current term
     * @throws EnvException When current leadership cannot be read
     */
    private function readAuthority(PeerNodeSession $held): ?FreezeIntent
    {
        if ($this->isLeader || $held->identity?->role !== NodeRole::Master || $this->mesh->freezeAuthorityId() !== $held->nodeId
            || $this->mesh->freezeSession($held->nodeId) !== $held) {
            return null;
        }
        $intent = $this->mesh->freezePicture($held)?->intent;
        if ($intent === null || $intent->term !== $this->mesh->freezeTerm()) {
            return null;
        }
        $target = $intent->target;
        if ($target?->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE && !$target->barrierClosed
            && !$target->roster->contains($held->nodeId)) {
            return null;
        }
        return $intent;
    }

    /** @return ?FreezeIntent Locally accepted decision still held by the current authority */
    private function currentLocalAuthority(): ?FreezeIntent
    {
        if ($this->slaveSyncDraining) {
            return null;
        }
        try {
            if ($this->isLeader) {
                $intent = $this->leaderIntent;

                return $intent !== null && $this->ownsIntent($intent) ? $intent : null;
            }

            $held = $this->acceptedSession;
            $intent = $this->acceptedIntent;

            return $held !== null && $intent !== null && $this->readAuthority($held) === $intent ? $intent : null;
        } catch (EnvException $failure) {
            Logger::warning('Protected mode: cannot confirm the installed decision: ' . $failure->getMessage());

            return null;
        }
    }

    /**
     * @param ?FreezeIntent $intent Usable authority for the local row
     * @return bool Whether the published phase and freeze identity match that decision
     */
    private function hasInstalledDecision(?FreezeIntent $intent): bool
    {
        $view = $this->runtimeView();
        if ($intent === null || $view === null) {
            return false;
        }
        $target = $intent->target;
        if ($target === null) {
            return $view->phase === StateProtectedModeRuntime::PHASE_INACTIVE
                && ($this->localLiftGeneration === null || $intent->allowsRelease($this->localLiftGeneration));
        }

        return $view->phase === $target->phase && $view->entryMode === $target->entryMode
            && $view->freezeId === $target->descriptor->freezeId && $view->freezeAttemptId === $target->descriptor->freezeAttemptId
            && $view->operation === $target->descriptor->operation
            && $view->initiatorNodeId === $target->descriptor->initiatorNodeId
            && $view->initiatorAgentType === $target->descriptor->initiatorAgentType
            && $view->initiatorAgentIndex === $target->descriptor->initiatorAgentIndex;
    }

    /** Publishes freshness for the locally installed decision of the current authority. */
    private function refreshLocalFreshness(): void
    {
        if ($this->reportFreshness !== null) {
            ($this->reportFreshness)($this->hasInstalledDecision($this->currentLocalAuthority()));
        }
    }

    /**
     * @param ?PeerNodeSession $held Accepted authority's session, or null for a local leader decision
     * @param FreezeIntent $intent Exact usable decision of its owner
     * @param ProtectedModeCatchUpWork $work Local effect attempt, with its own barrier callback
     * @return bool Whether the attempt can still change this node
     * @throws EnvException When current leadership cannot be read
     */
    private function isLocalWorkCurrent(?PeerNodeSession $held, FreezeIntent $intent, ProtectedModeCatchUpWork $work): bool
    {
        if ($this->slaveSyncDraining || $this->slaveSyncLocalWork !== $work) {
            return false;
        }
        if ($held === null) {
            return ($intent === $this->leaderIntent || $intent === $this->promotionIntent) && $this->holdsFreezeTerm($intent->term);
        }
        return $this->acceptedSession === $held && $this->acceptedIntent === $intent && $this->readAuthority($held) === $intent;
    }

    /**
     * @param int $remaining Unspent local catch-up steps
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     * @throws RtActionsCollectionNameNullException When the protected-mode collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     * @throws EventLoopException When the native deadline or local roster work cannot be scheduled
     */
    private function applySlaveSyncTarget(int &$remaining): void
    {
        $leader = $this->mesh->freezeAuthorityId();
        $held = $leader === null ? null : $this->mesh->freezeSession($leader);
        $intent = $held === null ? null : $this->readAuthority($held);
        $target = $intent?->target;
        if ($this->failedCircleSession !== null && !$this->circleWriteFailed($held, $intent)) {
            $this->clearCircleWriteFailure();
        }
        $this->clearRevokedReady($this->requestSession === $held && $intent?->term === $this->requestTerm ? $target : null);
        $this->retireRevokedWindowActions($held, $intent);
        if ($intent === null || $held === null) {
            $this->acceptedSession = null;
            $this->acceptedIntent = null;
            $this->slaveSyncLocalWork = null;
            return;
        }
        if ($this->acceptedSession !== $held || $this->acceptedIntent?->term !== $intent->term
            || $this->workTarget?->phase !== $target?->phase || $this->workTarget?->descriptor != $target?->descriptor
            || $this->workTarget?->entryMode !== $target?->entryMode
            || ($this->acceptedIntent !== $intent && $this->slaveSyncLocalWork?->databaseVerdict?->complete === false)) {
            $this->slaveSyncLocalWork = new ProtectedModeCatchUpWork();
        }
        if ($this->acceptedIntent !== $intent) {
            $this->rememberDecision($intent, null);
        }
        $this->acceptedSession = $held;
        $this->acceptedIntent = $intent;
        $this->workTarget = $target;
        $work = $this->slaveSyncLocalWork ??= new ProtectedModeCatchUpWork();
        $view = $this->runtimeView();
        if ($view === null) {
            $this->clearRevokedReady(null);
            return;
        }
        if ($this->rosterStopping || $this->rosterResuming || $this->localDatabaseWork !== null) {
            return;
        }
        $generation = $view->freezeId ?? $this->localLiftGeneration;
        $next = $target?->descriptor->freezeId;
        if ($target === null) {
            $this->applyRelease($intent, $held);
            return;
        }
        if ($generation !== $next && $view->phase !== StateProtectedModeRuntime::PHASE_INACTIVE
            && ($generation === null || (!$intent->allowsRelease($generation) && !$this->isRefreeze($view, $target, $intent)))) {
            $this->noteUnknownRelease($generation);
            $this->clearRevokedReady(null);
            return;
        }
        $this->unknownReleaseGeneration = null;
        if ($target->barrierClosed && $target->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE
            && $generation !== $next && $this->slaveWarningGeneration !== $next) {
            $this->slaveWarningGeneration = $next;
            $role = $this->mesh->localFreezeNodeRole();
            $this->warnCatchUp($this->selfNodeId, $role, $next, $target->phase,
                ProtectedModeSlaveAlertMailTemplate::REASON_MISSED_BARRIER, $target->descriptor->operation);
            if (!$this->isLocalWorkCurrent($held, $intent, $work)) {
                return;
            }
        }
        try {
            $this->applyOccupiedTarget($held, $intent, $target, $view, $work, $remaining);
        } catch (Throwable $failure) {
            if ($this->requestSession === $held && $this->readyGeneration !== null && $this->readyGeneration === $next) {
                $this->finishEnableRequest(new PeerRequestOutcome(DeliveryOutcome::Unknown));
            }
            throw $failure;
        }
    }

    /**
     * @param ProtectedModeRuntime $view Local row with the earlier generation
     * @param ?FreezeTarget $target Proposed next round
     * @param FreezeIntent $intent Decision carrying evidence across issuers
     * @return bool Whether the full freeze continued with the same operation and initiator
     */
    private function isRefreeze(ProtectedModeRuntime $view, ?FreezeTarget $target, FreezeIntent $intent): bool
    {
        if ($target === null || $view->freezeId === null || $target->descriptor->freezeId === null
            || $view->freezeId === $target->descriptor->freezeId
            || $view->entryMode !== StateProtectedModeRuntime::ENTRY_MODE_FREEZE
            || $target->entryMode !== $view->entryMode
            || $view->operation !== $target->descriptor->operation || $view->initiatorAgentType !== $target->descriptor->initiatorAgentType
            || $view->initiatorAgentIndex !== $target->descriptor->initiatorAgentIndex
            || $view->initiatorNodeId !== $target->descriptor->initiatorNodeId) {
            return false;
        }
        $old = FreezeGeneration::parse($view->freezeId);
        $next = FreezeGeneration::parse($target->descriptor->freezeId);
        return $intent->allowsRelease($view->freezeId)
            || ($old !== null && $next !== null && $old['issuer'] === $next['issuer'] && $old['ordinal'] < $next['ordinal']);
    }

    /**
     * @param ?PeerNodeSession $held Authority for the effect, or null during promotion
     * @param FreezeIntent $intent Exact accepted decision
     * @param FreezeTarget $target Desired occupied phase
     * @param ProtectedModeRuntime $view Existing local row
     * @param ProtectedModeCatchUpWork $work Instance awaiting its own database result
     * @param int $remaining Unspent local catch-up steps
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     * @throws RtActionsCollectionNameNullException When the protected-mode collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     * @throws EventLoopException When the native deadline or local roster work cannot be scheduled
     */
    private function applyOccupiedTarget(
        ?PeerNodeSession $held,
        FreezeIntent $intent,
        FreezeTarget $target,
        ProtectedModeRuntime $view,
        ProtectedModeCatchUpWork $work,
        int &$remaining,
    ): void {
        $next = $target->descriptor->freezeId;
        $same = $view->freezeId === $next && $view->entryMode === $target->entryMode;
        $full = $target->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE;
        $verifying = $target->phase === StateProtectedModeRuntime::PHASE_VERIFYING;
        $sameWindow = $same && $view->phase === StateProtectedModeRuntime::PHASE_VERIFYING && $verifying;
        if ($full && !$sameWindow && !($this->rosterStopped && ($same || $this->isRefreeze($view, $target, $intent)))) {
            $this->rosterStopping = true;
            $this->rosterStopped = false;
            $this->fullWindowNotificationGeneration = null;
            $this->installedSlaveWindow = null;
            $this->executor->enterActivating($target->descriptor, $same ? $view->initiatorAcceptKey : null);
            if ($this->isLocalWorkCurrent($held, $intent, $work)) {
                $this->publishApplied(null, StateProtectedModeRuntime::PHASE_ACTIVATING, false);
            }
            $this->noteOrchestrationChanged();
            return;
        }
        if ($verifying && $full && (!$sameWindow
                || ($this->fullWindowNotificationGeneration !== $next && $this->localApplied?->freezeId !== $next))
            && !$this->completeDatabaseCatchUp($held, $intent, $work)) {
            return;
        }
        if (!$full && $view->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE && !$this->hasVerifiedFullFreeze($view->freezeId)
            && !$this->completeDatabaseCatchUp($held, $intent, $work)) {
            return;
        }
        $snapshot = $this->mesh->localFreezeNodeRole() === NodeRole::Slave ? $target->slaveWindow : null;
        $existing = $this->windowFromRow($view);
        $importWindow = $snapshot !== null && (!$sameWindow || $snapshot != $this->installedSlaveWindow);
        $wasPhotographed = $view->circlePhotographed;
        $window = $importWindow ? $snapshot : ($same ? $existing : new FreezeWindowSnapshot([], [], 0, []));
        $resume = $verifying && $this->rosterStopped && !$sameWindow;
        $installPhase = $resume && $full ? StateProtectedModeRuntime::PHASE_ACTIVE : $target->phase;
        if (!$this->isLocalWorkCurrent($held, $intent, $work)) {
            return;
        }
        $import = !$same || $view->phase !== $installPhase || $window != $existing;
        if ($import || $view->freezeAttemptId !== $target->descriptor->freezeAttemptId
            || (!$full && !$this->barrierFactMatches($target, $this->localApplied))) {
            $descriptor = $import ? $target->descriptor : $target->descriptor->withInitiatorSessionTokenHash($view->initiatorSessionTokenHash);
            $this->executor->importLocalFreeze(new LocalFreezeState($descriptor, $target->entryMode, $installPhase, $window));
        }
        $this->installedSlaveWindow = $snapshot;
        if (!$this->isLocalWorkCurrent($held, $intent, $work)) {
            return;
        }
        if ($full && $sameWindow && $importWindow && !$wasPhotographed && $view->circlePhotographed
            && $this->fullWindowNotificationGeneration === null) {
            $this->executor->announceVerifierCircle($next);
        }
        if (!$full || !$verifying || $this->fullWindowNotificationGeneration !== $next) {
            $this->fullWindowNotificationGeneration = null;
        }
        if ($resume) {
            $this->rosterResuming = true;
            if ($full) {
                $this->fullWindowNotificationGeneration = $next;
                $this->executor->enterVerifying();
            } else {
                $this->executor->resumeStoppedRoster();
            }
            return;
        }
        if ($held === null && $verifying && $full && $this->fullWindowNotificationGeneration === $next) {
            $this->fullWindowNotificationGeneration = null;
            $this->executor->finishVerifying();
        }
        if ($this->isLocalWorkCurrent($held, $intent, $work)) {
            $this->localLiftGeneration = null;
            $this->publishApplied($next, $target->phase, !$full || (!$verifying && $this->rosterStopped));
            if ($held !== null) {
                $this->refreshLocalFreshness();
                $this->advanceWindowActions($held, $remaining);
                if (!$full && $this->isLocalWorkCurrent($held, $intent, $work)) {
                    $this->finishDirectWindow($intent, $held);
                }
            }
        }
    }

    /**
     * @param string $generation Closed direct window
     * @param VerifierCircleSnapshot $snapshot Photograph accepted for that generation
     */
    private function rememberDirectCircle(string $generation, VerifierCircleSnapshot $snapshot): void
    {
        if ($this->directCircleGeneration === $generation) {
            return;
        }
        FreezePayloadRetirement::bind($snapshot, $this->deferFreezeRelease);
        $this->directCircleGeneration = $generation;
        $this->directCircle = $snapshot;
        $this->directCircleSource = null;
        $this->directCircleTerm = null;
        $this->directCircleSent = new WeakMap();
    }

    /**
     * Completes the installed window from evidence that survived the physical work or a promotion.
     *
     * @param FreezeIntent $intent Closed direct decision to finish locally
     * @param ?PeerNodeSession $held Authority for a follower, or null when led here
     * @throws EnvException When current leadership cannot be read
     * @throws RtActionsCollectionNameNullException When the protected-mode collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     * @throws PeerTransportException When the updated leader target cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function finishDirectWindow(FreezeIntent $intent, ?PeerNodeSession $held): void
    {
        $target = $intent->target;
        $generation = $target?->descriptor->freezeId;
        $snapshot = $this->directCircle;
        if (!$this->isClosedReadyTarget($target, StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW)
            || $generation === null || $generation === $this->finishedDirectWindow || $this->directCircleGeneration !== $generation
            || $snapshot === null || $this->rosterResuming || !$this->barrierFactMatches($target, $this->localApplied)) {
            return;
        }
        if ($held !== null && ($this->directCircleSource?->get() !== $held || $this->directCircleTerm !== $intent->term)
            && ($this->mesh->localFreezeNodeRole() !== NodeRole::Slave || $target->slaveWindow?->hasCircleEvidence() !== true)) {
            return;
        }
        $isCurrent = fn (): bool => $held === null ? $this->ownsIntent($intent)
            : $this->acceptedSession === $held && $this->acceptedIntent === $intent && $this->readAuthority($held) === $intent;
        $view = $this->runtimeView();
        if (!$isCurrent() || $view?->freezeId !== $generation || $view->phase !== $target->phase || $view->entryMode !== $target->entryMode) {
            return;
        }
        $view->actions->admitCircle($snapshot);
        if (!$isCurrent() || $view->freezeId !== $generation || $view->phase !== $target->phase || $view->entryMode !== $target->entryMode
            || $this->finishedDirectWindow === $generation) {
            return;
        }
        $this->finishedDirectWindow = $generation;
        $this->executor->finishVerifying();
        if ($held === null && $this->ownsIntent($intent)) {
            $this->publishLeaderTarget();
        }
    }

    /**
     * Applies the established window frames after the corresponding local effect.
     *
     * @param PeerNodeSession $held Authenticated authority session
     * @param FreezeIntent $intent Target on whose side of the session order the frame arrived
     * @param Closure(): void $action Local write to apply
     * @throws EnvException When current leadership cannot be read
     */
    private function applyWindowAction(PeerNodeSession $held, FreezeIntent $intent, Closure $action): void
    {
        $window = FreezeWindowAuthority::fromIntent($intent);
        if ($window === null) {
            return;
        }
        $this->retireRevokedWindowActions($held, $intent);
        if ($this->pendingWindowActions->isEmpty() && $this->windowEffectIsInstalled($intent)) {
            $action();
            return;
        }
        $this->pendingWindowAuthority ??= $window;
        $this->pendingWindowSession = $held;
        $this->pendingWindowActions->enqueue($action);
        $this->noteSlaveSyncChanged();
    }

    /**
     * @param FreezeIntent $intent Decision authorizing the action now
     * @return bool Whether local DB catch-up, roster work and the required phase are established
     */
    private function windowEffectIsInstalled(FreezeIntent $intent): bool
    {
        $target = $intent->target;
        $view = $this->runtimeView();
        return $target !== null && $this->localApplied?->freezeId === $target->descriptor->freezeId
            && $this->localApplied->phase === $target->phase && (!$target->barrierClosed || $this->workTarget?->barrierClosed)
            && $view?->freezeId === $target->descriptor->freezeId && $view->phase === $target->phase && $view->entryMode === $target->entryMode;
    }

    /**
     * @param PeerNodeSession $held Authority for the local effect that just completed
     * @param int $remaining Unspent local catch-up steps
     * @throws EnvException When current leadership cannot be read
     * @throws PeerTransportException When the ready reply declares an invalid delivery class
     */
    private function advanceWindowActions(PeerNodeSession $held, int &$remaining): void
    {
        while ($remaining > 0 && !$this->pendingWindowActions->isEmpty()) {
            $intent = $this->readAuthority($held);
            $this->retireRevokedWindowActions($held, $intent);
            if ($this->pendingWindowActions->isEmpty() || $intent === null || !$this->windowEffectIsInstalled($intent)) {
                return;
            }
            --$remaining;
            ($this->pendingWindowActions->dequeue())();
        }
        if (!$this->pendingWindowActions->isEmpty()) {
            $this->continueSlaveSync();
            return;
        }
        $this->pendingWindowAuthority = null;
        $this->pendingWindowSession = null;
        $intent = $this->readAuthority($held);
        if ($intent === null || !$this->windowEffectIsInstalled($intent)) {
            return;
        }
        $target = $intent->target;
        if ($target->phase === StateProtectedModeRuntime::PHASE_VERIFYING
            && $target->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE
            && $this->fullWindowNotificationGeneration === $target->descriptor->freezeId) {
            $this->fullWindowNotificationGeneration = null;
            $this->executor->finishVerifying();
        }
        $this->offerFullCircle($held, $intent);
        $this->relayReady($held, $intent);
    }

    /**
     * @param ?PeerNodeSession $held Latest exact session of the authority
     * @param ?FreezeIntent $intent Decision that still authorizes a local window effect
     */
    private function retireRevokedWindowActions(?PeerNodeSession $held, ?FreezeIntent $intent): void
    {
        if ($this->pendingWindowSession !== null
            && ($this->pendingWindowSession !== $held || $this->pendingWindowAuthority?->matches($intent) !== true)) {
            $this->retireWindowActions();
        }
    }

    /** Immediately removes a revoked cohort from the apply queue. */
    private function retireWindowActions(): void
    {
        if (!$this->pendingWindowActions->isEmpty()) {
            $this->queueDiagnosticRetirement(self::retireEntries($this->pendingWindowActions));
            $this->pendingWindowActions = new SplQueue();
        }
        $this->pendingWindowSession = null;
        $this->pendingWindowAuthority = null;
    }

    /**
     * @param ?PeerNodeSession $held Expected authority while the DB barrier runs, or null on the leader
     * @param FreezeIntent $intent Target it authorized
     * @param ProtectedModeCatchUpWork $work Exact local attempt
     * @return bool Whether the local result permits continuing this decision
     * @throws EnvException When current authority is unavailable
     */
    private function completeDatabaseCatchUp(?PeerNodeSession $held, FreezeIntent $intent, ProtectedModeCatchUpWork $work): bool
    {
        $this->startLocalDatabaseCatchUp($work);
        if ($held !== null && $this->requestSession === $held && $this->readyGeneration !== null
            && $this->readyGeneration === $intent->target?->descriptor->freezeId && $work->databaseVerdict?->complete === false) {
            $this->finishEnableRequest(new PeerRequestOutcome(DeliveryOutcome::Unknown));
        }
        return $work->databaseVerdict?->complete && $this->isLocalWorkCurrent($held, $intent, $work);
    }

    /**
     * @param ?string $generation Occupied full generation
     * @return bool Whether local verification already passed its database boundary
     */
    private function hasVerifiedFullFreeze(?string $generation): bool
    {
        return $generation !== null && ($this->fullWindowNotificationGeneration === $generation || ($this->localApplied?->freezeId === $generation
            && $this->localApplied?->phase === StateProtectedModeRuntime::PHASE_VERIFYING));
    }

    /** @param ?string $generation Occupied identity the current authority cannot release */
    private function noteUnknownRelease(?string $generation): void
    {
        $label = $generation ?? 'unknown generation';
        if ($label !== $this->unknownReleaseGeneration) {
            Logger::warning("Protected mode: node '{$this->selfNodeId}' remains closed without release evidence for '{$label}'");
            $this->unknownReleaseGeneration = $label;
        }
    }

    /**
     * @param FreezeIntent $intent Current authority's release evidence
     * @param ?PeerNodeSession $held Authority's session, or null when the leader publishes the evidence
     * @throws PeerTransportException When the local applied fact cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     * @throws RtActionsCollectionNameNullException When the protected-mode collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     */
    private function applyRelease(FreezeIntent $intent, ?PeerNodeSession $held): void
    {
        $view = $this->runtimeView();
        if ($view === null || $this->rosterStopping || $this->rosterResuming || $this->localDatabaseWork !== null) {
            return;
        }
        $generation = $view->freezeId ?? $this->localLiftGeneration;
        $occupied = $view->phase !== StateProtectedModeRuntime::PHASE_INACTIVE;
        if ($generation === null || !$intent->allowsRelease($generation)) {
            if ($occupied) {
                $this->noteUnknownRelease($generation);
            }
            return;
        }
        $this->unknownReleaseGeneration = null;
        $work = $this->slaveSyncLocalWork ??= new ProtectedModeCatchUpWork();
        if (!$this->isLocalWorkCurrent($held, $intent, $work)) {
            return;
        }
        if ($occupied) {
            $full = $view->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE;
            if ($full && !$this->hasVerifiedFullFreeze($generation) && ($held !== null || $generation !== $this->locallyLedFullGeneration)
                && !$this->completeDatabaseCatchUp($held, $intent, $work)) {
                return;
            }
            if ($held === null && $full && $view->phase !== StateProtectedModeRuntime::PHASE_DEACTIVATING) {
                $this->executor->enterDeactivating();
            }
            $this->beginLift($held, $intent, $work, $generation, $full);
        }
        if (!$this->rosterResuming && $this->localLiftGeneration === $generation
            && $this->phaseIs(StateProtectedModeRuntime::PHASE_INACTIVE) && $this->isLocalWorkCurrent($held, $intent, $work)) {
            $this->localLiftGeneration = null;
            $this->executor->finishLift();
            if ($this->isLocalWorkCurrent($held, $intent, $work) && $this->phaseIs(StateProtectedModeRuntime::PHASE_INACTIVE)) {
                $this->publishApplied($generation, StateProtectedModeRuntime::PHASE_INACTIVE, false);
            }
        }
    }

    /**
     * @param ?PeerNodeSession $held Authority for the effect, or null when led here
     * @param FreezeIntent $intent Exact accepted release
     * @param ProtectedModeCatchUpWork $work Local attempt authorizing the terminal write
     * @param string $generation Explicitly released generation
     * @param bool $full Whether the local freeze owes a physical roster resume
     * @throws EnvException When current leadership cannot be read
     * @throws RtActionsCollectionNameNullException When the protected-mode collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     */
    private function beginLift(
        ?PeerNodeSession $held,
        FreezeIntent $intent,
        ProtectedModeCatchUpWork $work,
        string $generation,
        bool $full,
    ): void {
        if ($this->runtimeView()?->freezeId !== $generation || !$this->isLocalWorkCurrent($held, $intent, $work)) {
            return;
        }
        $this->executor->enterInactive(
            fn (): bool => $this->isLocalWorkCurrent($held, $intent, $work),
            function () use ($generation, $full, $held): void {
                if ($held === null) {
                    $this->activeFreeze = null;
                }
                $this->localLiftGeneration = $generation;
                $this->installedSlaveWindow = null;
                $this->rosterResuming = $full;
                $this->fullWindowNotificationGeneration = null;
                $this->refreshLocalFreshness();
                $this->noteOrchestrationChanged();
                $this->noteSlaveSyncChanged();
            },
        );
    }

    /**
     * @param PeerNodeSession $held Exact candidate ready session
     * @param FreezeIntent $intent Current accepted decision
     * @throws EnvException When current authority cannot be read
     * @throws PeerTransportException When the ready reply declares an invalid delivery class
     */
    private function relayReady(PeerNodeSession $held, FreezeIntent $intent): void
    {
        $target = $intent->target;
        if (!$this->isClosedReadyTarget($target, $this->pendingEnable?->entryMode) || $held !== $this->requestSession
            || $intent->term !== $this->requestTerm || $this->readyGeneration !== $target->descriptor->freezeId
            || $this->localApplied?->freezeId !== $this->readyGeneration || $this->localApplied?->phase !== $target->phase
            || !$this->localApplied->barrierReady || $this->readAuthority($held) !== $intent) {
            return;
        }
        $reply = $this->pendingEnableReply;
        $ready = new PeerProtectedModeReadyDTO($this->readyGeneration);
        $this->clearEnableRequest();
        if ($reply === null) {
            $this->executor->notifyInitiatorReady();
        } else {
            $reply->done($ready, $this->readyAdmission($intent, $held));
        }
    }

    /**
     * @param FreezeIntent $ready Decision that earned this IPC reply
     * @param ?PeerNodeSession $held Original authority session, or null for a locally led freeze
     * @return Closure(): bool Admission for the same closed and locally applied freeze at the IPC write turn
     */
    private function readyAdmission(FreezeIntent $ready, ?PeerNodeSession $held): Closure
    {
        $epoch = $this->windowAuthorityEpoch;
        $term = $ready->term;
        $mode = $ready->target?->entryMode;
        $descriptor = $ready->target?->descriptor;
        return function () use ($epoch, $term, $mode, $descriptor, $held): bool {
            if ($this->slaveSyncDraining || $this->windowAuthorityEpoch !== $epoch) {
                return false;
            }
            $current = $held === null ? $this->leaderIntent : $this->readAuthority($held);
            $target = $current?->target;
            $view = $this->runtimeView();
            return $descriptor?->freezeId !== null && $current?->term === $term
                && !$this->circleWriteFailed($held, $current)
                && ($held !== null || $this->ownsIntent($current))
                && $this->isClosedReadyTarget($target, $mode) && $target->descriptor == $descriptor
                && $this->localApplied?->freezeId === $descriptor->freezeId
                && $this->localApplied->phase === $target->phase && $this->localApplied->barrierReady
                && $view?->phase === $target->phase && $view->entryMode === $mode
                && $view->freezeId === $descriptor->freezeId && $view->freezeAttemptId === $descriptor->freezeAttemptId;
        };
    }

    /**
     * @param ProtectedModeRuntime $view Runtime row owning the currently installed window rights
     * @return FreezeWindowSnapshot Existing hashed rights
     * @throws PeerTransportException When the rights cannot be represented on the wire
     */
    private function windowFromRow(ProtectedModeRuntime $view): FreezeWindowSnapshot
    {
        return new FreezeWindowSnapshot(
            $view->passHashes,
            $view->admittedSessionTokenHashes,
            $view->circleNamedCount,
            $view->circleSessionTokenHashes,
        );
    }

    /**
     * @param string $nodeId Node having missed the barrier or its catch-up deadline
     * @param ?NodeRole $role Node role when known
     * @param string $generation Generation the warning concerns
     * @param string $phase Requested phase
     * @param string $reason Current protected-mode warning reason
     * @param ?string $operation Operation protected by the affected generation
     * @throws EnvException When the timeout setting is unavailable
     */
    private function warnCatchUp(string $nodeId, ?NodeRole $role, string $generation, string $phase, string $reason, ?string $operation): void
    {
        Logger::warning("Protected mode: node '{$nodeId}' generation '{$generation}' phase '{$phase}': {$reason}");
        if ($role !== NodeRole::Slave) {
            return;
        }
        try {
            $nodeName = Hilos::$cluster?->registry()->node($nodeId)?->name;
        } catch (ClusterConfigurationException|ClusterDisabledException $exception) {
            Logger::warning('Protected mode: the slave warning cannot resolve a node name: ' . $exception->getMessage());
            $nodeName = null;
        }
        $delivery = new ProtectedModeAlertNotifier()->slaveAlertDelivery([
            ProtectedModeSlaveAlertMailTemplate::PARAM_NODE_ID => $nodeId,
            ProtectedModeSlaveAlertMailTemplate::PARAM_NODE_NAME => $nodeName,
            ProtectedModeSlaveAlertMailTemplate::PARAM_OPERATION => $operation ?? 'No protected operation',
            ProtectedModeSlaveAlertMailTemplate::PARAM_PHASE => $phase,
            ProtectedModeSlaveAlertMailTemplate::PARAM_REASON => $reason,
            ProtectedModeSlaveAlertMailTemplate::PARAM_TIMEOUT_SECONDS => $this->slaveSyncTimeoutSeconds(),
        ]);
        if ($delivery === null) {
            return;
        }
        if ($this->slaveSyncLoop !== null) {
            $this->diagnosticWork->enqueue($delivery);
        } else {
            foreach ($delivery as $_) {
            }
        }
    }


    /**
     * Resolves the protected-mode runtime singleton, or null when this process holds no runtime state.
     *
     * Mirrors {@see StandaloneProtectedMode::runtimeView()} instead of sharing a helper with it: the
     * two read the same row to gate different entries - a single-node freeze that completes in one
     * tick against a leader round that commits followers - so what matches is the value, not the
     * context. Null is never a project opting out: the framework mounts this row for every project
     * that has an RT context at all.
     *
     * @return ?ProtectedModeRuntime Runtime singleton view, or null when runtime state is unavailable
     */
    private function runtimeView(): ?ProtectedModeRuntime
    {
        return Hilos::$rt?->hilosProtectedModeRuntime;
    }
}
