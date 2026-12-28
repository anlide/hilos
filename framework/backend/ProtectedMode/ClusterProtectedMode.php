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
use Hilos\Core\Exception\LogicException as FrameworkLogicException;
use Hilos\Cluster\Exception\ClusterConfigurationException;
use Hilos\Cluster\Exception\ClusterDisabledException;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeReadyDTO;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Topic\FreezeApplied;
use Hilos\Cluster\Peer\Topic\FreezeBarrierRoster;
use Hilos\Cluster\Peer\Topic\FreezeCircle;
use Hilos\Cluster\Peer\Topic\FreezeGeneration;
use Hilos\Cluster\Peer\Topic\FreezeIntent;
use Hilos\Cluster\Peer\Topic\FreezeIntentPosition;
use Hilos\Cluster\Peer\Topic\FreezePayloadRetirement;
use Hilos\Cluster\Peer\Topic\FreezePreparedDescriptor;
use Hilos\Cluster\Peer\Topic\FreezeProgress;
use Hilos\Cluster\Peer\Topic\FreezeProgressSeen;
use Hilos\Cluster\Peer\Topic\FreezeReleaseEvidence;
use Hilos\Cluster\Peer\Topic\FreezeScannedText;
use Hilos\Cluster\Peer\Topic\FreezeStringIndex;
use Hilos\Cluster\Peer\Topic\FreezeTarget;
use Hilos\Cluster\Peer\Topic\FreezeWindow;
use Hilos\Cluster\Peer\Topic\FreezeWindowAdmission;
use Hilos\Cluster\Peer\Topic\FreezeWindowFactLog;
use Hilos\Cluster\Peer\Topic\FreezeWindowInitiator;
use Hilos\Cluster\Peer\Topic\FreezeWindowInput;
use Hilos\Constants\EnvConstants;
use Hilos\Database\DTO\ReHydrateVerdict;
use Hilos\Mail\Template\ProtectedModeSlaveAlertMailTemplate;
use Hilos\Cluster\Placement\AgentLocationKind;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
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
use Hilos\ProtectedMode\DTO\ProtectedModeWindowSignalData;
use Hilos\ProtectedMode\Exception\ProtectedModeException;
use Hilos\ProtectedMode\ProtectedModeRefusalCopy;
use Hilos\Runtime\Exception\Actions\RtActionsCollectionNameNullException;
use Hilos\Runtime\Exception\RtWriteBackpressureException;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Runtime\Row\RtRowPage;
use Hilos\Runtime\RtPreparedDraft;
use Hilos\Runtime\RtRowValues;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\View\Item\ProtectedModeRuntime;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\Worker\WorkerCircleWork;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Utils\Logger;
use Hilos\Utils\Helpers\RandomHelper;
use LogicException;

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
    private const int SHORT_RUNTIME_TEXT_BYTES = 128;

    /** Bytes of collision-resistant identity for a progress assignment, which grants no access. */
    private const int PROGRESS_EPOCH_BYTES = 16;

    private const int SYNC_REQUESTS_PER_STEP = FreezeDispatchBudget::STEPS;

    private const int DIAGNOSTIC_CATCH_UP_STEPS = 2;

    /** Window wait bucket outside the nonnegative notice positions. */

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
     * Selected nodes whose local effect is still outstanding, including this node
     * during a full freeze until its roster stops ({@see onRosterStopped()}).
     */
    private ?FreezeBarrierRoster $pendingRoster = null;

    /** Process-local revision of the pending set visible to diagnostics. */
    private int $pendingNodesRevision = 0;

    /** Published participants of this leader's round, or null outside a round. */
    private ?FreezeBarrierRoster $quiesceRoster = null;

    private ?ProtectedModeRosterAdmissions $lateFullPeers = null;

    /** @var ?Generator<int, int, ?bool, ?FreezeBarrierRoster> Preparation of the next open full publication */
    private ?Generator $rosterExtension = null;

    /** @var bool True once the current barrier closes */
    private bool $active = false;

    /** Exact session to answer for a remote enable. */
    private ?PeerNodeSession $readySession = null;

    /** Answer owned by the exact peer request awaiting this barrier. */
    private ?PeerRequestReply $leaderReadyReply = null;

    /** Term in which the leader accepted the enable that still awaits ready. */
    private ?int $readyTerm = null;

    /** @var WeakMap<PeerNodeSession, true> Sessions still able to deliver an enable reply */
    private readonly WeakMap $enableReplies;

    private ?ProtectedModeEnableSignalData $pendingEnable = null;

    private ?PeerRequestReply $pendingEnableReply = null;

    private ?PeerNodeSession $requestSession = null;

    private ?int $requestTerm = null;

    private ?FreezePreparedDescriptor $readyDescriptor = null;

    private ?FreezeIntent $leaderIntent = null;

    private ?FreezeLeaderRound $leaderRound = null;

    private ?FreezeIntent $leaderBarrierIntent = null;

    /** @var ?Generator<int, int, mixed, ?PreparedFreezeWrite> Phase and file at the end of the exact full barrier */
    private ?Generator $leaderBarrierWrite = null;

    private ?FreezeLeaderRelease $leaderRelease = null;

    /** Latest checked decision and explicit releases retained across authority changes. */
    private ?FreezeIntent $knownIntent = null;

    /** Publication that supplied the retained target, before local release histories were combined. */
    private ?FreezeIntent $knownTargetSource = null;

    /** @var SplQueue<FreezeDecisionPreparation> Fully accepted decisions awaiting local history reconciliation */
    private SplQueue $acceptedDecisions;

    /** @var ?WeakReference<FreezeIntent> Latest exact peer copy retained for reconciliation */
    private ?WeakReference $capturedDecision = null;

    /** @var ?WeakReference<PeerNodeSession> Authority session that supplied the captured decision */
    private ?WeakReference $capturedDecisionSession = null;

    /** The last reconciled peer target names a generation already released in accepted history. */
    private bool $reconciledTargetReleased = false;

    /** @var ?WeakReference<FreezeDecisionPreparation> Latest pending decision outside the installed local basis */
    private ?WeakReference $pendingDecisionBasisChange = null;

    /** @var WeakMap<FreezePreparedDescriptor, FreezePreparedDescriptor> Exact equality to a previously installed descriptor */
    private readonly WeakMap $descriptorBases;

    /** @var ?Generator<int, int, mixed, bool> Exact pending comparison of a separately accepted descriptor */
    private ?Generator $descriptorComparison = null;
    private ?FreezePreparedDescriptor $comparedDescriptor = null;
    private ?FreezePreparedDescriptor $comparedBasis = null;
    private ?bool $descriptorComparisonResult = null;

    /** Complete open full roster known only by the leader that selected it. */
    private ?FreezeBarrierRoster $ownedOpenFullRoster = null;

    /** Inherited decision awaiting this leader's local effect before publication. */
    private ?FreezeIntent $promotionIntent = null;
    /** @var ?Generator<int, int, mixed, array{FreezeTarget, FreezeIntent}|false|null> Inherited target and its source publication */
    private ?Generator $promotionProof = null;
    private ?int $promotionProofTerm = null;

    /** @var ?Generator<int, int, mixed, bool> Reads the standing descriptor before promotion can use it */
    private ?Generator $standingFreezeRead = null;

    /** @var SplQueue<array{ProtectedModeDisableSignalData, ?WeakReference, ?WeakReference<PeerNodeSession>, ?PeerRequestReply, ?int}> */
    private SplQueue $standingDisables;

    /** @var ?Generator<int, int> Paid visits to standing disable requests before promotion */
    private ?Generator $standingDisableWalk = null;

    /** Full generation entered under this node's uninterrupted authority. */
    private ?string $locallyLedFullGeneration = null;

    private ?FreezeApplied $localApplied = null;

    /** Prepared descriptor already written by a local transition. */
    private ?FreezePreparedDescriptor $installedDescriptor = null;

    /** Local row identity that still carries the prepared native generation. */
    private ?RtRowValues $installedGeneration = null;

    /** The last descriptor installed or confirmed on this master, including a match after restart. */
    private ?FreezePreparedDescriptor $observedDescriptor = null;

    /** A returning issuer can have consecutive ordinals on either side of another leader's import. */
    private ?int $observedTerm = null;

    /** @var ?array{WeakReference, ?WeakReference} Mounted row and generation of that observation */
    private ?array $observedBasis = null;

    /** @var ?WeakReference<object> Immutable RT root of a read generation */
    private ?WeakReference $readGenerationRoot = null;

    private ?string $readGeneration = null;

    /** @var ?Generator<int, int, mixed, ?string> Catch-up reading the earlier installed generation */
    private ?Generator $generationRead = null;

    /** @var ?WeakReference<object> Basis of the retained catch-up read */
    private ?WeakReference $generationReadRoot = null;

    /** @var ?WeakReference<object> Installed root that established the last local applied fact */
    private ?WeakReference $localAppliedGeneration = null;

    /** @var WeakMap<FreezeApplied, array{WeakReference<FreezePreparedDescriptor>, bool}> Paid peer generation comparisons */
    private readonly WeakMap $peerAppliedGenerations;

    /** @var ?WeakReference<object> Live RT basis of the latest generation comparison */
    private ?WeakReference $generationCheckRoot = null;

    private ?FreezePreparedDescriptor $generationCheckTarget = null;

    /** @var ?Generator<int, int, mixed, bool> Installed generation compared against a separate accepted value */
    private ?Generator $generationCheck = null;

    /** @var ?WeakReference<object> Immutable installed initiator type being checked */
    private ?WeakReference $initiatorCheckRoot = null;

    private ?FreezePreparedDescriptor $initiatorCheckTarget = null;

    /** @var ?Generator<int, int, mixed, bool> Comparison of the installed and proposed initiator type */
    private ?Generator $initiatorCheck = null;

    /** Last slave window snapshot installed for the local verifying generation. */

    /** Generation removed from RT, awaiting local completion and publication. */
    private ?string $localLiftGeneration = null;

    /** Whether that generation was a direct verification window. */
    private bool $localLiftWasDirect = false;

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

    /** @var SplQueue<Generator<int, ?int>> Detached diagnostic state and pending diagnostic mail */
    private SplQueue $diagnosticWork;

    /** @var ?Generator<int, void> Finite cohort for the current outgoing pass */
    private ?Generator $slaveSyncScan = null;

    /** @var array<string, true> Selected peers whose current fact has not confirmed the target */
    private array $scanPending = [];

    /** @var list<string> Pending ids in the scan's original order */
    private array $scanPendingOrder = [];

    private bool $scanPendingChanged = false;

    private float $slaveSyncNow = 0.0;

    private ?float $slaveSyncNextDeadline = null;

    private bool $slaveSyncAdvancing = false;

    private ?FreezeIntent $acceptedIntent = null;

    private ?PeerNodeSession $acceptedSession = null;

    private ?FreezeTarget $workTarget = null;

    /** @var ?Generator<int, int, mixed, ?FreezeWindowReduction> Leader's current pass over cumulative inputs */
    private ?Generator $windowReduction = null;

    private bool $windowReductionDirty = false;

    /** A changed contribution can share a turn with an unfinished applied scan. */
    private bool $windowInputPending = false;

    /** The reduction whose local progress mark is waiting for ordinary RT room. */
    private ?FreezeWindowReduction $windowProgressMarkWait = null;

    /** One local epoch publication or revocation at a time. */
    private readonly stdClass $windowEpochWrite;

    /** Identity of the source copies and placement used by a prepared reduction. */
    private stdClass $windowReductionEpoch;

    /** Identity changes on authority loss, including temporary loss of quorum in the same term. */
    private stdClass $windowAuthorityEpoch;

    /** The leader's volatile assignment, tied to the exact writer and placed source. */
    private ?FreezeWindowProgressPath $windowProgressPath = null;

    /** Last follower assignment observed, retained across interruptions so a replay cannot reinstall it. */
    private ?string $observedProgressEpoch = null;

    /** @var ?WeakReference<PeerLink> Authority writer under which the follower accepted the assignment */
    private ?WeakReference $observedProgressWriter = null;

    private ?FreezeIntent $localWindowEffectIntent = null;

    /** @var ?WeakReference<FreezeIntent> Last intent fully applied in this window */
    private ?WeakReference $appliedWindowIntent = null;

    /** @var ?WeakReference<RtRowPage> Admission list already offered to local worker RT streams */
    private ?WeakReference $streamedWindowAdmissions = null;

    /** @var array<int, SplQueue<array{Closure(): void, int}>> Waiting reassessments by admitted session */
    private array $windowReassessmentWaits = [];

    private readonly PeerWindowAdmissionWaits $peerWindowAdmissionWaits;

    /** @var ?Generator<int, ?int> Cursor of the exact accepted window's remaining local effects */
    private ?Generator $localWindowEffects = null;

    private ?string $openedAcceptedWindow = null;

    private ?string $installedAcceptedCircle = null;

    private ?FreezeCircle $installedWindowCircle = null;

    /** @var ?FreezeWindowFactLog<string> Locally issued codes for the current generation */
    private ?FreezeWindowFactLog $localPassFacts = null;

    /** @var ?FreezeWindowFactLog<FreezeWindowAdmission> Distinct local code and session proofs in arrival order */
    private ?FreezeWindowFactLog $localAdmissionFacts = null;

    /** @var ?Generator<int, int, mixed, RtPreparedDraft|RtRowValues> Prepared photograph and its local RT write */
    private ?Generator $windowCirclePreparation = null;

    private ?FreezeWindowLocalHashes $installedWindowPasses = null;

    private ?FreezeWindowLocalHashes $installedWindowAdmissions = null;

    /** @var ?Generator<int, int> Work on the local 101 queue independent of its peer authority */
    private ?Generator $localAdmissionWork = null;

    /** Number of circle members considered for notification in the installed photograph. */
    private int $circleNoticeIndex = 0;

    /** Generation of this master's earned admissions and already queued notices. */
    private ?string $localWindowGeneration = null;

    /** Applied prefix of the local topic's cumulative 101 admissions. */
    private int $localAdmissionIndex = 0;

    /** @var array<int, FreezeWindowSessionNotice> Notification obligations of this generation */
    private array $notifiedWindowSessions = [];
    private ?FreezeStringIndex $windowNoticeKeys = null;
    private int $nextWindowNotice = 0;

    private bool $announcedWindowPass = false;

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

    /** @var WeakMap<object, object> Exact local writes waiting for ordinary RT capacity */
    private readonly WeakMap $rtWaits;

    /**
     * @param string $selfNodeId Id of the node this coordinator runs on
     * @param ProtectedModeMesh $mesh Outbound peer port for the freeze frames
     * @param ProtectedModeExecutor $executor Local-node port that writes the phase and stops agents
     * @param ?WorkerCircleWork $rtWork Common wake for this master's ordinary RT FIFO
     * @param ?Closure(bool): void $reportFreshness Publishes this master's RT freshness verdict for its workers
     */
    public function __construct(
        string $selfNodeId,
        ProtectedModeMesh $mesh,
        ProtectedModeExecutor $executor,
        private readonly ?WorkerCircleWork $rtWork = null,
        private readonly ?Closure $reportFreshness = null,
    ) {
        $this->selfNodeId = $selfNodeId;
        $this->mesh = $mesh;
        $this->executor = $executor;
        $this->generations = new FreezeGeneration();
        $this->enableReplies = new WeakMap();
        $this->rtWaits = new WeakMap();
        $this->windowEpochWrite = new stdClass();
        $this->catchUpPeers = new ProtectedModeCatchUpPeers();
        $this->replacementProofs = new SplQueue();
        $this->acceptedDecisions = new SplQueue();
        $this->standingDisables = new SplQueue();
        $this->descriptorBases = new WeakMap();
        $this->peerAppliedGenerations = new WeakMap();
        $this->diagnosticWork = new SplQueue();
        $this->peerWindowAdmissionWaits = new PeerWindowAdmissionWaits();
        $this->windowAuthorityEpoch = new stdClass();
        $this->windowReductionEpoch = new stdClass();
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

    /**
     * @param bool $windowChanged Whether only window input changed
     * @param bool $revoked Whether a source lost its copy or path during the current reduction
     */
    public function onFreezeTopicChanged(bool $windowChanged = false, bool $revoked = false): void
    {
        $this->revokeLostWindowWriter();
        if ($revoked) {
            $this->discardEndedLeaderRequests();
            $this->windowReductionEpoch = new stdClass();
            $this->windowReduction = null;
            $this->changeWake?->__invoke();
        }
        if ($windowChanged || $revoked) {
            $this->windowReductionDirty = true;
            $this->wakePeerWindowAdmissions();
        }
        if ($windowChanged && !$revoked) {
            if ($this->isLeader) {
                $this->windowInputPending = true;
                $this->wakeSlaveSync();
            }
            return;
        }
        $this->refreshLocalFreshness();
        $this->noteSlaveSyncChanged();
    }

    /**
     * @param PeerNodeSession $held Exact source of the accepted snapshot or change
     * @param FreezeIntent $intent Complete intent installed in the fresh peer copy
     * @throws EnvException When current leadership cannot be read
     */
    public function onFreezeIntentAccepted(PeerNodeSession $held, FreezeIntent $intent): void
    {
        if (!$this->slaveSyncDraining && $this->readAuthority($held) === $intent) {
            $this->captureDecision($held, $intent);
        }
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
        $longGeneration = strlen($fact->freezeId) > FreezePayloadRetirement::BYTES_PER_STEP;
        if ($fact->phase === StateProtectedModeRuntime::PHASE_INACTIVE) {
            if ($longGeneration && !$this->slaveSyncDraining) {
                $this->replacementProofs->enqueue($this->proveAcceptedTerminal($peer, $intent, $fact->freezeId));
            } elseif ($intent->target?->descriptor->freezeId !== $fact->freezeId && $intent->allowsRelease($fact->freezeId)) {
                $peer->settle($fact->freezeId);
            }
            return;
        }
        $target = $intent->target;
        if (!$this->slaveSyncDraining && $target !== null && $intent->releases->hasReleases()
            && ($longGeneration || !$intent->allowsRelease($fact->freezeId))) {
            $proof = $this->walkReplacementProof($peer, $intent->term, $intent->releases, $target, $fact, $peer->boundary(), $longGeneration);
            // Enter the effect-free first yield so revocation before the first visit still runs cleanup.
            $proof->current();
            $this->replacementProofs->enqueue($proof);
        }
    }

    /**
     * @param ProtectedModeCatchUpPeer $peer Original observer which accepted this terminal fact
     * @param FreezeIntent $intent Exact decision at acceptance
     * @param string $generation Released generation reported by the peer
     * @return Generator<int, int> Paid terminal proof and settlement under the same leadership
     * @throws EnvException When current leadership cannot be read
     */
    private function proveAcceptedTerminal(ProtectedModeCatchUpPeer $peer, FreezeIntent $intent, string $generation): Generator
    {
        $occupied = $intent->target?->descriptor->freezeId;
        if ($occupied !== null && (yield from FreezeScannedText::equal($occupied, $generation))) {
            return;
        }
        if ((yield from $intent->releases->provesRelease($generation)) && $this->holdsFreezeTerm($intent->term)
            && $this->catchUpPeers->peer($peer->id) === $peer) {
            $peer->settle($generation);
        }
    }

    /**
     * @param ProtectedModeCatchUpPeer $peer Original observer in this authority's book
     * @param int $term Authority verified when the fact was accepted
     * @param FreezeReleaseEvidence $releases Release evidence when the fact was accepted
     * @param ?FreezeTarget $target Target carrying the potential replacement
     * @param FreezeApplied $fact Applied fact received independently from the decision
     * @param string $boundary Last admission existing when the fact was accepted
     * @param bool $checkSuccessor Whether the cursor still owes a long comparison of the successor itself
     * @return Generator<int, ?int> Paid lookup and comparison of each still-live original obligation
     * @throws EnvException When current leadership cannot be read
     */
    private function walkReplacementProof(
        ProtectedModeCatchUpPeer $peer,
        int $term,
        FreezeReleaseEvidence $releases,
        ?FreezeTarget $target,
        FreezeApplied $fact,
        string $boundary,
        bool $checkSuccessor,
    ): Generator {
        $cursor = '';
        try {
            yield;
            $same = yield from $this->peerFactMatchesGeneration($target, $fact);
            if (!$this->appliedCatchUpTargetMatches($target, $fact, $same)
                || !$this->holdsFreezeTerm($term) || $this->catchUpPeers->peer($peer->id) !== $peer) {
                return;
            }
            $successor = $target->descriptor->freezeId;
            if ($checkSuccessor && (yield from $releases->provesRelease($successor))) {
                return;
            }
            while ($this->holdsFreezeTerm($term) && $this->catchUpPeers->peer($peer->id) === $peer
                && ($generation = $peer->next($cursor)) !== null && strcmp($generation->position, $boundary) <= 0) {
                $cursor = $generation->position;
                $released = !(yield from FreezeScannedText::equal($generation->id, $successor))
                    && (yield from $releases->provesRelease($generation->id));
                if (!$this->holdsFreezeTerm($term) || $this->catchUpPeers->peer($peer->id) !== $peer) {
                    return;
                }
                if ($released && $peer->generation($generation->id) === $generation) {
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
            $peer = $this->catchUpPeers->remember($held->nodeId, $held->identity?->role);
            $knownGeneration = $peer->generation($intent->generation) !== null;
            $peer->remember($intent->generation, $intent->operation);
            if (!$knownGeneration) {
                $this->noteSlaveSyncChanged();
                return;
            }
        }
        $this->wakeSlaveSync();
    }

    /** @param PeerNodeSession $held Peer admitted on a fresh or resumed session */
    public function onFreezeSessionReady(PeerNodeSession $held): void
    {
        if ($this->slaveSyncDraining) {
            return;
        }
        $this->revokeLostWindowWriter();
        $this->windowReductionDirty = true;
        if ($this->isLeader) {
            $this->catchUpPeers->remember($held->nodeId, $held->identity?->role);
            $round = $this->leaderRound;
            if ($round?->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE && $held->identity?->role === NodeRole::Slave
                && $this->mesh->workingFreezeSession($held->nodeId) === $held) {
                $this->lateFullPeers ??= new ProtectedModeRosterAdmissions($round->freeze->freezeId);
                $this->lateFullPeers->admit($held->nodeId);
            }
            $roster = $this->quiesceRoster ?? $this->ownedOpenFullRoster;
            $target = $this->quiesceRoster === null ? $this->knownIntent?->target : $this->leaderIntent?->target;
            if ($held->identity?->role === NodeRole::Slave && !$this->active && $roster !== null
                && $target?->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE && !$target->barrierClosed
                && !$roster->contains($held->nodeId) && $this->mesh->workingFreezeSession($held->nodeId) === $held
                && $this->installedGenerationMatches($this->runtimeView(), $target->preparedDescriptor) === true) {
                $this->lateFullPeers ??= new ProtectedModeRosterAdmissions($target->descriptor->freezeId);
                $this->lateFullPeers->admit($held->nodeId);
            }
        }
        $this->noteSlaveSyncChanged();
    }

    /**
     * @param ?string $agentId Address whose placement changed, or null when the placement basis changed
     * @throws EnvException When the placement or leadership configuration cannot be read
     */
    public function onWindowInitiatorPlacementChanged(?string $agentId): void
    {
        $target = $this->isLeader ? $this->leaderIntent?->target : $this->workTarget;
        if ($target === null || ($agentId !== null
            && $agentId !== self::agentLabel($target->descriptor->initiatorAgentType, $target->descriptor->initiatorAgentIndex))) {
            return;
        }
        $source = $this->currentWindowInitiator($target);
        if ($this->windowProgressPath !== null && ($source === null || !$this->windowProgressPath->source->samePath($source))) {
            $this->windowProgressPath = null;
        }
        if ($source === null || $source->session !== null) {
            $this->observedProgressWriter = null;
        }
        $this->windowReductionEpoch = new stdClass();
        $this->windowReduction = null;
        $this->windowReductionDirty = true;
        $this->noteSlaveSyncChanged();
    }

    /** Invalidates a displaced writer before a resumed route can supply its replay. */
    private function revokeLostWindowWriter(): void
    {
        $source = $this->windowProgressPath?->source;
        if ($source?->session !== null && ($source->writer !== $source->session->writer()
            || $this->mesh->workingFreezeSession($source->nodeId) !== $source->session
            || $this->mesh->freezePicture($source->session) === null)) {
            $this->windowProgressPath = null;
            $this->windowReductionDirty = true;
        }
        $writer = $this->observedProgressWriter?->get();
        $held = $this->acceptedSession;
        if ($this->observedProgressWriter !== null
            && ($writer === null || $held?->writer() !== $writer || $this->mesh->freezePicture($held)?->intent === null)) {
            $this->observedProgressWriter = null;
            $this->noteSlaveSyncChanged();
        }
    }

    /**
     * @param int $now Explicit time observation for the deterministic state-machine fixture
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     * @throws RtActionsCollectionNameNullException When the protected-mode collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     * @throws EventLoopException When the native deadline or local roster work cannot be scheduled
     * @throws HilosException When an accepted window's runtime update cannot be prepared
     * @throws InvalidArgumentException When an accepted window's runtime sync cannot be named
     */
    public function tickSlaveSync(int $now): void
    {
        try {
            if ($this->slaveSyncDraining) {
                $this->advanceDiagnosticWork(self::SYNC_REQUESTS_PER_STEP);
            } elseif ($this->isLeader) {
                $this->advanceSlaveSyncRequests($now);
            } else {
                $this->advanceSlaveSync();
            }
        } catch (LogicException $failure) {
            throw new FrameworkLogicException($failure->getMessage(), previous: $failure);
        }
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
        $this->discardLeaderChanges();
        $this->standingFreezeRead = null;
        $this->retireStandingDisables();
        $this->cancelLocalRtWait($this->windowEpochWrite);
        if (!$this->acceptedDecisions->isEmpty()) {
            $this->queueDiagnosticRetirement(self::retireEntries($this->acceptedDecisions));
            $this->acceptedDecisions = new SplQueue();
        }
        $this->windowReduction = null;
        $this->windowProgressPath = null;
        $this->forgetLocalWindowEffects();
        $this->retireInstalledWindowIndexes();
        $this->wakeWindowReassessments();
        $this->reportFreshness?->__invoke(false);
        $this->retireLeaderReady();
        $this->slaveSyncTimer?->close();
        $this->slaveSyncTimer = null;
        $this->replaceLocalCatchUpWork();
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
     * @return ?Generator<int, ?int> Cursor transferring the already accepted queue in order
     */
    public function retireSlaveSync(): ?Generator
    {
        $this->slaveSyncDraining = true;
        $this->discardLeaderChanges();
        $this->standingFreezeRead = null;
        $this->retireStandingDisables();
        $this->cancelLocalRtWait($this->windowEpochWrite);
        if (!$this->acceptedDecisions->isEmpty()) {
            $this->queueDiagnosticRetirement(self::retireEntries($this->acceptedDecisions));
            $this->acceptedDecisions = new SplQueue();
        }
        $this->windowReduction = null;
        $this->windowProgressPath = null;
        $this->forgetLocalWindowEffects();
        $this->retireInstalledWindowIndexes();
        $this->wakeWindowReassessments();
        FreezePayloadRetirement::setOwnerAvailable($this->deferFreezeRelease, false);
        $this->replaceLocalCatchUpWork();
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
        $this->wakeSlaveSync();
    }

    /** Schedules work without invalidating the current observation of applied facts. */
    private function wakeSlaveSync(): void
    {
        if (!$this->slaveSyncDraining && $this->slaveSyncLoop !== null && !$this->slaveSyncContinuation && !$this->slaveSyncAdvancing) {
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

    /**
     * @param bool $includeQueued Whether a continuation in the native FIFO counts toward budget demand
     * @return bool Finite unfinished work, never request or target occupancy by itself
     */
    public function hasSlaveSyncReadyWork(bool $includeQueued = false): bool
    {
        return $this->slaveSyncReady || ($includeQueued && $this->slaveSyncContinuation);
    }

    /**
     * Native callbacks only cue this existing guarded peer phase.
     *
     * @param ?float $monotonicNow Process time in seconds, current clock by default
     * @param ?RtWorkBudget $budget Shared freeze allowance from the guarded peer phase
     * @throws EventLoopException When the nearest original deadline cannot be armed
     * @throws EnvException When leadership or timeout configuration is invalid
     * @throws PeerTransportException When a snapshot or acknowledgement is invalid
     * @throws RtActionsCollectionNameNullException When the collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the freeze row
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws HilosException When an accepted window's runtime update cannot be prepared
     * @throws InvalidArgumentException When an accepted window's runtime sync cannot be named
     */
    public function dispatchSlaveSyncReady(?float $monotonicNow = null, ?RtWorkBudget $budget = null): void
    {
        if (!$this->slaveSyncReady || $this->slaveSyncContinuation || $this->slaveSyncLoop === null || $this->slaveSyncAdvancing) {
            return;
        }
        $this->slaveSyncReady = false;
        $this->slaveSyncWork?->cancel();
        $this->slaveSyncAdvancing = true;
        try {
            if ($this->slaveSyncDraining) {
                $this->advanceDiagnosticWork(self::SYNC_REQUESTS_PER_STEP, $budget);
                if (!$this->diagnosticWork->isEmpty()) {
                    $this->continueSlaveSync();
                }
            } elseif ($this->isLeader) {
                $monotonicNow ??= hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
                $this->advanceSlaveSyncRequests($monotonicNow, $budget);
            } else {
                $applyTarget = $this->slaveSyncDirty;
                $this->slaveSyncDirty = false;
                $this->advanceFollowerSync($applyTarget, $budget);
                if (!$this->slaveSyncContinuation && $this->slaveSyncDirty) {
                    $this->slaveSyncReady = true;
                    $this->slaveSyncWork?->markReady();
                }
            }
        } catch (LogicException $failure) {
            throw new FrameworkLogicException($failure->getMessage(), previous: $failure);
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
        return $this->pendingRoster()?->nodeIds ?? [];
    }

    /** @return int Revision of the pending set last published by this coordinator */
    public function pendingNodesRevision(): int
    {
        return $this->pendingNodesRevision;
    }

    /** @return WeakReference Exact link basis of the currently published pending result */
    public function watchdogLinkBasis(): WeakReference
    {
        return WeakReference::create($this->windowReductionEpoch);
    }

    /** @return ?FreezeBarrierRoster Published pending result owned by this leader */
    public function pendingRoster(): ?FreezeBarrierRoster
    {
        return $this->isLeader ? $this->pendingRoster : null;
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
        $this->discardLeaderChanges();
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
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     */
    public function requestEnable(ProtectedModeEnableSignalData $data, ?int $deadlineAtMs = null, ?PeerRequestReply $reply = null): void
    {
        $deadlineAtMs ??= $reply?->deadlineAtMs;
        if (self::requestExpired($deadlineAtMs, $reply)) {
            $reply?->expired();
            return;
        }
        if ($this->slaveSyncDraining) {
            $this->refuseEnable($this->selfNodeId, $data, $reply, DeliveryRefusalReason::NotLeader, ProtectedModeRefusalCopy::NO_LEADER);
            return;
        }
        if ($this->isLeader) {
            $this->onEnable($this->selfNodeId, $data, reply: $reply, deadlineAtMs: $deadlineAtMs);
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
        if ($this->readyDescriptor !== null && ($intent = $this->readAuthority($held)) !== null) {
            $this->clearRevokedReady($intent->target);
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
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     * @throws EventLoopException When the local work deadline cannot be scheduled
     */
    public function requestDisable(ProtectedModeDisableSignalData $data, ?int $deadlineAtMs = null, ?PeerRequestReply $reply = null): void
    {
        $deadlineAtMs ??= $reply?->deadlineAtMs;
        if (self::requestExpired($deadlineAtMs, $reply)) {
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
            $this->releaseFreeze($data, $term, reply: $reply, deadlineAtMs: $deadlineAtMs);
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

    /** @param ProtectedModeVerifySignalData $data Fact from the initiator's worker */
    public function requestVerify(ProtectedModeVerifySignalData $data): void
    {
        $this->acceptWindowContribution($data);
    }

    /** @param ProtectedModeProgressSignalData $data Fact from the initiator's worker */
    public function requestProgress(ProtectedModeProgressSignalData $data): void
    {
        $this->acceptWindowContribution($data);
    }

    /** @param ProtectedModePassSignalData $data Fact from the initiator's worker */
    public function requestPass(ProtectedModePassSignalData $data): void
    {
        $this->acceptWindowContribution($data);
    }

    /**
     * @param string $passHash Hash of the pass already matched on this master
     * @param string $sessionTokenHash Hash of the admitted browser session
     */
    public function requestAdmit(string $passHash, string $sessionTokenHash): void
    {
        $generation = $this->runtimeGeneration($this->runtimeView());
        if ($generation !== null) {
            $this->recordWindowAdmission($generation, $passHash, $sessionTokenHash);
        }
    }

    /** @param ProtectedModeCircleSignalData $data Fact from the initiator's worker */
    public function requestCircle(ProtectedModeCircleSignalData $data): void
    {
        $this->acceptWindowContribution($data);
    }

    /** @param ProtectedModeRefreezeSignalData $data Fact from the initiator's worker */
    public function requestRefreeze(ProtectedModeRefreezeSignalData $data): void
    {
        $this->acceptWindowContribution($data);
    }

    /**
     * @param ProtectedModeWindowSignalData $data Fact captured by the local initiator's worker
     * @return DeliveryOutcome Done when retained locally, Refused with HandlerFailed otherwise
     */
    public function acceptWindowContribution(ProtectedModeWindowSignalData $data): DeliveryOutcome
    {
        $generation = $data->freezeId;
        if ($generation === null || !$this->acceptsLocalWindowContribution($data)) {
            return DeliveryOutcome::Refused;
        }

        try {
            $local = $this->localWindowInputFor($generation);
            $initiator = $local?->initiator;
            if ($initiator !== null && ($initiator->agentType !== $data->initiatorAgentType
                || $initiator->agentIndex !== $data->initiatorAgentIndex)) {
                return DeliveryOutcome::Refused;
            }
            if ($data instanceof ProtectedModeCircleSignalData && $initiator?->circle !== null) {
                return $initiator->circle == new FreezeCircle($data->namedCount, $data->sessionTokenHashes)
                    ? DeliveryOutcome::Done : DeliveryOutcome::Refused;
            }
            $this->alignLocalWindowGeneration($generation);
            $next = $this->accumulateWindowInitiator($data, $initiator);
            if ($next !== $initiator) {
                $this->mesh->retainLocalFreezeWindowInput(new FreezeWindowInput($generation, $next, $local ?? []));
                if ($data instanceof ProtectedModeCircleSignalData) {
                    $this->wakeSlaveSync();
                }
            }
            return DeliveryOutcome::Done;
        } catch (PeerTransportException|RandomException) {
            return DeliveryOutcome::Refused;
        }
    }

    /**
     * @param WorkerCirclePhoto $photo Validated photograph received on the local initiator's IPC
     * @param ?FreezeCircle $compared Existing photograph used as the comparison basis
     * @param bool $equal Whether the comparison found the same photograph
     * @return DeliveryOutcome Local acceptance of the contribution in the current generation
     */
    public function acceptWorkerCircle(WorkerCirclePhoto $photo, ?FreezeCircle $compared, bool $equal): DeliveryOutcome
    {
        $generation = $photo->freezeId;
        if ($generation === null || !$this->acceptsLocalWindowContribution($photo)) {
            return DeliveryOutcome::Refused;
        }

        $local = $this->localWindowInputFor($generation);
        $initiator = $local?->initiator;
        if ($initiator !== null && ($initiator->agentType !== $photo->initiatorAgentType || $initiator->agentIndex !== $photo->initiatorAgentIndex)) {
            return DeliveryOutcome::Refused;
        }
        if ($initiator?->circle !== null) {
            return $initiator->circle === $compared && $equal ? DeliveryOutcome::Done : DeliveryOutcome::Refused;
        }

        try {
            $this->alignLocalWindowGeneration($generation);
            $next = new FreezeWindowInitiator(
                $photo->initiatorAgentType, $photo->initiatorAgentIndex, $initiator?->verify ?? false, $initiator?->refreeze ?? false,
                $initiator ?? [], $photo->circle, $initiator?->progress,
            );
            $this->mesh->retainLocalFreezeWindowInput(new FreezeWindowInput($generation, $next, $local ?? []));
            $this->wakeSlaveSync();
            return DeliveryOutcome::Done;
        } catch (PeerTransportException|RandomException) {
            return DeliveryOutcome::Refused;
        }
    }

    /**
     * @param ProtectedModeWindowSignalData|WorkerCirclePhoto $data Initiator contribution for this node
     * @return bool Whether the current generation and phase allow it to begin
     */
    private function acceptsLocalWindowContribution(ProtectedModeWindowSignalData|WorkerCirclePhoto $data): bool
    {
        $view = $this->runtimeView();
        if ($this->slaveSyncDraining || $data->freezeId === null || $this->runtimeGeneration($view) !== $data->freezeId
            || $view->initiatorAgentType !== $data->initiatorAgentType || $view->initiatorAgentIndex !== $data->initiatorAgentIndex) {
            return false;
        }

        $phase = $view->phase;
        $full = $view->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE;
        $active = $phase === StateProtectedModeRuntime::PHASE_ACTIVE;
        $verifying = $phase === StateProtectedModeRuntime::PHASE_VERIFYING;
        return match (true) {
            $data instanceof ProtectedModeVerifySignalData => $full && $active,
            $data instanceof ProtectedModeRefreezeSignalData => $full && $verifying,
            $data instanceof ProtectedModePassSignalData => $verifying,
            $data instanceof ProtectedModeCircleSignalData, $data instanceof WorkerCirclePhoto => $full ? $active : $verifying,
            $data instanceof ProtectedModeProgressSignalData => in_array($phase, FreezeTarget::PHASES, true),
            default => false,
        };
    }

    /**
     * @internal The daemon captures its original recipient rule at announcement.
     * @return ?Closure(?string, ?string): bool Indexed rule for the opening or first-code notice
     */
    public function captureWindowLockoutRule(): ?Closure
    {
        $view = $this->runtimeView();
        $admissions = $this->installedWindowAdmissions;
        if ($this->slaveSyncDraining || $view?->phase !== StateProtectedModeRuntime::PHASE_VERIFYING
            || $this->runtimeGeneration($view) !== $this->localWindowGeneration || $admissions === null || $admissions->seed !== null) {
            return null;
        }
        $key = $view->initiatorAcceptKey;
        $initiator = $view->browserInitiatorHash();
        $cutoff = $admissions->count();
        $circle = $this->installedWindowCircle;
        if ($circle === null && $view->circleHashValues()?->isEmptyMap() === false) {
            return null;
        }
        return static fn (?string $acceptKey, ?string $hash): bool => $key !== $acceptKey && ($hash === null
            || (($initiator === null || !hash_equals($initiator, $hash)) && !$admissions->contains($hash, $cutoff) && !$circle?->admits($hash)));
    }

    /**
     * @param WorkerCircleWork $work Shared native allowance
     * @param string $acceptKey Minted key of the waiting socket
     * @param string $sessionHash Session resolved from that upgrade
     * @param ?string $passHash Hash presented in the upgrade
     * @param Closure(): bool $isLive Whether the original upgrade is still waiting
     * @param Closure(Closure(): ?bool): void $ready Cues the socket when its local write has settled
     * @return ?Closure(): void Cancellation wake for the original upgrade, or null without a native window
     * @throws LogicException When an installed code list cannot be prepared
     */
    public function prepareWindowWelcome(
        WorkerCircleWork $work, string $acceptKey, string $sessionHash, ?string $passHash, Closure $isLive, Closure $ready,
    ): ?Closure {
        $view = $this->runtimeView();
        if ($work->transportLoop() === null || $this->slaveSyncLoop === null
            || $view?->phase !== StateProtectedModeRuntime::PHASE_VERIFYING || $view->generationValue() === null) {
            return null;
        }
        $currentWindow = $this->windowGenerationGuard($view);

        return $work->startWindowWrite($this->walkWindowWelcome(
            $view, $acceptKey, $sessionHash, $passHash, $currentWindow, $isLive, $ready,
        ));
    }

    /**
     * @param ProtectedModeRuntime $view Local verification row
     * @param string $acceptKey Original accept key of the waiting socket
     * @param string $sessionHash Session of the waiting browser
     * @param ?string $passHash Presented code hash
     * @param Closure(): bool $currentWindow Whether the original window still holds
     * @param Closure(): bool $isLive Whether the exact socket still waits
     * @param Closure(Closure(): ?bool): void $ready Release to the socket's own ready turn
     * @return Generator<int, int|FreezeWindowWritePause> Index work and local admission under the shared allowance
     */
    private function walkWindowWelcome(
        ProtectedModeRuntime $view, string $acceptKey, string $sessionHash, ?string $passHash,
        Closure $currentWindow, Closure $isLive, Closure $ready,
    ): Generator {
        yield strlen($sessionHash) + ($passHash === null ? 0 : strlen($passHash));
        $isCurrent = static fn (): bool => $isLive() && $currentWindow();
        $generation = yield from $this->prepareRuntimeGeneration($view, $isCurrent);
        if ($generation === null) {
            $ready(static fn (): ?bool => null);
            return;
        }
        $circleBasis = null;
        $circle = null;
        if ($isCurrent()) {
            $this->alignLocalWindowGeneration($generation);
            $this->installedWindowPasses ??= new FreezeWindowLocalHashes($view->windowHashValues(true), $this->deferFreezeRelease);
            $this->installedWindowAdmissions ??= new FreezeWindowLocalHashes($view->windowHashValues(false), $this->deferFreezeRelease);
            $passes = $this->installedWindowPasses;
            $admissions = $this->installedWindowAdmissions;
            yield from $admissions->seedFor($isCurrent);
            if ($isCurrent() && $passHash !== null) {
                yield from $passes->seedFor($isCurrent);
                if ($isCurrent() && $passes->contains($passHash)) {
                    $writer = new stdClass();
                    $mayWrite = static fn (): bool => $isCurrent() && $passes->contains($passHash);
                    try {
                        yield from $this->installWindowHash($view, false, $sessionHash, $writer, $mayWrite, retainOnBackpressure: true);
                        if ($mayWrite() && $admissions->contains($sessionHash)) {
                            $this->recordWindowAdmission($generation, $passHash, $sessionHash);
                        }
                    } catch (HilosException $failure) {
                        Logger::error('Protected mode: failed to apply a local verifier admission: ' . $failure->getMessage());
                    } finally {
                        $admissions->cancelAppend($writer);
                    }
                }
            }
            if ($isCurrent() && $this->installedWindowCircle === null) {
                $circleBasis = $view->circleHashValues();
                $circle = new FreezeWindowLocalHashes($circleBasis, $this->deferFreezeRelease);
                yield from $circle->seedFor($isCurrent);
            }
        }
        $ready(function () use ($view, $generation, $acceptKey, $sessionHash, $currentWindow, $circle, $circleBasis): ?bool {
            if (!$currentWindow() || $this->localWindowGeneration !== $generation || $this->installedWindowAdmissions?->seed !== null) {
                return null;
            }
            $initiator = $view->browserInitiatorHash();
            if ($view->initiatorAcceptKey === $acceptKey || ($initiator !== null && hash_equals($initiator, $sessionHash))
                || $this->installedWindowAdmissions?->contains($sessionHash) === true) {
                return false;
            }
            if ($this->installedWindowCircle !== null) {
                return !$this->installedWindowCircle->admits($sessionHash);
            }
            $current = $view->circleHashValues();
            $sameCircle = $circleBasis === $current
                || ($circleBasis !== null && $current !== null && $circleBasis->reader()->sharesValueWith($current->reader()));

            return $sameCircle && $circle !== null && $circle->seed === null ? !$circle->contains($sessionHash) : null;
        });
    }

    /**
     * @param ?PeerNodeSession $authority Exact recipient, or null before the subscribe can be routed
     * @param string $hash Session admitted by the original socket's master
     * @return ?Closure(): bool The same local window and peer authority still permit offering its first subscribe
     */
    public function localWindowAdmissionGuard(?PeerNodeSession $authority, string $hash): ?Closure
    {
        $view = $this->runtimeView();
        $input = $this->mesh->localFreezeWindowInput();
        if ($view?->phase !== StateProtectedModeRuntime::PHASE_VERIFYING || $input?->hasLocalAdmission($hash) !== true
            || $input->freezeId !== $this->localWindowGeneration) {
            return null;
        }
        try {
            if ($authority === null) {
                $leader = $this->mesh->freezeAuthorityId();
                $authority = $leader === null ? null : $this->mesh->freezeSession($leader);
                if ($authority === null) {
                    return null;
                }
            }
            $intent = $this->readAuthority($authority);
            if ($intent?->target === null || !$this->localFactMatchesTarget($intent->target)) {
                return null;
            }
        } catch (EnvException) {
            return null;
        }
        $generation = $this->windowGenerationGuard($view);
        $epoch = $this->windowAuthorityEpoch;

        return function () use ($authority, $intent, $generation, $epoch): bool {
            try {
                return $this->windowAuthorityEpoch === $epoch && $generation()
                    && $this->sameLocalWindowBasis($intent, $this->readAuthority($authority));
            } catch (EnvException) {
                return false;
            }
        };
    }

    /**
     * @param Closure(): bool $current Original local 101 authority
     * @param Closure(): void $withdraw Releases the identity wait for its correlated refusal
     * @return ?Closure(): void Cancels the watch, or null when the reserve is full
     */
    public function watchLocalWindowAdmission(Closure $current, Closure $withdraw): ?Closure
    {
        $waits = $this->peerWindowAdmissionWaits;
        $id = $waits->reserve();
        if ($id === null) {
            return null;
        }
        $this->watchPeerWindowAdmission($id, static fn (): bool => $waits->owns($id), $current,
            static fn (bool $report) => $withdraw(),
        );

        return static fn () => $waits->remove($id);
    }

    /**
     * Keeps a peer's first page request behind its pending local 101 contribution.
     * The receiving worker still judges the page with its own synchronized row.
     *
     * @param PeerNodeSession $origin Authenticated master of the original socket
     * @param string $hash Session on the socket's current connection row
     * @return ?Closure(Closure(): bool, Closure(?Closure, bool): void, ?Closure(bool): void=): ?Closure
     *         Registers the original request and returns its cancellation while a contribution may be pending
     */
    public function peerWindowAdmissionWait(PeerNodeSession $origin, string $hash): ?Closure
    {
        $intent = $this->leaderIntent;
        $target = $intent?->target;
        $view = $this->runtimeView();
        if ($this->slaveSyncLoop === null || !$this->isLeader || $target?->window === null
            || $target->phase !== StateProtectedModeRuntime::PHASE_VERIFYING
            || ($view?->phase === StateProtectedModeRuntime::PHASE_VERIFYING && $this->localFactMatchesTarget($target)
                && $this->peerWindowAdmissionIsStreamed($hash))
            || $this->readWindowInput($target, $origin)?->admissionAt(0) === null) {
            return null;
        }

        $authority = $this->windowAuthorityEpoch;
        $current = function () use ($authority, $intent, $origin): bool {
            try {
                return !$this->slaveSyncDraining && $this->windowAuthorityEpoch === $authority && $this->holdsFreezeTerm($intent->term)
                    && $this->sameLocalWindowBasis($intent, $this->leaderIntent) && $this->mesh->freezeSession($origin->nodeId) === $origin;
            } catch (EnvException) {
                return false;
            }
        };

        return function (Closure $isLive, Closure $resume, ?Closure $withdraw = null) use ($origin, $target, $hash, $current): ?Closure {
            $waits = $this->peerWindowAdmissionWaits;
            $id = $waits->reserve();
            if ($id === null) {
                $resume(null, true);
                return null;
            }
            $alive = static function () use ($id, $waits, $isLive, $withdraw): bool {
                if (!$waits->owns($id)) {
                    return false;
                }
                if ($isLive()) {
                    return true;
                }
                $waits->remove($id);
                $withdraw?->__invoke(false);
                return false;
            };
            $proved = function (?Closure $guard, bool $revoked) use ($id, $waits, $alive, $resume, $withdraw): void {
                if ($guard === null || $withdraw === null) {
                    $waits->remove($id);
                } else {
                    $this->watchPeerWindowAdmission($id, $alive, $guard, $withdraw);
                }
                $resume($guard, $revoked);
            };
            $this->queueDiagnosticRetirement($waits->cursor($id,
                $this->walkPeerWindowAdmission($id, $origin, $target, $hash, $current, $alive, $proved),
            ));

            return static fn () => $waits->remove($id);
        };
    }

    /**
     * The daemon calls this only after taking the change's worker RT positions.
     *
     * @param RtRowValues $admissions Admission list carried by that RT write
     */
    public function onWindowAdmissionsStreamed(RtRowValues $admissions): void
    {
        $this->streamedWindowAdmissions = $admissions->rootIdentity();
        $this->wakePeerWindowAdmissions();
    }

    /**
     * @param string $generation Window whose local row admitted the browser
     * @param string $passHash Hash matched on the 101 node
     * @param string $sessionTokenHash Hash of the session earning admission
     * @return DeliveryOutcome Done when retained for this generation, Refused otherwise
     */
    public function recordWindowAdmission(string $generation, string $passHash, string $sessionTokenHash): DeliveryOutcome
    {
        $view = $this->runtimeView();
        if ($this->slaveSyncDraining || $this->runtimeGeneration($view) !== $generation
            || $view->phase !== StateProtectedModeRuntime::PHASE_VERIFYING || !$this->passStandsOnRow($passHash)) {
            return DeliveryOutcome::Refused;
        }

        $this->alignLocalWindowGeneration($generation);
        $local = $this->localWindowInputFor($generation);
        $admissions = $this->localAdmissionFacts ??= new FreezeWindowFactLog($this->deferFreezeRelease);
        $position = $admissions->position($passHash, $sessionTokenHash);
        try {
            if ($position === null) {
                $position = $admissions->count();
                $admissions->append(new FreezeWindowAdmission($passHash, $sessionTokenHash), $passHash, $sessionTokenHash);
            }
            if ($local?->admissionAt($position) === null) {
                $this->mesh->retainLocalFreezeWindowInput(new FreezeWindowInput($generation, $local?->initiator, $admissions));
            }
        } catch (PeerTransportException|RandomException) {
            return DeliveryOutcome::Refused;
        }

        $isCurrent = $this->windowGenerationGuard($view);
        if ($position >= $this->localAdmissionIndex && $this->slaveSyncLoop !== null) {
            $notice = $this->windowNoticeKeys?->localPosition($sessionTokenHash);
            $authority = $notice === null ? null : ($this->notifiedWindowSessions[$notice] ?? null)?->authority?->get();
            if ($authority !== null && $this->installedWindowAdmissions?->contains($sessionTokenHash) === true) {
                $authority->local = $isCurrent;
                $this->wakeWindowReassessments($notice);
            }
            $this->wakeSlaveSync();
            return DeliveryOutcome::Done;
        }
        if ($position >= $this->localAdmissionIndex) {
            try {
                if ($isCurrent()) {
                    $this->applyLocalWindowAdmission($view, $sessionTokenHash, $isCurrent);
                    if ($position === $this->localAdmissionIndex) {
                        ++$this->localAdmissionIndex;
                    }
                }
            } catch (RtWriteBackpressureException) {
                // The pair is retained. The local scheduler retries its uninstalled prefix.
            } catch (HilosException $failure) {
                Logger::error('Protected mode: failed to apply a local verifier admission: ' . $failure->getMessage());
            }
            if ($admissions->at($this->localAdmissionIndex) !== null) {
                $this->wakeSlaveSync();
            }
        }
        return DeliveryOutcome::Done;
    }

    /**
     * @param int $remaining Unspent local catch-up steps
     * @param ?RtWorkBudget $budget Shared freeze allowance, absent on the synchronous path
     * @throws RtActionsCollectionNameNullException When the protected-mode row is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     * @throws HilosException When the runtime update cannot be prepared
     * @throws InvalidArgumentException When the runtime sync cannot be named
     */
    private function advanceLocalWindowAdmissions(int &$remaining, ?RtWorkBudget $budget): void
    {
        $view = $this->runtimeView();
        $generation = $this->runtimeGeneration($view);
        if ($generation === null || $generation !== $this->localWindowGeneration) {
            return;
        }
        $input = $this->localWindowInputFor($generation);
        if ($input?->initiator?->circle !== null && ($view->phase === StateProtectedModeRuntime::PHASE_ACTIVE
            || ($view->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW && $this->localApplied?->barrierReady))) {
            $circle = $input->initiator->circle;
            if ($this->installedAcceptedCircle !== $generation && !$view->circlePhotographed && !isset($this->rtWaits[$circle])) {
                try {
                    $this->advanceInstalledCircle($view, $circle, $remaining, $budget);
                    if ($this->installedAcceptedCircle !== $generation) {
                        $this->continueSlaveSync();
                    }
                } catch (RtWriteBackpressureException) {
                    $this->parkLocalRtWrite($circle);
                }
            }
        }
        if ($view->phase !== StateProtectedModeRuntime::PHASE_VERIFYING || $input?->admissionAt($this->localAdmissionIndex) === null) {
            return;
        }
        $steps = min($remaining, intdiv($budget?->availableSteps() ?? self::SYNC_REQUESTS_PER_STEP, 2));
        $remaining -= $steps;
        try {
            $this->advanceInstalledWindowIndexes($view, $steps, $budget);
            $index = $this->installedWindowAdmissions;
            while ($steps > 0 && $index->seed === null && !$index->anotherWriterOwnsAppend($index)
                && ($admission = $input->admissionAt($this->localAdmissionIndex)) !== null) {
                $hash = $admission->sessionTokenHash;
                $this->localAdmissionWork ??= $this->walkLocalWindowAdmission($view, $hash, $budget !== null);
                self::advanceWalk($this->localAdmissionWork, $steps, $budget);
                if ($this->localAdmissionWork->valid()) {
                    break;
                }
                $this->localAdmissionWork = null;
                ++$this->localAdmissionIndex;
                if ($budget !== null) {
                    break;
                }
            }
        } catch (RtWriteBackpressureException) {
            // The prepared pages remain available to the same writer on the next turn.
            $this->localAdmissionWork = null;
        } finally {
            $remaining += $steps;
        }
        if ($input->admissionAt($this->localAdmissionIndex) !== null) {
            $this->continueSlaveSync();
        }
    }

    /**
     * @param ProtectedModeRuntime $view Installed runtime window
     * @param string $hash Admitted session
     * @param bool $portioned Whether RT preparation uses the shared native allowance
     * @return Generator<int, int> Each part of the list write and its notification
     * @throws RtActionsCollectionNameNullException When the protected-mode row is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     * @throws HilosException When the runtime update cannot be prepared
     * @throws InvalidArgumentException When the runtime sync cannot be named
     */
    private function walkLocalWindowAdmission(ProtectedModeRuntime $view, string $hash, bool $portioned): Generator
    {
        $isCurrent = $this->windowGenerationGuard($view);
        yield from FreezePayloadRetirement::portions(strlen($hash));
        if (!$isCurrent()) {
            return;
        }
        if (!$portioned) {
            $this->applyLocalWindowAdmission($view, $hash, $isCurrent);
            return;
        }
        yield from $this->installWindowHash($view, false, $hash, $this->installedWindowAdmissions, $isCurrent);
        if ($isCurrent()) {
            yield from $this->notifyWindowSession($view, $hash, $isCurrent);
        }
    }

    /**
     * @param ProtectedModeRuntime $view Installed runtime window
     * @param int $remaining Unspent local catch-up steps
     * @param ?RtWorkBudget $budget Shared allowance for entries already present on the row
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     * @throws LogicException When a prepared window list or its page lease is unavailable
     */
    private function advanceInstalledWindowIndexes(ProtectedModeRuntime $view, int &$remaining, ?RtWorkBudget $budget): void
    {
        $this->installedWindowPasses ??= new FreezeWindowLocalHashes(
            $view->windowHashValues(passes: true), $this->deferFreezeRelease,
        );
        $this->installedWindowAdmissions ??= new FreezeWindowLocalHashes(
            $view->windowHashValues(passes: false), $this->deferFreezeRelease,
        );
        foreach ([$this->installedWindowPasses, $this->installedWindowAdmissions] as $index) {
            $seed = $index->seed;
            if ($seed !== null) {
                self::advanceWalk($seed, $remaining, $budget);
                if (!$seed->valid()) {
                    $index->finishSeed();
                }
            }
        }
    }

    /** Detaches unfinished lists before their native entries are retired on the freeze budget. */
    private function retireInstalledWindowIndexes(): void
    {
        $this->localAdmissionWork = null;
        $this->windowCirclePreparation = null;
        $this->installedWindowCircle = null;
        foreach ([$this->installedWindowPasses, $this->installedWindowAdmissions] as $index) {
            $index?->finishSeed();
            $index?->cancelAppend();
        }
        $this->installedWindowPasses = null;
        $this->installedWindowAdmissions = null;
        $this->rtWork?->wakeWindowWrites();
    }

    /** @param ?string $generation Installed freeze, or null after release */
    private function alignLocalWindowGeneration(?string $generation): void
    {
        if ($this->localWindowGeneration === $generation) {
            return;
        }
        $this->localWindowGeneration = $generation;
        $this->localPassFacts = null;
        $this->localAdmissionFacts = null;
        $this->localAdmissionIndex = 0;
        $this->announcedWindowPass = false;
        $this->retirePending($this->notifiedWindowSessions);
        $this->notifiedWindowSessions = [];
        $this->windowNoticeKeys = null;
        $this->nextWindowNotice = 0;
        $this->retireInstalledWindowIndexes();
        $this->appliedWindowIntent = null;
        $this->wakeWindowReassessments();
    }

    /**
     * @param string $generation Locally applied generation
     * @return ?FreezeWindowInput This node's retained facts for that generation
     */
    public function localWindowInputFor(string $generation): ?FreezeWindowInput
    {
        $local = $this->mesh->localFreezeWindowInput();
        return $local?->freezeId === $generation ? $local : null;
    }

    /**
     * @param ?string $generation Installed generation, or null once the freeze is lifted
     * @throws PeerTransportException When the retired contribution cannot be cleared
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function retireLocalWindowInput(?string $generation): void
    {
        $this->alignLocalWindowGeneration($generation);
        $local = $this->mesh->localFreezeWindowInput();
        if ($local !== null && $local->freezeId !== $generation) {
            $this->mesh->retainLocalFreezeWindowInput(null);
        }
    }

    /**
     * Passes are proved first so that a later scan can resolve admissions that arrived before their code.
     *
     * @param FreezeIntent $intent Exact leader decision to reduce inputs against
     * @return Generator<int, int, mixed, ?FreezeWindowReduction> One source or fact per step, then the prepared facts if still authorized
     * @throws EnvException When current leadership or initiator placement cannot be read
     * @throws PeerTransportException When the window cannot be formed
     */
    public function reduceWindowInputs(FreezeIntent $intent): Generator
    {
        yield 0;
        $target = $intent->target;
        if ($target === null || $target->descriptor->freezeId === null) {
            return null;
        }
        $reduction = new FreezeWindowReduction($intent, $this->windowReductionEpoch, $this->deferFreezeRelease);
        if (!$this->isCurrentWindowReduction($reduction)) {
            return null;
        }

        $accepted = $target->window;
        foreach ($accepted?->passHashes ?? [] as $hash) {
            if (!$this->isCurrentWindowReduction($reduction)) {
                return null;
            }
            foreach ($reduction->acceptPass($hash) as $bytes) {
                yield $bytes;
            }
        }
        foreach ($accepted?->admittedSessionTokenHashes ?? [] as $hash) {
            if (!$this->isCurrentWindowReduction($reduction)) {
                return null;
            }
            foreach ($reduction->acceptSession($hash) as $bytes) {
                yield $bytes;
            }
        }

        $circle = $accepted?->circle;
        $source = $this->currentWindowInitiator($target);
        $input = $source === null ? null : $this->readWindowInput($target, $source->session);
        $initiator = $input?->initiator;
        if ($source !== null && $initiator !== null && $this->matchesWindowInitiator($target, $initiator)) {
            $verifying = $target->phase === StateProtectedModeRuntime::PHASE_VERIFYING;
            $full = $target->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE;
            if ($verifying) {
                foreach ($initiator->passes() as $hash) {
                    if (!$this->isCurrentWindowReduction($reduction)) {
                        return null;
                    }
                    if (!$this->isCurrentWindowInitiator($target, $source, $input)) {
                        break;
                    }
                    foreach ($reduction->acceptPass($hash) as $bytes) {
                        yield $bytes;
                    }
                }
            }
            $progress = $initiator->progress;
            $seenIndex = null;
            foreach ($progress === null ? [] : $target->progressPositions->entries() as $index => $seen) {
                $matched = (yield from FreezeScannedText::equal($seen->nodeId, $source->nodeId))
                    && (yield from FreezeScannedText::equal($seen->start, $source->start));
                if (!$this->isCurrentWindowReduction($reduction)) {
                    return null;
                }
                if ($matched) {
                    if ($seen->seq >= $progress->seq) {
                        $progress = null;
                    }
                    $seenIndex = $index;
                    break;
                }
            }
            $positions = null;
            if ($progress !== null && $this->isCurrentWindowReduction($reduction) && $this->isCurrentWindowInitiator($target, $source, $input)) {
                $position = new FreezeProgressSeen($source->nodeId, $source->start, $progress->seq);
                $positions = yield from $target->progressPositions->withPosition($seenIndex, $position, $this->deferFreezeRelease);
            }
            if ($this->isCurrentWindowReduction($reduction) && $this->isCurrentWindowInitiator($target, $source, $input)) {
                if ($target->barrierClosed) {
                    $circle ??= $initiator->circle;
                }
                $reduction->acceptInitiator(
                    $source,
                    $full && $target->phase === StateProtectedModeRuntime::PHASE_ACTIVE && $initiator->verify,
                    $full && $verifying && $initiator->refreeze,
                    $progress,
                    $positions,
                );
            }
        }

        if ($target->phase === StateProtectedModeRuntime::PHASE_VERIFYING) {
            foreach ($this->reduceWindowAdmissions($reduction, $target, null) as $bytes) {
                yield $bytes;
            }
            foreach ($this->mesh->freezeObserverCandidates() as $held) {
                yield 0;
                if (!$this->isCurrentWindowReduction($reduction)) {
                    return null;
                }
                if ($held !== null) {
                    foreach ($this->reduceWindowAdmissions($reduction, $target, $held) as $bytes) {
                        yield $bytes;
                    }
                }
            }
        }
        if (!$this->isCurrentWindowReduction($reduction)) {
            return null;
        }
        $reduction->finish($circle);
        return $reduction;
    }

    /**
     * @param FreezeWindowReduction $reduction Work started under a particular local authority and decision
     * @return bool Whether that generation and authority can still decide
     * @throws EnvException When current leadership cannot be read
     */
    public function isCurrentWindowReduction(FreezeWindowReduction $reduction): bool
    {
        return !$this->slaveSyncDraining && $reduction->authority === $this->windowReductionEpoch
            && $this->ownsIntent($reduction->intent)
            && $this->activeFreeze?->freezeId === $reduction->intent->target?->descriptor->freezeId;
    }

    /**
     * @param FreezeWindowReduction $reduction Leader's prepared decision for the current phase
     * @return bool Whether a transition is still supported by the exact placed initiator
     * @throws EnvException When current leadership or placement cannot be read
     */
    public function hasCurrentWindowTransition(FreezeWindowReduction $reduction): bool
    {
        $source = $reduction->initiatorSource;
        $target = $reduction->intent->target;
        if ((!$reduction->verify && !$reduction->refreeze) || $source === null || $target === null
            || !$this->isCurrentWindowReduction($reduction)) {
            return false;
        }
        return $this->hasWindowTransitionEvidence($target, $source, $reduction->verify);
    }

    /**
     * @param FreezeTarget $target Exact target before the phase change
     * @param FreezeWindowSource $source Source captured by the reduction
     * @param bool $verify Whether the proposed transition opens verification
     * @return bool Whether the current initiator still supports the transition
     * @throws EnvException When current initiator placement cannot be read
     */
    private function hasWindowTransitionEvidence(FreezeTarget $target, FreezeWindowSource $source, bool $verify): bool
    {
        if (!$this->isCurrentWindowInitiator($target, $source)) {
            return false;
        }
        $current = $this->readWindowInput($target, $source->session)?->initiator;
        return $verify ? $current?->verify === true : $current?->refreeze === true;
    }

    /**
     * @param FreezeWindowReduction $reduction Progress already read from an exact, fresh copy
     * @return bool Whether the same initiator and the exact working writer still hold the path
     * @throws EnvException When current leadership or placement cannot be read
     */
    public function hasWorkingWindowProgressSource(FreezeWindowReduction $reduction): bool
    {
        $source = $reduction->initiatorSource;
        $target = $reduction->intent->target;
        if ($source === null || $target === null || $reduction->progress === null || !$this->isCurrentWindowReduction($reduction)
            || !$this->isCurrentWindowInitiator($target, $source)) {
            return false;
        }
        $held = $source->session;
        return $held === null || ($source->writer !== null && $held->writer() === $source->writer
            && $this->mesh->workingFreezeSession($source->nodeId) === $held);
    }

    /**
     * @param FreezeWindowReduction $reduction Finished reduction on the current intent
     * @throws EnvException When current leadership or placement cannot be read
     * @throws PeerTransportException When the next decision cannot be formed or published
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws RtActionsCollectionNameNullException When the protected-mode row is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the row
     * @throws EventLoopException When the local phase work or a deadline cannot be scheduled
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     */
    public function applyWindowReduction(FreezeWindowReduction $reduction): void
    {
        $intent = $reduction->intent;
        $target = $intent->target;
        if ($target === null || !$this->isCurrentWindowReduction($reduction)) {
            return;
        }
        $epoch = $this->assignWindowProgressPath($intent)?->epoch;
        $seen = $reduction->progressPositions ?? $target->progressPositions;
        $source = $reduction->initiatorSource;
        $progress = $reduction->progress;
        $transition = $this->hasCurrentWindowTransition($reduction);
        $next = $intent;
        if ($reduction->window !== $target->window || $epoch !== $target->progressEpoch || $progress !== null) {
            $next = new FreezeIntent($intent->term, $target->withWindow($reduction->window, $epoch, $seen), $intent->releases);
            if (!$this->isCurrentWindowReduction($reduction)) {
                return;
            }
            if ($epoch !== null && $progress?->epoch === $epoch && $source !== null && $this->hasWorkingWindowProgressSource($reduction)
                && $this->assignWindowProgressPath($intent)?->epoch === $epoch) {
                $view = $this->runtimeView();
                if ($this->installedGenerationMatches($view, $target->preparedDescriptor) === true
                    && $view->phase !== StateProtectedModeRuntime::PHASE_DEACTIVATING) {
                    try {
                        $view->actions->markProgress();
                    } catch (RtWriteBackpressureException) {
                        $this->waitForWindowProgressMark($reduction);
                        return;
                    }
                }
            }
            if (!$this->isCurrentWindowReduction($reduction)) {
                return;
            }
            $this->publishIntent($next, windowOnly: true);
        }
        if ($transition && $source !== null && $reduction->authority === $this->windowReductionEpoch && $this->ownsIntent($next)
            && $this->hasWindowTransitionEvidence($next->target, $source, $reduction->verify)) {
            $canTransition = fn (): bool => $reduction->authority === $this->windowReductionEpoch && $this->ownsIntent($next)
                && $this->hasWindowTransitionEvidence($next->target, $source, $reduction->verify);
            if ($reduction->verify) {
                $this->openVerification($canTransition);
            } elseif (!$this->rosterResuming && $this->localApplied?->freezeId === $target->descriptor->freezeId
                && $this->localApplied->phase === StateProtectedModeRuntime::PHASE_VERIFYING) {
                try {
                    $this->refreeze($canTransition);
                } catch (RtWriteBackpressureException) {
                    $this->windowReductionDirty = true;
                    $this->windowInputPending = true;
                    $this->continueSlaveSync();
                }
            }
        }
    }

    /**
     * @param FreezeIntent $intent Current occupied decision of this leader
     * @return ?FreezeWindowProgressPath Continuous working path for this generation and local tenure
     * @throws EnvException When current initiator placement cannot be read
     */
    private function assignWindowProgressPath(FreezeIntent $intent): ?FreezeWindowProgressPath
    {
        $target = $intent->target;
        $source = $this->currentWindowInitiator($target);
        if ($source?->role === null || ($source->session !== null && ($source->writer === null
            || $this->mesh->workingFreezeSession($source->nodeId) !== $source->session || $this->mesh->freezePicture($source->session) === null))) {
            $this->windowProgressPath = null;
            return null;
        }
        $path = $this->windowProgressPath;
        if ($path?->authority === $this->windowAuthorityEpoch && $path->term === $intent->term
            && $path->generation === $target->descriptor->freezeId && $path->source->samePath($source)) {
            return $path;
        }
        return $this->windowProgressPath = new FreezeWindowProgressPath(
            $this->windowAuthorityEpoch,
            $intent->term,
            $target->descriptor->freezeId,
            $source,
            RandomHelper::hex(self::PROGRESS_EPOCH_BYTES),
        );
    }

    /**
     * @param FreezeWindowReduction $reduction Leader's accumulated results
     * @param FreezeTarget $target Current verification window
     * @param ?PeerNodeSession $held Exact source, or null for this master
     * @return Generator<int, int> Byte reservations for each offered pair
     * @throws EnvException When current leadership cannot be read
     * @throws PeerTransportException When the accepted session hash is empty
     */
    private function reduceWindowAdmissions(FreezeWindowReduction $reduction, FreezeTarget $target, ?PeerNodeSession $held): Generator
    {
        if (!$this->isCurrentWindowReduction($reduction)) {
            return;
        }
        $input = $this->readWindowInput($target, $held);
        foreach ($input?->admissionEntries() ?? [] as $admission) {
            $lookup = $reduction->hasPass($admission->passHash);
            foreach ($lookup as $bytes) {
                yield $bytes;
            }
            $proved = $lookup->getReturn();
            if (!$this->isCurrentWindowReduction($reduction) || $this->readWindowInput($target, $held) !== $input) {
                return;
            }
            if ($proved) {
                foreach ($reduction->acceptSession($admission->sessionTokenHash) as $bytes) {
                    yield $bytes;
                }
            }
        }
    }

    /**
     * @param FreezeTarget $target Target that identifies the initiator
     * @return ?FreezeWindowSource Current placed source, including self
     * @throws EnvException When current initiator placement cannot be read
     */
    private function currentWindowInitiator(FreezeTarget $target): ?FreezeWindowSource
    {
        $freeze = $target->descriptor;
        $location = $this->mesh->locateAgent($freeze->initiatorAgentType, $freeze->initiatorAgentIndex);
        if ($location->kind === AgentLocationKind::Here) {
            return FreezeWindowSource::local($this->selfNodeId, $this->mesh->localStart(), $this->mesh->localFreezeNodeRole());
        }
        $held = $location->nodeId === null ? null : $this->mesh->freezeSession($location->nodeId);
        return $held === null ? null : FreezeWindowSource::peer($held);
    }

    /**
     * @param FreezeTarget $target Target whose initiator and generation are expected
     * @param FreezeWindowSource $source Source originally observed
     * @param ?FreezeWindowInput $input Exact input when a scan is partway through its facts
     * @return bool Whether the source is still placed and has a fresh copy for the target
     * @throws EnvException When current initiator placement cannot be read
     */
    private function isCurrentWindowInitiator(FreezeTarget $target, FreezeWindowSource $source, ?FreezeWindowInput $input = null): bool
    {
        $freeze = $target->descriptor;
        $location = $this->mesh->locateAgent($freeze->initiatorAgentType, $freeze->initiatorAgentIndex);
        $stillPlaced = $source->session === null
            ? $location->kind === AgentLocationKind::Here && $source->nodeId === $this->selfNodeId && $source->start === $this->mesh->localStart()
            : $location->kind === AgentLocationKind::Node && $location->nodeId === $source->nodeId;
        if (!$stillPlaced) {
            return false;
        }
        $fresh = $this->readWindowInput($target, $source->session);
        return $fresh?->initiator !== null && ($input === null || $input === $fresh)
            && $this->matchesWindowInitiator($target, $fresh->initiator);
    }

    /**
     * @param FreezeTarget $target Current occupied generation
     * @param FreezeWindowInitiator $initiator Claimed author of the initiator facts
     * @return bool Whether the contribution is from the agent named by the target
     */
    private function matchesWindowInitiator(FreezeTarget $target, FreezeWindowInitiator $initiator): bool
    {
        return $target->descriptor->initiatorAgentType === $initiator->agentType
            && $target->descriptor->initiatorAgentIndex === $initiator->agentIndex;
    }

    /**
     * @param FreezeTarget $target Current occupied generation
     * @param ?PeerNodeSession $held Exact authenticated source session, or null for self
     * @return ?FreezeWindowInput Current facts of the source for this generation
     */
    private function readWindowInput(FreezeTarget $target, ?PeerNodeSession $held): ?FreezeWindowInput
    {
        if ($held === null) {
            return $this->localWindowInputFor($target->descriptor->freezeId);
        }
        if ($held->identity === null || $this->mesh->freezeSession($held->nodeId) !== $held) {
            return null;
        }
        $input = $this->mesh->freezePicture($held)?->windowInput;
        return $input?->freezeId === $target->descriptor->freezeId ? $input : null;
    }

    /**
     * @param ProtectedModeWindowSignalData $data Locally checked initiator contribution
     * @param ?FreezeWindowInitiator $previous This node's existing initiator facts in the generation
     * @return FreezeWindowInitiator Cumulative local facts
     * @throws PeerTransportException When the supplied fact cannot form part of a window input
     */
    private function accumulateWindowInitiator(
        ProtectedModeWindowSignalData $data,
        ?FreezeWindowInitiator $previous,
    ): FreezeWindowInitiator {
        $verify = $previous?->verify ?? false;
        $refreeze = $previous?->refreeze ?? false;
        $passes = $previous ?? [];
        $circle = $previous?->circle;
        $progress = $previous?->progress;

        if ($data instanceof ProtectedModeVerifySignalData) {
            $verify = true;
        } elseif ($data instanceof ProtectedModeRefreezeSignalData) {
            $refreeze = true;
        } elseif ($data instanceof ProtectedModePassSignalData) {
            $log = $this->localPassFacts ??= new FreezeWindowFactLog($this->deferFreezeRelease);
            if ($log->position($data->passHash) === null) {
                if (trim($data->passHash) === '') {
                    throw new PeerTransportException('Freeze hash lists require nonempty strings');
                }
                $log->append($data->passHash, $data->passHash);
                $passes = $log;
            }
        } elseif ($data instanceof ProtectedModeCircleSignalData) {
            $circle = new FreezeCircle($data->namedCount, $data->sessionTokenHashes);
        } elseif ($data instanceof ProtectedModeProgressSignalData) {
            $progress = new FreezeProgress(($progress?->seq ?? 0) + 1, $data->progressEpoch);
        }
        if ($previous !== null && $previous->verify === $verify && $previous->refreeze === $refreeze
            && $previous === $passes && $previous->circle === $circle && $previous->progress === $progress) {
            return $previous;
        }
        return new FreezeWindowInitiator($data->initiatorAgentType, $data->initiatorAgentIndex, $verify, $refreeze, $passes, $circle, $progress);
    }

    /**
     * @param string $fromNodeId Node id of the initiator that sent the request
     * @param ProtectedModeEnableSignalData $data Initiator identity and the operation the freeze protects
     * @param ?PeerNodeSession $held Exact requesting session for a peer enable
     * @param ?PeerRequestReply $reply Original peer request's answer
     * @param ?int $deadlineAtMs Explicit local deadline, otherwise the original reply's deadline
     * @throws EnvException When the cluster-enabled flag value is invalid during initiator placement lookup
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this node's master is not the truth source
     * @throws PeerTransportException When the cluster descriptor has no barrier generation
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     */
    public function onEnable(
        string $fromNodeId,
        ProtectedModeEnableSignalData $data,
        ?PeerNodeSession $held = null,
        ?PeerRequestReply $reply = null,
        ?int $deadlineAtMs = null,
    ): void {
        $deadlineAtMs ??= $reply?->deadlineAtMs;
        if (self::requestExpired($deadlineAtMs, $reply)) {
            $reply?->expired();
            return;
        }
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
            $this->queueReady($fromNodeId, $held, $reply, $deadlineAtMs);
            return;
        }
        $this->discardEndedLeaderRequests();
        if ($this->leaderRound !== null || $this->leaderRelease !== null) {
            $this->refuseEnable(
                $fromNodeId, $data, $reply, DeliveryRefusalReason::FreezeConflict, ProtectedModeRefusalCopy::ANOTHER_OPERATION,
            );
            return;
        }
        if ($this->activeFreeze !== null) {
            $this->answerFreezeAlreadyLed($fromNodeId, $this->activeFreeze, $data, $held, $reply, $deadlineAtMs);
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
            || !$this->acceptedDecisions->isEmpty()
            || ($this->leaderIntent?->term !== $this->mesh->freezeTerm() && $this->knownIntent?->target !== null)) {
            $this->refuseEnable(
                $fromNodeId, $data, $reply, DeliveryRefusalReason::FreezeConflict, ProtectedModeRefusalCopy::ANOTHER_OPERATION,
            );
            return;
        }

        if (!$this->queueReady($fromNodeId, $held, $reply, $deadlineAtMs)) {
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
        $this->enterRound($this->activeFreeze, $data->initiatorAcceptKey, $data->entryMode,
            source: $held, reply: $reply, deadlineAtMs: $deadlineAtMs);
    }

    /**
     * @param PeerNodeSession $held Exact requesting session
     * @param int $term Authority selected by the requester
     * @param ProtectedModeDisableSignalData $data Initiator identity and release condition
     * @param PeerRequestReply $reply Original session's response
     * @throws PeerTransportException When the release decision cannot be formed
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     * @throws RtActionsCollectionNameNullException When the protected-mode row is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     * @throws EventLoopException When the local work deadline cannot be scheduled
     */
    public function onPeerDisable(PeerNodeSession $held, int $term, ProtectedModeDisableSignalData $data, PeerRequestReply $reply): void
    {
        $this->releaseFreeze($data, $term, $held, $reply, $reply->deadlineAtMs);
    }

    /**
     * @param ProtectedModeDisableSignalData $data Initiator identity and release condition
     * @param ?int $term Authority selected before dispatch
     * @param ?PeerNodeSession $held Original requester for a peer release
     * @param ?PeerRequestReply $reply Original response while the release is prepared
     * @param ?int $deadlineAtMs Original peer or worker deadline before publication
     * @throws PeerTransportException When the release decision cannot be formed
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     * @throws RtActionsCollectionNameNullException When the protected-mode row is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     * @throws EventLoopException When the local work deadline cannot be scheduled
     */
    private function releaseFreeze(
        ProtectedModeDisableSignalData $data,
        ?int $term,
        ?PeerNodeSession $held = null,
        ?PeerRequestReply $reply = null,
        ?int $deadlineAtMs = null,
    ): void {
        if ($term === null || !$this->holdsReleaseAuthority($term, $held)) {
            $reply?->refuse(DeliveryRefusalReason::NotLeader);
            return;
        }
        if (self::requestExpired($deadlineAtMs, $reply)) {
            $reply?->expired();
            return;
        }
        $this->discardEndedLeaderRequests();
        $local = $this->activeFreeze;
        $source = $held === null ? null : WeakReference::create($held);
        if ($local === null && $this->standingFreezeRead !== null) {
            $reply?->defer();
            $this->standingDisables->enqueue([
                $data, $this->runtimeView()?->generationValue()?->rootIdentity(), $source, $reply, $deadlineAtMs,
            ]);
            return;
        }
        if (!$this->matchesRelease($data, $local) || $this->leaderRelease !== null) {
            $reply?->refuse(DeliveryRefusalReason::FreezeMismatch);
            return;
        }
        $reply?->defer();
        $this->leaderRelease = new FreezeLeaderRelease(
            $term, $local, $source, $this->prepareLeaderRelease($term, $local, $data), $data, $reply, $deadlineAtMs,
        );
        $this->noteSlaveSyncChanged();
        if ($this->slaveSyncLoop === null) {
            $remaining = PHP_INT_MAX;
            $this->advanceLeaderChanges($term, $remaining, null);
        }
    }

    /**
     * @param ?int $deadlineAtMs Original deadline in recipient UTC milliseconds
     * @param ?PeerRequestReply $reply Transport that admitted the request
     * @return bool Whether an unstarted request has exhausted its time
     */
    private static function requestExpired(?int $deadlineAtMs, ?PeerRequestReply $reply): bool
    {
        return $deadlineAtMs !== null && $deadlineAtMs <= ($reply?->nowMs() ?? TimeHelper::nowMs());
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

    /**
     * @param int $term Authority that issued the explicit disable
     * @param ProtectedModeQuiesceData $local Occupied generation authorized by that disable
     * @param ProtectedModeDisableSignalData $data Original release condition
     * @return Generator<int, int, mixed, array{FreezeIntent, bool}> Paid history, including whether the known target is released
     * @throws PeerTransportException When the release evidence cannot be formed
     */
    private function prepareLeaderRelease(int $term, ProtectedModeQuiesceData $local, ProtectedModeDisableSignalData $data): Generator
    {
        yield 0;
        $known = $this->knownIntent;
        $intent = yield from $this->newIntent($term, null)->withPreparedRelease($local->freezeId, $this->deferFreezeRelease);
        $next = $known?->target?->descriptor;
        // A peer may already hold the accepted target while this node still holds its predecessor.
        if ($data->releaseMode === ProtectedModeDisableSignalData::RELEASE_OPERATOR
            && $next?->freezeId !== null && $next->initiatorAgentType === $local->initiatorAgentType
            && $next->initiatorAgentIndex === $local->initiatorAgentIndex && $next->initiatorNodeId === $local->initiatorNodeId
            && !(yield from $intent->releases->provesRelease($next->freezeId))
            && (yield from $known->releases->provesRelease($local->freezeId))) {
            $intent = yield from $intent->withPreparedRelease($next->freezeId, $this->deferFreezeRelease);
        }

        $releasesKnown = $next?->freezeId !== null && (yield from $intent->releases->provesRelease($next->freezeId));

        return [$intent, $releasesKnown];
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
            || $target->descriptor->freezeId !== $outcome->reply->freezeId) {
            $this->finishEnableRequest(new PeerRequestOutcome(DeliveryOutcome::Unknown));
            return;
        }
        $this->readyDescriptor = $target->preparedDescriptor;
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
            $this->executor->notifyInitiatorReady(($outcome->reply instanceof PeerProtectedModeReadyDTO) ? $outcome->reply->freezeId : null);
            return;
        }
        $this->signalInitiatorRefused($request, ProtectedModeRefusalCopy::forOutcome($outcome, enable: true));
    }

    /**
     * @param Closure(): bool $canTransition Whether the exact decision and placed source still authorize verification
     * @throws PeerTransportException When the next freeze decision cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     */
    private function openVerification(Closure $canTransition): void
    {
        $intent = $this->leaderIntent;
        $target = $intent?->target;
        if ($target === null || !$this->active || !$this->phaseIs(StateProtectedModeRuntime::PHASE_ACTIVE)) {
            return;
        }
        $this->cancelLeaderReady(DeliveryRefusalReason::FreezeCanceledByVerify);
        if (!$canTransition()) {
            return;
        }
        $this->publishIntent(new FreezeIntent($intent->term, new FreezeTarget(
            StateProtectedModeRuntime::PHASE_VERIFYING,
            $target->entryMode,
            true,
            $target->roster,
            $target->preparedDescriptor,
            $target->window ?? new FreezeWindow([], [], null),
            $target->progressEpoch,
            $target->progressPositions,
        ), $intent->releases));
    }

    /**
     * @param string $passHash Hash of the pass to find on this master's row
     * @return bool Whether this window minted that pass
     */
    private function passStandsOnRow(string $passHash): bool
    {
        $view = $this->runtimeView();
        if ($this->runtimeGeneration($view) === $this->localWindowGeneration && $this->installedWindowPasses !== null
            && $this->installedWindowPasses->seed === null) {
            return $this->installedWindowPasses->contains($passHash);
        }
        foreach ($view?->passHashes ?? [] as $minted) {
            if (hash_equals($minted, $passHash)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param Closure(): bool $canTransition Whether the exact decision and placed source still authorize refreeze
     * @throws RtActionsCollectionNameNullException When the protected-mode row is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the row
     * @throws RtWriteBackpressureException When the activation write cannot start the stop
     * @throws PeerTransportException When the next generation cannot be formed
     * @throws EventLoopException When the local phase work or a deadline cannot be scheduled
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     */
    private function refreeze(Closure $canTransition): void
    {
        $view = $this->runtimeView();
        $freeze = $this->activeFreeze;
        if ($view === null || $freeze === null || $view->phase !== StateProtectedModeRuntime::PHASE_VERIFYING
            || $view->entryMode !== StateProtectedModeRuntime::ENTRY_MODE_FREEZE) {
            return;
        }
        $this->cancelLeaderReady(DeliveryRefusalReason::FreezeCanceledByRefreeze);
        if (!$canTransition()) {
            return;
        }
        $this->enterRound(
            $freeze->withInitiatorSessionTokenHash($view->initiatorSessionTokenHash)->withFreezeAttemptId(null),
            $view->initiatorAcceptKey,
            canInstall: $canTransition,
        );
    }

    /**
     * @param ProtectedModeQuiesceData $freeze Operation whose next generation this round is entering
     * @param ?string $initiatorAcceptKey Local accept key carried into the new generation
     * @param string $entryMode Direct window or full stop
     * @param ?Closure(): bool $canInstall Whether the placed refreeze request still provides authority
     * @param ?PeerNodeSession $source Exact session that sent a peer enable
     * @param ?PeerRequestReply $reply Original response for a new enable
     * @param ?int $deadlineAtMs Deadline before this round's first write
     * @throws EnvException When current leadership cannot be read
     * @throws PeerTransportException When the next generation or its decision cannot be formed
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws RtActionsCollectionNameNullException When the protected-mode row is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the row
     * @throws EventLoopException When the local barrier work cannot be scheduled
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     */
    private function enterRound(
        ProtectedModeQuiesceData $freeze,
        ?string $initiatorAcceptKey,
        string $entryMode = StateProtectedModeRuntime::ENTRY_MODE_FREEZE,
        ?Closure $canInstall = null,
        ?PeerNodeSession $source = null,
        ?PeerRequestReply $reply = null,
        ?int $deadlineAtMs = null,
    ): void {
        $term = $this->mesh->freezeTerm();
        if ($term === null || $this->leaderRound !== null || $this->leaderRelease !== null) {
            return;
        }
        $this->retireRosterAdmissions();
        $nextId = $this->generations->nextId();
        $basis = $this->leaderIntent?->target?->preparedDescriptor;
        $descriptor = $basis?->value->freezeId === $freeze->freezeId
            ? $basis?->nextRound($nextId, $freeze->initiatorSessionTokenHash, $freeze->freezeAttemptId) : null;
        $session = $source === null ? null : WeakReference::create($source);
        if ($canInstall === null) {
            $previous = $this->activeFreeze;
            $view = $this->runtimeView();
            $phase = $view?->phase;
            $generation = $view?->freezeGenerationBasis();
            $canInstall = function () use ($previous, $phase, $generation, $session): bool {
                $current = $this->runtimeView();
                return $this->activeFreeze === $previous && $current?->phase === $phase
                    && $current?->freezeGenerationBasis() === $generation && ($session === null || $this->hasFreezeRequestSource($session));
            };
        }
        $round = new FreezeLeaderRound(
            $term, $descriptor?->value ?? $freeze->withFreezeId($nextId), $entryMode, $initiatorAcceptKey, $descriptor, $canInstall, $session,
            $reply, $deadlineAtMs,
        );
        $round->roster = FreezeBarrierRoster::prepare(
            $this->discoverLeaderRound($round, $this->mesh->freezeEntryCandidates($this->deferFreezeRelease)),
        );
        if ($freeze->freezeId !== null) {
            $round->release = $this->newIntent($term, null)->withPreparedRelease($freeze->freezeId, $this->deferFreezeRelease);
        }
        $this->leaderRound = $round;
        if ($freeze->freezeId === null) {
            $this->noteOrchestrationChanged();
        }
        $this->noteSlaveSyncChanged();
        if ($this->slaveSyncLoop === null) {
            $remaining = PHP_INT_MAX;
            $this->advanceLeaderChanges($term, $remaining, null);
        }
    }

    /**
     * @param FreezeLeaderRound $round Pending entry that owns the prepared participant map
     * @param iterable<string> $candidates Original working routes at entry
     * @return Generator<int, string> Initial participants including the local stop in full mode
     */
    private function discoverLeaderRound(FreezeLeaderRound $round, iterable $candidates): Generator
    {
        foreach ($candidates as $nodeId) {
            yield $nodeId;
        }
        if ($round->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE) {
            yield $this->selfNodeId;
        }
    }

    /**
     * @param int $term Exact current authority
     * @param int $remaining Unspent local catch-up steps
     * @param ?RtWorkBudget $budget Shared freeze allowance
     * @throws EnvException When current leadership cannot be read
     * @throws PeerTransportException When the decision or applied fact cannot be formed
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws RtActionsCollectionNameNullException When the protected-mode row is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the row
     * @throws EventLoopException When the local barrier work cannot be scheduled
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     */
    private function advanceLeaderChanges(int $term, int &$remaining, ?RtWorkBudget $budget): void
    {
        $release = $this->leaderRelease;
        if ($release !== null) {
            if (!$this->holdsLeaderRelease($release, $term)) {
                $this->leaderRelease = null;
                $release->reply?->refuse(DeliveryRefusalReason::NotLeader);
                return;
            }
            if ($this->activeFreeze !== $release->freeze) {
                $this->leaderRelease = null;
                $release->reply?->refuse(DeliveryRefusalReason::FreezeMismatch);
                return;
            }
            if (self::requestExpired($release->deadlineAtMs, $release->reply)) {
                $this->leaderRelease = null;
                $release->reply?->expired();
                return;
            }
            $this->advanceAcceptedDecisions($remaining, $budget);
            if ($this->leaderRelease !== $release || !$this->acceptedDecisions->isEmpty()) {
                return;
            }
            self::advanceWalk($release->preparation, $remaining, $budget);
            if (!$release->preparation->valid() && $this->leaderRelease === $release) {
                $this->commitLeaderRelease($release, $term, $remaining, $budget);
            }
            return;
        }

        $round = $this->leaderRound;
        if ($round === null) {
            return;
        }
        if ($round->term !== $term || !$this->holdsFreezeTerm($term)) {
            $this->discardLeaderChanges();
            return;
        }
        if ($round->canInstall?->__invoke() === false) {
            if ($round->source === null) {
                $this->discardLeaderChanges();
            } else {
                $this->discardLeaderRound();
            }
            return;
        }
        if (self::requestExpired($round->deadlineAtMs, $round->reply)) {
            $this->discardLeaderRound(expired: true);
            return;
        }
        if (isset($this->rtWaits[$round])) {
            return;
        }
        self::advanceWalk($round->roster, $remaining, $budget);
        if ($round->roster->valid()) {
            return;
        }
        if ($round->release !== null) {
            self::advanceWalk($round->release, $remaining, $budget);
            if ($round->release->valid()) {
                return;
            }
        }
        $prepared = null;
        if ($budget !== null && ($this->executor instanceof DaemonProtectedModeExecutor
            || ($round->preparedDescriptor?->hasLongText() && $round->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE))) {
            $view = $this->runtimeView();
            if ($view === null) {
                return;
            }
            $round->activation ??= $this->preparePhaseWrite($round->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE
                ? $view->actions->prepareFreezeActivation($round->freeze, $round->initiatorAcceptKey)
                : $view->actions->prepareVerificationWindow($round->freeze, $round->initiatorAcceptKey));
            self::advanceWalk($round->activation, $remaining, $budget);
            if ($round->activation->valid()) {
                return;
            }
            $prepared = $round->activation->getReturn();
            $current = $prepared instanceof PreparedFreezeWrite ? $prepared->isCurrent($view) : $prepared?->isCurrent();
            if (!$current) {
                $round->activation = null;
                return;
            }
        }
        if (self::takeLeaderStep($remaining, $budget) && $this->leaderRound === $round && $this->holdsFreezeTerm($term)
            && $round->canInstall?->__invoke() !== false) {
            if (self::requestExpired($round->deadlineAtMs, $round->reply)) {
                $this->discardLeaderRound(expired: true);
                return;
            }
            try {
                $this->installLeaderRound($round, $prepared);
            } catch (RtWriteBackpressureException) {
                $this->discardEndedLeaderRequests();
                if ($this->leaderRound === $round) {
                    $this->parkLocalRtWrite($round);
                }
            }
        }
    }

    /**
     * @param FreezeLeaderRelease $release Prepared disable still occupying the release slot
     * @param int $term Authority selected for this dispatch
     * @param int $remaining Unspent leader steps
     * @param ?RtWorkBudget $budget Shared allowance for the local effect
     * @throws EnvException When current leadership cannot be read
     */
    private function commitLeaderRelease(FreezeLeaderRelease $release, int $term, int &$remaining, ?RtWorkBudget $budget): void
    {
        [$intent, $releasesKnown] = $release->preparation->getReturn();
        if (!$this->holdsLeaderRelease($release, $term)) {
            $this->leaderRelease = null;
            $release->reply?->refuse(DeliveryRefusalReason::NotLeader);
            return;
        }
        if ($this->activeFreeze !== $release->freeze || !$this->matchesRelease($release->data, $release->freeze)) {
            $this->leaderRelease = null;
            $release->reply?->refuse(DeliveryRefusalReason::FreezeMismatch);
            return;
        }
        if (self::requestExpired($release->deadlineAtMs, $release->reply)) {
            $this->leaderRelease = null;
            $release->reply?->expired();
            return;
        }

        $settleReady = null;
        $roundReply = null;
        $confirmed = false;
        try {
            $this->publishIntent($intent, terminalRelease: $releasesKnown, onAccepted: function () use (&$settleReady, &$roundReply): void {
                // The topic has assigned the version. Detach the old slots before fan-out can reenter.
                $this->leaderRelease = null;
                $settleReady = $this->detachLeaderReady(DeliveryRefusalReason::FreezeCanceledByDisable);
                $roundReply = $this->detachLeaderRound();
                $this->resetLeaderState(notify: false);
            });
            $confirmed = $settleReady !== null && $this->holdsFreezeTerm($term);
        } catch (Throwable $failure) {
            Logger::warning("Protected mode: release publication could not be confirmed: {$failure->getMessage()}");
        }

        if ($settleReady === null) {
            if ($this->leaderRelease === $release) {
                $this->leaderRelease = null;
            }
            $release->reply?->unknown();
            return;
        }
        try {
            $this->noteOrchestrationChanged();
            if ($budget === null && $this->ownsIntent($intent)) {
                $this->applyRelease($intent, null, $remaining, null);
            }
        } catch (Throwable $failure) {
            Logger::warning("Protected mode: local application of the published release failed: {$failure->getMessage()}");
        }

        try {
            if ($confirmed) {
                $release->reply?->relay(new PeerRequestOutcome(DeliveryOutcome::Done));
            } else {
                $release->reply?->unknown();
            }
        } finally {
            $this->settleReleasedEnable($settleReady, $roundReply);
        }
    }

    /**
     * @param Closure(): void $settleReady Detached ready of the released generation
     * @param ?PeerRequestReply $roundReply Detached round that might owe a separate outcome
     */
    private function settleReleasedEnable(Closure $settleReady, ?PeerRequestReply $roundReply): void
    {
        try {
            $settleReady();
        } catch (Throwable $failure) {
            Logger::warning("Protected mode: the released generation's ready could not be answered: {$failure->getMessage()}");
        }
        try {
            if ($roundReply?->isPendingDeferred()) {
                $roundReply->unknown();
            }
        } catch (Throwable $failure) {
            Logger::warning("Protected mode: the released generation's round could not be answered: {$failure->getMessage()}");
        }
    }

    /**
     * @param FreezeLeaderRelease $release Pending disable under its original authority
     * @param int $term Term of the dispatch advancing its preparation
     * @return bool Whether that request still owns the release slot and its authority
     * @throws EnvException When current leadership cannot be read
     */
    private function holdsLeaderRelease(FreezeLeaderRelease $release, int $term): bool
    {
        return $this->leaderRelease === $release && $release->term === $term && !$this->slaveSyncDraining && $this->holdsFreezeTerm($term)
            && ($release->source === null || $this->hasFreezeRequestSource($release->source));
    }

    /**
     * @param FreezeLeaderRound $round Prepared cohort whose exact term still authorizes entry
     * @param RtPreparedDraft|PreparedFreezeWrite|null $prepared Portioned installation of the accepted descriptor
     * @throws EnvException When current leadership cannot be read
     * @throws PeerTransportException When publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws RtActionsCollectionNameNullException When the protected-mode row is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the row
     * @throws EventLoopException When the local barrier work cannot be scheduled
     */
    private function installLeaderRound(FreezeLeaderRound $round, RtPreparedDraft|PreparedFreezeWrite|null $prepared): void
    {
        $freeze = $round->freeze;
        $direct = $round->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW;
        $previous = $this->activeFreeze;
        $this->activeFreeze = $freeze;
        try {
            if ($direct) {
                $this->executor->enterVerificationWindow($freeze, $round->initiatorAcceptKey, $prepared);
            } else {
                $this->startRosterStop($freeze, $round->initiatorAcceptKey, $prepared);
            }
        } catch (RtWriteBackpressureException $failure) {
            if ($this->leaderRound === $round) {
                $this->activeFreeze = $previous;
            }
            throw $failure;
        }
        if ($this->leaderRound !== $round || !$this->holdsFreezeTerm($round->term)) {
            return;
        }
        $this->leaderRound = null;
        $this->quiesceRoster = $round->roster->getReturn();
        $this->quiesceRoster->deferRelease($this->deferFreezeRelease);
        $this->pendingRoster = $this->quiesceRoster->count() === 0 ? null : $this->quiesceRoster;
        ++$this->pendingNodesRevision;
        $this->initialObservers = [];
        $this->observerPreparation = null;
        $this->inheritedObservers = $this->quiesceRoster;
        $this->active = false;
        if (!$direct) {
            $this->locallyLedFullGeneration = $freeze->freezeId;
            $this->rosterResuming = false;
        }
        $this->noteOrchestrationChanged();
        $this->retireLocalWindowInput($freeze->freezeId);
        $this->publishLeaderTarget($round->release?->getReturn()->releases, $round->preparedDescriptor);
        $intent = $this->leaderIntent;
        if ($intent?->target?->descriptor === $freeze && $this->ownsIntent($intent)) {
            $this->recordInstalledDescriptor($intent->target, $this->runtimeView(), $intent->term);
            $ready = $direct || $this->rosterStopped;
            $this->publishApplied($ready ? $freeze->freezeId : null,
                $direct ? StateProtectedModeRuntime::PHASE_VERIFYING : StateProtectedModeRuntime::PHASE_ACTIVATING, $ready);
        }
    }

    /** Abandons entry and release preparation without walking their owned cohort or history. */
    private function discardLeaderChanges(): void
    {
        $release = $this->leaderRelease;
        $this->leaderRelease = null;
        $release?->reply?->refuse(DeliveryRefusalReason::NotLeader);
        $this->cancelWindowProgressMark();
        $this->clearBarrierWrite();
        $this->discardLeaderRound();
    }

    /** Retires only the unpublished requests whose exact session has ended. */
    private function discardEndedLeaderRequests(): void
    {
        $release = $this->leaderRelease;
        if ($release?->source !== null && !$this->hasFreezeRequestSource($release->source)) {
            $this->leaderRelease = null;
        }
        $round = $this->leaderRound;
        // The executor may wake the topic from its first local installation.
        if ($round?->source !== null && $this->activeFreeze !== $round->freeze && !$this->hasFreezeRequestSource($round->source)) {
            $this->discardLeaderRound();
        }
    }

    /**
     * @param WeakReference<PeerNodeSession> $source Original session of an unpublished peer request
     * @return bool Whether that session survives, including across a writer change
     */
    private function hasFreezeRequestSource(WeakReference $source): bool
    {
        $held = $source->get();
        return $held !== null && $this->mesh->freezeSession($held->nodeId) === $held;
    }

    /** @param bool $expired Whether the original request ran out of time before installation */
    private function discardLeaderRound(bool $expired = false): void
    {
        $reply = $this->detachLeaderRound();
        if ($reply?->isPendingDeferred()) {
            if ($expired) {
                $reply->expired();
            } else {
                $reply->unknown();
            }
        }
    }

    /**
     * Detaches one unpublished round before handing its answer to the caller.
     *
     * @return ?PeerRequestReply The departing round's original response
     */
    private function detachLeaderRound(): ?PeerRequestReply
    {
        $round = $this->leaderRound;
        if ($round === null) {
            return null;
        }
        $this->leaderRound = null;
        $reply = $round->reply;
        if ($this->leaderReadyReply === $reply && $this->readyTerm === $round->term && $round->source?->get() === $this->readySession) {
            $this->clearLeaderReady();
        }
        $this->cancelLocalRtWait($round);
        if ($this->activeFreeze?->freezeId === null) {
            $this->activeFreeze = null;
        }
        if ($round->roster->valid()) {
            $this->queueDiagnosticRetirement(self::retireRosterPreparation($round->roster));
        } else {
            $round->roster->getReturn()?->deferRelease($this->deferFreezeRelease);
        }
        $this->retireRosterAdmissions();
        return $reply;
    }

    /**
     * Arms the roster callback before the executor can complete the walk synchronously.
     *
     * @param ProtectedModeQuiesceData $freeze Generation that will own the stopped roster
     * @param ?string $initiatorAcceptKey Local accept key if carried into the new generation
     * @param RtPreparedDraft|PreparedFreezeWrite|null $prepared Checked activation prepared within the dispatch budget
     * @param ?LocalFreezeState $import Catch-up decision, absent for a locally issued round
     * @throws RtActionsCollectionNameNullException When the protected-mode row is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the row
     * @throws RtWriteBackpressureException When activation was refused before writing RT
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    private function startRosterStop(
        ProtectedModeQuiesceData $freeze, ?string $initiatorAcceptKey, RtPreparedDraft|PreparedFreezeWrite|null $prepared = null,
        ?LocalFreezeState $import = null,
    ): void
    {
        $wasStopped = $this->rosterStopped;
        $this->rosterStopping = true;
        $this->rosterStopped = false;
        try {
            if ($this->executor instanceof DaemonProtectedModeExecutor) {
                $this->executor->enterActivating($freeze, $initiatorAcceptKey, $prepared, $import);
            } else {
                $this->executor->enterActivating($freeze, $initiatorAcceptKey, $prepared);
            }
        } catch (RtWriteBackpressureException $failure) {
            $this->rosterStopping = false;
            $this->rosterStopped = $wasStopped;
            throw $failure;
        }
        $this->fullWindowNotificationGeneration = null;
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
     * @param ?PeerNodeSession $source Exact session that sent the request, absent for local requests
     * @throws EnvException When current leadership cannot be read
     * @throws PeerTransportException When the next generation or its decision cannot be formed
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws RtActionsCollectionNameNullException When the protected-mode row is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the row
     * @throws EventLoopException When the local barrier work cannot be scheduled
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     * @param ?PeerNodeSession $held Exact requesting session for a peer enable
     * @param ?PeerRequestReply $reply Original peer request's answer
     * @param ?int $deadlineAtMs Deadline before another round can be started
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
        ?int $deadlineAtMs,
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
                $this->queueReady($fromNodeId, $held, $reply, $deadlineAtMs);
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
            $this->queueReady($fromNodeId, $held, $reply, $deadlineAtMs);
            return;
        }

        if ($this->phaseIs(StateProtectedModeRuntime::PHASE_VERIFYING)) {
            if ($this->queueReady($fromNodeId, $held, $reply, $deadlineAtMs)) {
                $next = $freeze->withInitiatorSessionTokenHash($data->initiatorSessionTokenHash)
                    ->withFreezeAttemptId($data->freezeAttemptId);
                $this->enterRound($next, $data->initiatorAcceptKey, source: $held, reply: $reply, deadlineAtMs: $deadlineAtMs);
            }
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
     * @param ?RtWorkBudget $budget Shared allowance for reassessment and retirement
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     * @throws PeerTransportException When a snapshot or acknowledgement is invalid
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     * @throws RtActionsCollectionNameNullException When the protected-mode collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     * @throws EventLoopException When the native deadline or local roster work cannot be scheduled
     */
    private function advanceFollowerSync(bool $applyTarget, ?RtWorkBudget $budget = null): void
    {
        $remaining = self::SYNC_REQUESTS_PER_STEP;
        if (($budget?->availableSteps() ?? $remaining) > 1 && !$this->diagnosticWork->isEmpty()) {
            $this->advanceDiagnosticWork(1, $budget);
            --$remaining;
        }
        $this->advanceLocalWindowAdmissions($remaining, $budget);
        if ($applyTarget || $this->localWindowEffects !== null) {
            $ready = $this->readyDescriptor;
            try {
                $this->applySlaveSyncTarget($remaining, $budget);
            } catch (Throwable $failure) {
                if ($ready !== null && $this->readyDescriptor === $ready) {
                    $this->finishEnableRequest(new PeerRequestOutcome(DeliveryOutcome::Unknown));
                }
                throw $failure;
            }
            $this->refreshLocalFreshness();
        }
        $this->advanceDiagnosticWork($remaining, $budget);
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

        if ($this->installedDescriptor !== null && $this->installedGeneration?->rootIdentity()->get()
            === $view->generationValue()?->rootIdentity()->get()) {
            $this->activeFreeze = $this->installedDescriptor->value;
            $this->noteOrchestrationChanged();
            return;
        }
        $read = $this->readStandingFreeze($view);
        if ($this->slaveSyncLoop !== null) {
            $this->standingFreezeRead = $read;
            return;
        }
        foreach ($read as $_) {
        }
    }

    /**
     * @param ProtectedModeRuntime $view Local standing freeze
     * @return Generator<int, int, mixed, bool> Descriptor assembled only while the same installed row and authority hold
     * @throws ProtectedModeException When the legacy identity cannot be persisted
     * @throws RtActionsCollectionNameNullException When the row is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the row
     */
    private function readStandingFreeze(ProtectedModeRuntime $view): Generator
    {
        yield 0;
        $term = $this->mesh->freezeTerm();
        $state = $view->getState();
        $hasBasis = $state->draftBasisGuard();
        $stillLeads = fn (): bool => $term !== null && $this->holdsFreezeTerm($term);
        $operation = yield from $this->readRuntimeText($view->operationValue());
        [$type, $node] = $view->watchdogInitiatorValues();
        $initiator = yield from $this->readRuntimeText($type);
        if (!(yield from self::hasStandingText($operation)) || !(yield from self::hasStandingText($initiator))) {
            if (!$hasBasis()) {
                return false;
            }
            Logger::error(
                "Protected mode: node '{$this->selfNodeId}' became leader under a freeze on phase "
                . "'{$view->phase}' that names no operation or initiator, and cannot lead it"
            );
            return true;
        }

        $generation = yield from $this->prepareRuntimeGeneration($view);
        $nodeId = yield from $this->readRuntimeText($node);
        $session = yield from $this->readRuntimeText($view->initiatorSessionHashValue());
        if (!$hasBasis() || !$stillLeads() || $this->runtimeView()?->getState() !== $state) {
            return false;
        }
        if ($generation === null) {
            if ($view->generationValue() !== null) {
                return true;
            }
            $generation = RandomHelper::hex(self::FREEZE_ID_BYTES);
            $this->executor->bootstrapFreezeId($generation);
        }
        $freeze = new ProtectedModeQuiesceData(
            $operation, $initiator, $view->initiatorAgentIndex, $nodeId, $session, $generation, $view->freezeAttemptId,
        );
        $this->activeFreeze = $freeze;
        $this->noteOrchestrationChanged();
        // The local row identifies the operator for disable. The barrier still needs peer facts.
        $message = "Protected mode: node '{$this->selfNodeId}' became leader under a standing freeze";
        if (strlen($operation) <= self::SHORT_RUNTIME_TEXT_BYTES) {
            $message .= " for '{$operation}'";
        }
        Logger::warning($message . " on phase '{$view->phase}'; it now leads it");

        return true;
    }

    /**
     * @param int $term Authority that acquired the standing row
     * @return Generator<int, int> Paid authorization before handling queued disable requests
     * @throws PeerTransportException When a waiting disable cannot form the next decision
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     * @throws RtActionsCollectionNameNullException When the row is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the row
     * @throws EventLoopException When the next local phase work cannot be scheduled
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     */
    private function walkStandingDisables(int $term): Generator
    {
        $freeze = $this->activeFreeze;
        $view = $this->runtimeView();
        $installed = $view?->generationValue()?->rootIdentity();
        $pending = $this->standingDisables;
        while (!$pending->isEmpty() && $freeze !== null && $this->holdsFreezeTerm($term) && $this->activeFreeze === $freeze) {
            yield 0;
            if ($this->standingDisables !== $pending) {
                return;
            }
            [$data, $root, $source, $reply, $deadlineAtMs] = $pending->bottom();
            $held = null;
            $matches = ($root === null || $root->get() === $installed?->get())
                && $data->initiatorAgentIndex === $freeze->initiatorAgentIndex
                && (yield from FreezeScannedText::equal($data->initiatorAgentType, $freeze->initiatorAgentType));
            if ($this->standingDisables !== $pending) {
                return;
            }
            $pending->dequeue();
            if (self::requestExpired($deadlineAtMs, $reply)) {
                $reply?->expired();
            } elseif ($matches
                && $this->holdsFreezeTerm($term) && $this->activeFreeze === $freeze
                && $this->runtimeView()?->getState() === $view?->getState()
                && $view?->generationValue()?->rootIdentity()->get() === $installed?->get()
                && ($source === null || (($held = $source->get()) !== null && $this->mesh->freezeSession($held->nodeId) === $held))) {
                $this->releaseFreeze($data, $term, $held, $reply, $deadlineAtMs);
            } else {
                $reply?->refuse(DeliveryRefusalReason::FreezeMismatch);
            }
            if ($this->standingDisables !== $pending || $this->leaderRelease !== null) {
                return;
            }
        }
        $this->retireStandingDisables();
    }

    /**
     * @param ?string $value Installed field requiring a nonblank value
     * @return Generator<int, int, mixed, bool> Whether the field contains a nontrim character
     */
    private static function hasStandingText(?string $value): Generator
    {
        if ($value === null) {
            return false;
        }
        for ($offset = 0, $length = strlen($value); $offset < $length; $offset += $bytes) {
            $bytes = min($length - $offset, FreezePayloadRetirement::BYTES_PER_STEP);
            yield $bytes;
            if (strspn($value, " \t\n\r\0\x0B", $offset, $bytes) !== $bytes) {
                return true;
            }
        }

        return false;
    }

    /** Releases queued disable requests together with the authority that received them. */
    private function retireStandingDisables(): void
    {
        $this->standingDisableWalk = null;
        if (!$this->standingDisables->isEmpty()) {
            $departing = $this->standingDisables;
            $this->standingDisables = new SplQueue();
            $this->queueDiagnosticRetirement(self::settleStandingDisables($departing));
        }
    }

    /**
     * @param SplQueue $departing Requests displaced by a completed release or authority change
     * @return Generator<int, int> One outcome per retired request
     */
    private static function settleStandingDisables(SplQueue $departing): Generator
    {
        while (!$departing->isEmpty()) {
            yield 0;
            [, , , $reply, $deadlineAtMs] = $departing->dequeue();
            if (self::requestExpired($deadlineAtMs, $reply)) {
                $reply?->expired();
            } else {
                $reply?->refuse(DeliveryRefusalReason::FreezeMismatch);
            }
        }
    }

    /**
     * Clears the leader-side orchestration back to idle.
     *
     * @param bool $notify Whether to wake observers immediately, or leave that to the release publication
     */
    private function resetLeaderState(bool $notify = true): void
    {
        $this->discardLeaderChanges();
        $this->standingFreezeRead = null;
        $this->retireStandingDisables();
        $this->activeFreeze = null;
        $this->pendingRoster = null;
        ++$this->pendingNodesRevision;
        $this->quiesceRoster = null;
        $this->detachRosterPreparation();
        $this->active = false;
        $this->clearLeaderReady();
        $this->promotionIntent = null;
        $this->promotionProof = null;
        $this->replaceLocalCatchUpWork();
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
     * @param bool $windowOnly Whether the decision keeps the current generation, barrier and releases
     * @param bool $terminalRelease Whether this leader explicitly released its occupied target
     * @param ?Closure(): void $onAccepted Detaches the released generation once the publisher has committed it
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function publishIntent(
        FreezeIntent $intent,
        bool $windowOnly = false,
        bool $terminalRelease = false,
        ?Closure $onAccepted = null,
    ): void {
        $published = $this->leaderIntent;
        if (!$windowOnly && $published?->term === $intent->term && $published->releases === $intent->releases) {
            $before = $published->target;
            $after = $intent->target;
            if ($before === $after || ($before !== null && $after !== null && $before->roster === $after->roster
                && $before->preparedDescriptor === $after->preparedDescriptor && $before->phase === $after->phase
                && $before->entryMode === $after->entryMode && $before->barrierClosed === $after->barrierClosed
                && $before->window === $after->window && $before->progressEpoch === $after->progressEpoch
                && $before->progressPositions === $after->progressPositions)) {
                return;
            }
        }
        if ($onAccepted === null) {
            $this->recordLeaderIntent($intent, $published, $windowOnly, $terminalRelease);
            $this->mesh->publishFreezeIntent($intent);
        } else {
            $this->mesh->publishFreezeIntent($intent, function () use ($onAccepted, $intent, $published, $windowOnly, $terminalRelease): void {
                $onAccepted();
                $this->recordLeaderIntent($intent, $published, $windowOnly, $terminalRelease);
            });
        }
        if ($windowOnly) {
            $this->continueSlaveSync();
        } else {
            $this->noteSlaveSyncChanged();
        }
    }

    /**
     * @param FreezeIntent $intent Decision being recorded by the leader
     * @param ?FreezeIntent $published Previous leader decision
     * @param bool $windowOnly Whether the generation and barrier are unchanged
     * @param bool $terminalRelease Whether this leader explicitly released its occupied target
     * @throws PeerTransportException When the combined release evidence is invalid
     */
    private function recordLeaderIntent(FreezeIntent $intent, ?FreezeIntent $published, bool $windowOnly, bool $terminalRelease): void
    {
        FreezePayloadRetirement::bind($intent->releases, $this->deferFreezeRelease);
        if ($this->windowProgressPath?->generation !== $intent->target?->descriptor->freezeId) {
            $this->windowProgressPath = null;
        }
        $previous = $this->leaderIntent?->target;
        $this->windowReduction = null;
        $this->windowReductionDirty = $intent->target !== null && ($this->windowReductionDirty || $this->leaderIntent?->term !== $intent->term
            || $previous?->descriptor->freezeId !== $intent->target->descriptor->freezeId || $previous->phase !== $intent->target->phase
            || $previous->barrierClosed !== $intent->target->barrierClosed);
        if ($this->localWindowEffectIntent !== null && !$this->sameLocalWindowBasis($this->localWindowEffectIntent, $intent)) {
            $this->forgetLocalWindowEffects();
        }
        $this->leaderIntent = $intent;
        if ($published === null || $previous?->window !== $intent->target?->window || !$this->sameLocalWindowBasis($published, $intent)) {
            $this->wakePeerWindowAdmissions();
        }
        if (!$windowOnly) {
            $this->invalidateCatchUpScan();
            $this->detachRosterPreparation();
        }
        $this->rememberDecision($intent, $this->quiesceRoster, $terminalRelease);
    }

    /**
     * Keeps a previously proved target through an empty decision that carries no release for it.
     * Only the process that selected an open full roster can vouch for its completeness.
     *
     * @param FreezeIntent $intent Locally taken or checked while the source held authority
     * @param ?FreezeBarrierRoster $ownRoster Locally selected participants, or null for a received intent
     * @param bool $releasedPrevious Explicit terminal evidence for the preceding target
     * @param ?FreezeIntent $source Original publication when reconciliation supplied the history
     * @throws PeerTransportException When the combined release evidence is invalid
     */
    private function rememberDecision(
        FreezeIntent $intent, ?FreezeBarrierRoster $ownRoster, bool $releasedPrevious = false, ?FreezeIntent $source = null,
    ): void {
        $previous = $this->knownIntent;
        FreezePayloadRetirement::bind($intent->releases, $this->deferFreezeRelease);
        $intent->target?->deferWindowRelease($this->deferFreezeRelease);
        $previousTarget = $previous?->target;
        if ($intent->target === null && $previousTarget !== null && !$releasedPrevious) {
            $releases = $intent->releases->hasReleases() ? $intent->releases : $previous->releases;
            $this->knownIntent = new FreezeIntent($previous->term, $previousTarget, $releases);
            return;
        }
        $this->knownIntent = $intent;
        $target = $intent->target;
        $this->knownTargetSource = $target === null ? null : ($source ?? $intent);
        $this->ownedOpenFullRoster = $target?->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE
            && !$target->barrierClosed ? $ownRoster : null;
        if ($this->ownedOpenFullRoster === null || $this->lateFullPeers?->generation !== $target->descriptor->freezeId) {
            $this->retireRosterAdmissions();
        }
    }

    /**
     * @param ?FreezeReleaseEvidence $releases Prepared release history for a new full round
     * @param ?FreezePreparedDescriptor $descriptor Prepared descriptor carried from an earlier round
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     */
    private function publishLeaderTarget(?FreezeReleaseEvidence $releases = null, ?FreezePreparedDescriptor $descriptor = null): void
    {
        $term = $this->mesh->freezeTerm();
        $view = $this->runtimeView();
        if (!$this->isLeader || $this->mesh->freezeAuthorityId() !== $this->selfNodeId || $term === null
            || $view === null || $this->activeFreeze === null || $this->quiesceRoster === null
            || $this->activeFreeze->freezeId !== $this->runtimeGeneration($view) || $view->entryMode === null
            || $view->phase === StateProtectedModeRuntime::PHASE_DEACTIVATING) {
            return;
        }
        $previous = $this->leaderIntent?->target;
        $same = $previous?->descriptor->freezeId === $this->runtimeGeneration($view);
        $verifying = $view->phase === StateProtectedModeRuntime::PHASE_VERIFYING;
        $target = new FreezeTarget(
            $view->phase,
            $view->entryMode,
            $this->active,
            $this->quiesceRoster,
            $descriptor ?? ($previous?->descriptor === $this->activeFreeze ? $previous->preparedDescriptor : $this->activeFreeze),
            ($same ? $previous->window : null) ?? ($verifying ? new FreezeWindow([], [], null) : null),
            $same ? $previous->progressEpoch : null,
            $same ? $previous->progressPositions : [],
        );
        $this->publishIntent($releases === null ? $this->newIntent($term, $target) : new FreezeIntent($term, $target, $releases));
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
     * @param ?string $generation Locally applied freeze, or null until its effect is known
     * @param string $phase Actual local phase
     * @param bool $ready Local stop or direct window effect
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function publishApplied(?string $generation, string $phase, bool $ready): void
    {
        $applied = $generation === null ? null : new FreezeApplied($generation, $phase, $ready);
        $this->localAppliedGeneration = $generation === null || $phase === StateProtectedModeRuntime::PHASE_INACTIVE
            ? null : $this->runtimeView()?->generationValue()?->rootIdentity();
        if ($applied == $this->localApplied) {
            return;
        }
        $this->localApplied = $applied;
        if ($this->leaderIntent?->target !== null) {
            $this->windowReductionDirty = true;
        }
        $this->mesh->publishFreezeApplied($applied);
        $this->noteSlaveSyncChanged();
    }

    /**
     * @param FreezeIntent $intent Leader decision already checked against consensus
     * @param int $remaining Unspent local catch-up steps
     * @param ?RtWorkBudget $budget Shared allowance for local window preparation and application
     * @throws PeerTransportException When the local fact is invalid or cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When leadership is unavailable
     * @throws RtActionsCollectionNameNullException When the protected-mode collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     */
    private function completeLeaderLocalEffect(FreezeIntent $intent, int &$remaining, ?RtWorkBudget $budget): void
    {
        if ($this->rosterResuming || !$this->ownsIntent($intent)) {
            return;
        }
        $target = $intent->target;
        if ($target === null) {
            $this->applyRelease($intent, null, $remaining, $budget);
            return;
        }
        $view = $this->runtimeView();
        if ($view === null || $this->rosterStopping || $this->localDatabaseWork !== null) {
            return;
        }
        if ($this->workTarget === null || $this->descriptorsMatch($this->workTarget->preparedDescriptor, $target->preparedDescriptor) !== true
            || $this->workTarget->phase !== $target->phase
            || $this->workTarget->entryMode !== $target->entryMode
            || ($this->workTarget !== $target && $this->slaveSyncLocalWork?->databaseVerdict?->complete === false)) {
            $this->replaceLocalCatchUpWork(new ProtectedModeCatchUpWork());
        }
        $this->workTarget = $target;
        $work = $this->slaveSyncLocalWork ??= new ProtectedModeCatchUpWork();
        $this->applyOccupiedTarget(null, $intent, $target, $view, $work, $remaining, $budget);
    }

    /**
     * @param int $term Current leader term
     * @return Generator<int, int, mixed, array{FreezeTarget, FreezeIntent}|false|null> Target and source, or false if the inputs changed
     * @throws PeerTransportException When the inherited target is invalid
     */
    private function promotionTarget(int $term): Generator
    {
        yield 0;
        $known = $this->knownIntent;
        $source = $this->knownTargetSource;
        $target = $known?->target;
        $view = $this->runtimeView();
        if ($target === null || $view === null || $known->term >= $term) {
            return null;
        }
        $released = yield from $known->releases->provesRelease($target->descriptor->freezeId);
        if ($this->knownIntent !== $known) {
            return false;
        }
        if ($released) {
            return null;
        }
        $phase = $view->phase;
        $basis = $view->generationValue()?->rootIdentity();
        $isCurrent = fn (): bool => $this->knownIntent === $known && $this->runtimeView()?->getState() === $view->getState()
            && $view->phase === $phase && $view->generationValue()?->rootIdentity()->get() === $basis?->get();
        $generation = yield from $this->prepareRuntimeGeneration($view, $isCurrent);
        if (!$isCurrent()) {
            return false;
        }
        if ($phase !== StateProtectedModeRuntime::PHASE_INACTIVE) {
            $same = $this->activeFreeze !== null && $view->entryMode === $target->entryMode
                && (yield from $target->preparedDescriptor->matches($this->activeFreeze));
            if ($same && $view->phase === StateProtectedModeRuntime::PHASE_VERIFYING && $target->phase !== $view->phase) {
                return null;
            }
            if (!$same) {
                if ($generation === null || (yield from FreezeScannedText::equal($generation, $target->descriptor->freezeId))) {
                    return null;
                }
                $released = yield from $known->releases->provesRelease($generation);
                if (!$released && (yield from $this->proveRefreeze($view, $target, $known->releases)) === RefreezeProof::Unrelated) {
                    return $isCurrent() ? null : false;
                }
            }
        }
        if (!$isCurrent()) {
            return false;
        }
        $target = $target->withWindow($target->window, null, $target->progressPositions);
        if ($target->barrierClosed || $target->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW) {
            return [$target, $source];
        }
        // A follower's copy cannot certify the last version of a roster that could still grow.
        if ($this->ownedOpenFullRoster === null) {
            Logger::warning("Protected mode: node '{$this->selfNodeId}' cannot prove the full barrier roster for '{$target->descriptor->freezeId}'");
            return null;
        }
        return [new FreezeTarget(
            $target->phase, $target->entryMode, false, $this->ownedOpenFullRoster, $target->preparedDescriptor, null,
            progressSeen: $target->progressPositions,
        ), $source];
    }

    /**
     * Settles the local phase of a known target before publishing a decision in this term.
     * A stopped roster remains stopped and an outstanding walk reports through its existing slot.
     *
     * @param int $term Current leader term
     * @param int $remaining Unspent diagnostic steps of this dispatch
     * @param ?RtWorkBudget $budget Shared allowance for local window preparation and application
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     * @throws PeerTransportException When the target or applied fact cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     * @throws RtActionsCollectionNameNullException When the protected-mode collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     * @throws EventLoopException When the local roster work cannot be scheduled
     */
    private function advanceLeaderPromotion(int $term, int &$remaining, ?RtWorkBudget $budget): void
    {
        $this->advanceAcceptedDecisions($remaining, $budget);
        if (!$this->acceptedDecisions->isEmpty()) {
            $this->noteSlaveSyncChanged();
            return;
        }
        if ($this->promotionIntent?->term !== $term || $this->slaveSyncLocalWork?->promotionSource !== $this->knownTargetSource) {
            if ($this->promotionProof === null || $this->promotionProofTerm !== $term) {
                $this->promotionProof = $this->promotionTarget($term);
                $this->promotionProofTerm = $term;
            }
            $proof = $this->promotionProof;
            if ($budget === null) {
                $synchronous = PHP_INT_MAX;
                self::advanceWalk($proof, $synchronous);
            } else {
                self::advanceWalk($proof, $remaining, $budget);
            }
            if ($proof->valid()) {
                $this->noteSlaveSyncChanged();
                return;
            }
            $this->promotionProof = null;
            $selection = $proof->getReturn();
            if ($selection === false || !$this->holdsFreezeTerm($term)) {
                $this->noteSlaveSyncChanged();
                return;
            }
            [$target, $source] = $selection ?? [null, null];
            $this->promotionIntent = $this->newIntent($term, $target);
            $this->replaceLocalCatchUpWork(new ProtectedModeCatchUpWork($source));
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
        if ($budget !== null && ($remaining === 0 || $budget->availableSteps() === 0)) {
            $this->noteSlaveSyncChanged();
            return;
        }
        $work = $this->slaveSyncLocalWork;
        $this->applyOccupiedTarget(null, $intent, $target, $view, $work, $remaining, $budget);
        $needsBarrierFact = $target->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW
            || $target->phase !== StateProtectedModeRuntime::PHASE_VERIFYING;
        if (!$this->isLocalWorkCurrent(null, $intent, $work) || !$this->localFactMatchesTarget($target)
            || $this->localApplied->phase !== $target->phase || ($needsBarrierFact && !$this->localApplied->barrierReady)) {
            return;
        }
        $roster = $target->roster;
        if (!$target->barrierClosed && $this->lateFullPeers?->generation === $target->descriptor->freezeId) {
            $roster = $this->prepareOpenRoster($roster, $remaining, $budget);
            if ($roster === null) {
                return;
            }
        } elseif (!self::takeLeaderStep($remaining, $budget)) {
            $this->noteSlaveSyncChanged();
            return;
        }
        if (!$this->isLocalWorkCurrent(null, $intent, $work)) {
            return;
        }
        $this->activeFreeze = $target->descriptor;
        $this->active = $target->barrierClosed;
        $this->quiesceRoster = $roster;
        $this->inheritedObservers = $roster;
        $this->promotionIntent = null;
        $this->replaceLocalCatchUpWork();
        $this->publishIntent(new FreezeIntent($term, new FreezeTarget(
            $target->phase, $target->entryMode, $target->barrierClosed, $roster, $target->preparedDescriptor,
            $target->window, null, $target->progressPositions,
        ), $intent->releases));
        $this->noteOrchestrationChanged();
    }

    /**
     * Scans a finite cohort. A changed input cues another pass before it can close a barrier.
     *
     * @param float $monotonicNow Current process time in seconds
     * @param ?RtWorkBudget $budget Shared allowance for window reduction and storage retirement
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     * @throws RtActionsCollectionNameNullException When the protected-mode collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     * @throws EventLoopException When the native deadline or local roster work cannot be scheduled
     */
    private function advanceSlaveSyncRequests(float $monotonicNow, ?RtWorkBudget $budget = null): void
    {
        $remaining = self::SYNC_REQUESTS_PER_STEP;
        if ($remaining > 0 && !$this->diagnosticWork->isEmpty()) {
            $diagnosticSteps = min($remaining, self::DIAGNOSTIC_CATCH_UP_STEPS, intdiv($budget?->availableSteps() ?? $remaining, 2));
            $this->advanceDiagnosticWork($diagnosticSteps, $budget);
            $remaining -= $diagnosticSteps;
        }
        $this->advanceLocalWindowAdmissions($remaining, $budget);
        $this->advanceLeaderCatchUp($monotonicNow, $remaining, $budget);
        $this->advanceDiagnosticWork($remaining, $budget);
        $term = $this->mesh->freezeTerm();
        $ownsTerm = $term !== null && $this->holdsFreezeTerm($term);
        $windowDirty = $this->leaderIntent?->target !== null && $this->windowReductionDirty && $this->windowProgressMarkWait === null;
        $dirty = $this->slaveSyncDirty || $windowDirty;
        $unfinished = $this->slaveSyncScan !== null || $this->observerPreparation !== null || $this->rosterExtension !== null
            || !$this->replacementProofs->isEmpty() || $this->windowReduction !== null
            || (($remaining === 0 || $budget?->availableSteps() === 0) && $dirty);
        if (!$this->diagnosticWork->isEmpty() || ($ownsTerm && $unfinished)) {
            $this->continueSlaveSync();
        } elseif ($ownsTerm && $dirty && $this->slaveSyncLoop !== null) {
            $this->slaveSyncReady = true;
            $this->slaveSyncWork?->markReady();
        }
    }

    /**
     * @param float $monotonicNow Current process time in seconds
     * @param int $remaining Unspent diagnostic steps of this dispatch
     * @param ?RtWorkBudget $budget Shared freeze allowance for window reduction
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     * @throws RtActionsCollectionNameNullException When the protected-mode collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     * @throws EventLoopException When the native deadline or local roster work cannot be scheduled
     */
    private function advanceLeaderCatchUp(float $monotonicNow, int &$remaining, ?RtWorkBudget $budget): void
    {
        $term = $this->mesh->freezeTerm();
        if ($term === null || $this->mesh->freezeAuthorityId() !== $this->selfNodeId) {
            $this->discardLeaderChanges();
            $this->standingFreezeRead = null;
            $this->retireStandingDisables();
            $this->syncLocalWindowProgress(null, null);
            $this->forgetLocalWindowEffects();
            $this->promotionProof = null;
            $this->windowReduction = null;
            $this->windowReductionDirty = false;
            $this->windowInputPending = false;
            $this->reportFreshness?->__invoke(false);
            $this->retireLeaderReady();
            $this->invalidateCatchUpScan();
            $this->slaveSyncDirty = false;
            $this->slaveSyncTimer?->armAt(null);
            return;
        }
        if ($this->standingFreezeRead !== null) {
            $read = $this->standingFreezeRead;
            self::advanceWalk($read, $remaining, $budget);
            if ($read->valid()) {
                $this->continueSlaveSync();
                return;
            }
            $this->standingFreezeRead = null;
            if (!$read->getReturn()) {
                $this->adoptStandingFreeze();
                $this->continueSlaveSync();
                return;
            }
        }
        if ($this->leaderRelease === null && ($this->standingDisableWalk !== null || !$this->standingDisables->isEmpty())) {
            $walk = $this->standingDisableWalk ??= $this->walkStandingDisables($term);
            self::advanceWalk($walk, $remaining, $budget);
            if ($walk->valid()) {
                $this->continueSlaveSync();
                return;
            }
            $this->standingDisableWalk = null;
        }
        if ($this->leaderRound !== null || $this->leaderRelease !== null) {
            $this->advanceLeaderChanges($term, $remaining, $budget);
            if ($this->leaderRound !== null || $this->leaderRelease !== null) {
                if ($this->leaderRound !== null && isset($this->rtWaits[$this->leaderRound])) {
                    $this->slaveSyncDirty = false;
                } else {
                    $this->noteSlaveSyncChanged();
                }
                return;
            }
        }
        if (!$this->standingDisables->isEmpty()) {
            $this->continueSlaveSync();
            return;
        }
        if ($this->leaderIntent?->term !== $term) {
            $this->slaveSyncDirty = false;
            $this->advanceLeaderPromotion($term, $remaining, $budget);
        }
        $intent = $this->leaderIntent;
        if ($intent === null || !$this->ownsIntent($intent)) {
            return;
        }
        $target = $intent->target;
        if ($target === null) {
            $this->windowReductionDirty = false;
            $this->windowInputPending = false;
            $this->syncLocalWindowProgress(null, null);
        }
        $verifying = $target?->phase === StateProtectedModeRuntime::PHASE_VERIFYING;
        $reduceWindow = $target !== null && ($this->windowInputPending || $this->windowReduction !== null
            || ($verifying && $this->windowReductionDirty));
        $localSteps = min($remaining, $budget?->availableSteps() ?? $remaining);
        if ($verifying && ($reduceWindow || $this->slaveSyncDirty || $this->slaveSyncScan !== null)) {
            // The local 101 walk has already used its share. Leave room for both leader walks.
            $localSteps -= intdiv($localSteps, 2);
        } elseif ($reduceWindow) {
            $localSteps = min($localSteps, intdiv(self::SYNC_REQUESTS_PER_STEP, 2));
        }
        $remaining -= $localSteps;
        $this->completeLeaderLocalEffect($intent, $localSteps, $budget);
        $this->refreshLocalFreshness();
        $remaining += $localSteps;
        $checkClosedReady = $target?->barrierClosed === true && $budget !== null && $remaining > 1 && $budget->availableSteps() > 1;
        if ($checkClosedReady && $this->ownsIntent($intent)) {
            $this->advanceLeaderReady($remaining, $budget);
        }
        if (!$this->ownsIntent($intent) || !$this->advanceObservationSetup($intent, $remaining, $budget)) {
            return;
        }
        if ($this->lateFullPeers !== null) {
            $this->extendOpenRoster($intent, $remaining, $budget);
            if (!$this->ownsIntent($intent) || $this->rosterExtension !== null) {
                return;
            }
        }
        if (!$checkClosedReady && ($budget === null || (!$this->slaveSyncDirty && $this->slaveSyncScan === null))) {
            $this->advanceLeaderReady($remaining, $budget);
        }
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
        if ($this->leaderBarrierIntent !== null && $this->leaderBarrierIntent !== $intent) {
            $this->clearBarrierWrite();
        }
        if ($scan === null) {
            if ($this->leaderBarrierIntent === $intent && $this->pendingRoster === null
                && $this->barrierFactMatches($target, $this->localApplied)) {
                $this->closeBarrier($intent, $remaining, $budget);
            }
            if ($target !== null && $this->ownsIntent($intent)) {
                $this->advanceWindowReduction($intent, $remaining, $budget);
            }
            return;
        }

        $this->slaveSyncNow = $monotonicNow;
        $scanSteps = $reduceWindow && $remaining > 1 ? intdiv($remaining, 2) : $remaining;
        $remaining -= $scanSteps;
        self::advanceWalk($scan, $scanSteps, $budget);
        $remaining += $scanSteps;
        if ($scan !== $this->slaveSyncScan || !$this->ownsIntent($intent)) {
            return;
        }
        if ($scan->valid()) {
            if ($reduceWindow) {
                $this->advanceWindowReduction($intent, $remaining, $budget);
            }
            return;
        }
        if ($this->slaveSyncDirty) {
            $this->invalidateCatchUpScan();
            if ($target !== null) {
                $this->advanceWindowReduction($intent, $remaining, $budget);
            }
            return;
        }
        if (!self::takeLeaderStep($remaining, $budget)) {
            return;
        }
        $this->slaveSyncScan = null;
        $pending = $this->takeScannedPending();
        if ($this->scanPendingChanged || $this->pendingRoster?->count() !== $pending?->count()) {
            $this->pendingRoster = $pending;
            ++$this->pendingNodesRevision;
            $this->noteOrchestrationChanged();
        }
        if ($target !== null && !$target->barrierClosed && $this->pendingRoster === null && !$this->slaveSyncDirty
            && $this->barrierFactMatches($target, $this->localApplied) && $this->ownsIntent($intent)) {
            $this->closeBarrier($intent, $remaining, $budget);
        }
        $this->advanceLeaderReady($remaining, $budget);
        $this->armCatchUpDeadline();
        if ($target !== null && $this->ownsIntent($intent)) {
            $this->advanceWindowReduction($intent, $remaining, $budget);
        }
    }

    /**
     * @param FreezeIntent $intent Current authority to reduce against
     * @param int $remaining Unspent catch-up steps
     * @param ?RtWorkBudget $budget Shared freeze allowance for window reduction
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     * @throws EnvException When leadership or placement cannot be read
     * @throws PeerTransportException When a freeze decision cannot be formed or published
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws RtActionsCollectionNameNullException When the protected-mode row is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the row
     * @throws EventLoopException When the local phase work or a deadline cannot be scheduled
     */
    private function advanceWindowReduction(FreezeIntent $intent, int &$remaining, ?RtWorkBudget $budget): void
    {
        if ($this->windowProgressMarkWait !== null) {
            if ($this->isCurrentWindowReduction($this->windowProgressMarkWait)) {
                return;
            }
            $this->cancelWindowProgressMark();
        }
        if ($this->windowReduction === null && $this->windowReductionDirty && $remaining > 0) {
            $this->windowReductionDirty = false;
            $this->windowInputPending = false;
            $this->windowReduction = $this->reduceWindowInputs($intent);
        }
        $walk = $this->windowReduction;
        if ($walk === null || $remaining === 0) {
            return;
        }
        self::advanceWalk($walk, $remaining, $budget);
        if ($this->windowReduction !== $walk || $walk->valid()) {
            return;
        }
        $this->windowReduction = null;
        $result = $walk->getReturn();
        if ($result !== null) {
            $this->applyWindowReduction($result);
        }
    }

    /**
     * @param FreezeIntent $intent Current authority and target
     * @param int $remaining Unspent diagnostic steps
     * @param ?RtWorkBudget $budget Shared allowance for release-proof comparison
     * @return bool Whether discovery and previously accepted proof are caught up
     * @throws EnvException When current leadership cannot be read
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     */
    private function advanceObservationSetup(FreezeIntent $intent, int &$remaining, ?RtWorkBudget $budget): bool
    {
        while ($remaining > 0 && !$this->replacementProofs->isEmpty()) {
            $proof = $this->replacementProofs->bottom();
            self::advanceWalk($proof, $remaining, $budget);
            if ($proof->valid()) {
                return false;
            }
            $this->replacementProofs->dequeue();
        }
        if (!$this->replacementProofs->isEmpty()) {
            return false;
        }
        if ($this->observerPreparation === null && ($this->initialObservers !== [] || $this->inheritedObservers !== null)) {
            $this->observerPreparation = $this->prepareObservers($intent->term, $this->initialObservers, $this->inheritedObservers);
            $this->initialObservers = [];
            $this->inheritedObservers = null;
        }
        $setup = $this->observerPreparation;
        if ($setup !== null) {
            self::advanceWalk($setup, $remaining, $budget);
            if ($setup->valid()) {
                return false;
            }
            $this->observerPreparation = null;
        }
        return true;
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
     * @param ?RtWorkBudget $budget Shared freeze allowance for expansion
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     * @throws PeerTransportException When the expanded target cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     */
    private function extendOpenRoster(FreezeIntent $intent, int &$remaining, ?RtWorkBudget $budget): void
    {
        $target = $intent->target;
        if ($target === null || $target->barrierClosed || $target->entryMode !== StateProtectedModeRuntime::ENTRY_MODE_FREEZE
            || $this->lateFullPeers?->generation !== $target->descriptor->freezeId) {
            $this->retireRosterAdmissions();
            return;
        }
        $roster = $this->prepareOpenRoster($target->roster, $remaining, $budget);
        if ($roster !== null && $this->ownsIntent($intent) && $roster->count() !== $target->roster->count()) {
            $this->quiesceRoster = $roster;
            $this->publishLeaderTarget();
            $this->noteOrchestrationChanged();
        }
    }

    /**
     * @param FreezeBarrierRoster $original Published full participants
     * @param int $remaining Unspent diagnostic steps
     * @param ?RtWorkBudget $budget Shared freeze allowance for participants
     * @return ?FreezeBarrierRoster Completed roster, or null until the finite walk completes
     * @throws PeerTransportException When the expanded roster is invalid
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     */
    private function prepareOpenRoster(FreezeBarrierRoster $original, int &$remaining, ?RtWorkBudget $budget): ?FreezeBarrierRoster
    {
        if ($this->rosterExtension === null) {
            $original->deferRelease($this->deferFreezeRelease);
            $this->rosterExtension = FreezeBarrierRoster::prepare($this->walkOpenRoster($original, $this->lateFullPeers), allowSkipped: true);
        }
        $extension = $this->rosterExtension;
        self::advanceWalk($extension, $remaining, $budget);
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

    /** @param Generator<int, ?int> $release Detached freeze storage to retire in later portions */
    private function queueDiagnosticRetirement(Generator $release): void
    {
        $this->diagnosticWork->enqueue($release);
        if ($this->slaveSyncLoop !== null && !$this->slaveSyncContinuation && !$this->slaveSyncAdvancing) {
            $this->slaveSyncReady = true;
            $this->slaveSyncWork?->markReady();
        }
    }

    /**
     * @param Generator<int, int, ?bool, ?FreezeBarrierRoster> $preparation Abandoned roster preparation
     * @return Generator<int, int> Release prepared members in their paid portions
     */
    private static function retireRosterPreparation(Generator $preparation): Generator
    {
        yield 0;
        if ($preparation->valid()) {
            $preparation->send(false);
            while ($preparation->valid()) {
                yield $preparation->current();
                $preparation->next();
            }
        }
    }

    /**
     * @param FreezeIntent $intent Current target and release evidence
     * @param int $limit Observer cohort size at the start of this pass
     * @return Generator<int, ?int> Visits and release lookups, charged for the examined bytes
     * @throws EnvException When current leadership or timeout cannot be read
     */
    private function walkCatchUpPeers(FreezeIntent $intent, int $limit): Generator
    {
        $target = $intent->target;
        $pendingScan = $target !== null && !$target->barrierClosed;
        yield from FreezePayloadRetirement::portions($pendingScan ? strlen($this->selfNodeId) : 0);
        if ($pendingScan) {
            if ($target->roster->contains($this->selfNodeId) && !$this->barrierFactMatches($target, $this->localApplied)) {
                $this->recordPendingNode($this->selfNodeId);
            }
        }
        // A window-only publication keeps this cursor and its original barrier and release evidence.
        for ($offset = 0; $offset < $limit && $this->slaveSyncScan !== null && $this->holdsFreezeTerm($intent->term); ++$offset) {
            $peer = $this->catchUpPeers->inOrder[$offset];
            if ($pendingScan) {
                yield from FreezePayloadRetirement::portions(strlen($peer->id));
            }
            $visit = yield from $this->beginPeerCatchUpVisit($peer, $intent);
            if ($visit === null) {
                return;
            }
            [$held, $fact, $trackedTarget, $applied] = $visit;
            $boundary = $peer->boundary();
            $cursor = '';
            if (!$pendingScan) {
                yield;
            }
            while ($this->replacementProofs->isEmpty() && $this->slaveSyncScan !== null && $this->holdsFreezeTerm($intent->term)
                && ($generation = $peer->next($cursor)) !== null && strcmp($generation->position, $boundary) <= 0) {
                if ($pendingScan) {
                    yield;
                }
                $cursor = $generation->position;
                $release = null;
                if (strlen($generation->id) > FreezePayloadRetirement::BYTES_PER_STEP) {
                    $lookup = $intent->releases->provesRelease($generation->id);
                    foreach ($lookup as $bytes) {
                        yield $bytes;
                    }
                    if (!$this->holdsFreezeTerm($intent->term) || $peer->generation($generation->id) !== $generation) {
                        return;
                    }
                    $release = $lookup->getReturn();
                }
                yield from $this->observePeerCatchUp($peer, $generation, $intent, $this->slaveSyncNow, $release,
                    $held, $fact, $generation === $trackedTarget, $applied);
                if (!$pendingScan) {
                    yield;
                }
            }
        }
        if ($pendingScan) {
            yield;
        }
    }

    /** @param string $nodeId Selected node still owed a physical fact, paid by the visit */
    private function recordPendingNode(string $nodeId): void
    {
        if (isset($this->scanPending[$nodeId])) {
            return;
        }
        $this->scanPending[$nodeId] = true;
        $this->scanPendingOrder[] = $nodeId;
        $this->scanPendingChanged = $this->scanPendingChanged || $this->pendingRoster?->contains($nodeId) !== true;
    }

    /** @return ?FreezeBarrierRoster Transfers the exclusively owned pending scan storage, even if canceled */
    private function takeScannedPending(): ?FreezeBarrierRoster
    {
        if ($this->scanPendingOrder === []) {
            return null;
        }
        $pending = FreezeBarrierRoster::fromPreparedNodes($this->scanPendingOrder, $this->scanPending, $this->deferFreezeRelease);
        $this->scanPendingOrder = [];
        $this->scanPending = [];
        return $pending;
    }

    /** Detaches an incomplete result before the next authority or target can use it. */
    private function invalidateCatchUpScan(): void
    {
        $this->slaveSyncScan = null;
        $this->takeScannedPending();
    }

    /** @param array<array-key, true|FreezeWindowSessionNotice> $pending Detached barrier result or notice cohort */
    private function retirePending(array $pending): void
    {
        if ($pending !== []) {
            $this->queueDiagnosticRetirement(self::walkPendingRetirement($pending));
        }
    }

    /**
     * @param array<array-key, true|FreezeWindowSessionNotice> $pending Detached barrier result or notice cohort
     * @return Generator<int, void> Release one member per step
     */
    private static function walkPendingRetirement(array $pending): Generator
    {
        yield;
        while ($pending !== []) {
            $entry = array_pop($pending);
            if ($entry instanceof FreezeWindowSessionNotice) {
                $entry->finish();
            }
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

    /**
     * @param int $remaining Steps left for independent diagnostic work
     * @param ?RtWorkBudget $budget Shared freeze allowance for retirement
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     */
    private function advanceDiagnosticWork(int $remaining, ?RtWorkBudget $budget = null): void
    {
        $queue = $this->diagnosticWork;
        while ($remaining > 0 && $this->diagnosticWork === $queue && !$queue->isEmpty()) {
            $work = $queue->bottom();
            self::advanceWalk($work, $remaining, $budget);
            if ($work->valid()) {
                break;
            }
            $queue->dequeue();
        }
    }

    /**
     * @param SplQueue<Generator<int, ?int>> $departing Original diagnostic queue with cursors at their accepted positions
     * @return Generator<int, ?int> Each dispatch step advances one cursor or removes a completed entry
     */
    private static function walkDiagnosticHandoff(SplQueue $departing): Generator
    {
        yield;
        while (!$departing->isEmpty()) {
            $work = $departing->bottom();
            while ($work->valid()) {
                yield $work->current();
                $work->next();
            }
            $departing->dequeue();
            yield;
        }
    }

    /**
     * @param Generator<int, int|FreezeWindowWritePause|null> $walk Work yielding the next byte cost or a capacity wait
     * @param int $remaining Unspent diagnostic steps
     * @param ?RtWorkBudget $budget Shared allowance if this walk runs on the freeze work boundary
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     */
    private static function advanceWalk(Generator $walk, int &$remaining, ?RtWorkBudget $budget = null): void
    {
        while ($remaining > 0 && $walk->valid()) {
            $bytes = $walk->current() ?? 0;
            if ($bytes === FreezeWindowWritePause::RtCapacity || ($budget !== null && $budget->takeExact($bytes) === null)) {
                break;
            }
            --$remaining;
            $walk->next();
        }
    }

    /**
     * @param int $remaining Unspent leader steps
     * @param ?RtWorkBudget $budget Shared freeze allowance
     * @return bool Whether an indivisible leader action can proceed
     * @throws InvalidArgumentException Never: a structural step has no byte cost
     */
    private static function takeLeaderStep(int &$remaining, ?RtWorkBudget $budget): bool
    {
        if ($budget === null) {
            return true;
        }
        if ($remaining === 0 || $budget->takeExact() === null) {
            return false;
        }
        --$remaining;
        return true;
    }

    /**
     * @param ?FreezeTarget $target Current barrier decision
     * @param ?FreezeApplied $fact Installed physical effect
     * @param ?bool $peerMatches Paid generation verdict for the peer fact
     * @return bool Whether this generation has the required physical effect
     */
    private function barrierFactMatches(?FreezeTarget $target, ?FreezeApplied $fact, ?bool $peerMatches = null): bool
    {
        if ($target === null || $fact === null || !$fact->barrierReady
            || !($peerMatches ?? ($fact === $this->localApplied && $this->localFactMatchesTarget($target)))) {
            return false;
        }
        return $target->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW
            ? $fact->phase === StateProtectedModeRuntime::PHASE_VERIFYING
            : in_array($fact->phase, [StateProtectedModeRuntime::PHASE_ACTIVATING, StateProtectedModeRuntime::PHASE_ACTIVE], true);
    }

    /**
     * @param ?FreezeTarget $target Current accepted target
     * @param ?FreezeApplied $fact Current peer's independently decoded fact
     * @return Generator<int, int, mixed, bool> Exact generation comparison in paid portions
     */
    private function peerFactMatchesGeneration(?FreezeTarget $target, ?FreezeApplied $fact): Generator
    {
        if ($target === null || $fact === null) {
            return false;
        }
        $descriptor = $target->preparedDescriptor;
        $cached = $this->peerAppliedGenerations[$fact] ?? null;
        if ($cached !== null && $cached[0]->get() === $descriptor) {
            return $cached[1];
        }
        $generation = $descriptor->value->freezeId;
        $same = strlen($generation) <= self::SHORT_RUNTIME_TEXT_BYTES ? $generation === $fact->freezeId
            : (yield from FreezeScannedText::equal($generation, $fact->freezeId));
        $this->peerAppliedGenerations[$fact] = [WeakReference::create($descriptor), $same];

        return $same;
    }

    /**
     * @param ProtectedModeCatchUpPeer $peer Observed peer
     * @param FreezeIntent $intent Current topic decision
     * @return Generator<int, int, mixed, ?array{?PeerNodeSession, ?FreezeApplied, ?ProtectedModeCatchUpGeneration, bool}> Proved visit
     * @throws EnvException When current leadership cannot be read
     */
    private function beginPeerCatchUpVisit(ProtectedModeCatchUpPeer $peer, FreezeIntent $intent): Generator
    {
        $held = $this->mesh->freezeSession($peer->id);
        $fact = $held === null ? null : $this->mesh->freezePicture($held)?->applied;
        $target = $intent->target;
        $check = $this->peerFactMatchesGeneration($target, $fact);
        $suspended = $check->valid();
        $same = $suspended ? (yield from $check) : $check->getReturn();
        if ($this->slaveSyncScan === null || !$this->holdsFreezeTerm($intent->term)) {
            return null;
        }
        if ($suspended && !$this->isCurrentPeerCatchUpFact($peer, $held, $fact)) {
            $this->noteSlaveSyncChanged();
            return null;
        }
        $occupied = $fact !== null && $fact->phase !== StateProtectedModeRuntime::PHASE_INACTIVE;
        if ($occupied && !$same) {
            $peer->remember($fact->freezeId, null);
        }
        $selected = $target?->roster->contains($peer->id) ?? false;
        $targetGeneration = $target?->descriptor->freezeId;
        $trackedTarget = null;
        if ($targetGeneration !== null && ($selected || ($same && $occupied) || $peer->generation($targetGeneration) !== null)) {
            $trackedTarget = $peer->remember($targetGeneration, $target->descriptor->operation);
        }
        if ($selected && !$target->barrierClosed && !$this->barrierFactMatches($target, $fact, $same)) {
            $this->recordPendingNode($peer->id);
        }

        return [$held, $fact, $trackedTarget, $this->appliedCatchUpTargetMatches($target, $fact, $same)];
    }

    /**
     * @param ProtectedModeCatchUpPeer $peer Observer that started the visit
     * @param ?PeerNodeSession $held Session captured at the start of the visit
     * @param ?FreezeApplied $fact Fresh fact read from that session
     * @return bool Whether the same session and complete fact still supply the visit
     */
    private function isCurrentPeerCatchUpFact(ProtectedModeCatchUpPeer $peer, ?PeerNodeSession $held, ?FreezeApplied $fact): bool
    {
        return $this->mesh->freezeSession($peer->id) === $held && ($held === null || $this->mesh->freezePicture($held)?->applied === $fact);
    }

    /**
     * @param ProtectedModeCatchUpPeer $peer Observed peer
     * @param ProtectedModeCatchUpGeneration $generation One generation justified for that peer
     * @param FreezeIntent $intent Current topic decision
     * @param float $now Current monotonic time
     * @param ?bool $release Previously resolved proof for a long generation
     * @param ?PeerNodeSession $held Original session carrying the observed fact
     * @param ?FreezeApplied $fact Its latest applied fact at the start of the visit
     * @param bool $isTarget Whether the observed generation is selected by the current intent
     * @param bool $applied Whether the peer's fact proved the selected generation
     * @return Generator<int, int> Paid terminal comparison before settling the obligation
     * @throws EnvException When the timeout configuration cannot be read
     */
    private function observePeerCatchUp(
        ProtectedModeCatchUpPeer $peer,
        ProtectedModeCatchUpGeneration $generation,
        FreezeIntent $intent,
        float $now,
        ?bool $release,
        ?PeerNodeSession $held,
        ?FreezeApplied $fact,
        bool $isTarget,
        bool $applied,
    ): Generator {
        $target = $intent->target;
        if (!$isTarget && !($release ?? $intent->allowsRelease($generation->id))) {
            $generation->deadline = null;
            $generation->alerted = false;
            return;
        }
        if (!$this->isCurrentPeerCatchUpFact($peer, $held, $fact)) {
            return;
        }
        if (!$isTarget && $fact?->phase === StateProtectedModeRuntime::PHASE_INACTIVE) {
            if (strlen($generation->id) <= self::SHORT_RUNTIME_TEXT_BYTES) {
                $same = $fact->freezeId === $generation->id;
            } else {
                $same = yield from FreezeScannedText::equal($fact->freezeId, $generation->id);
                if (!$this->holdsFreezeTerm($intent->term) || !$this->isCurrentPeerCatchUpFact($peer, $held, $fact)) {
                    return;
                }
            }
            if ($same) {
                $peer->settle($generation->id);
                return;
            }
        }
        $phase = $isTarget ? $target->phase : StateProtectedModeRuntime::PHASE_INACTIVE;
        if ($isTarget && $fact?->phase === $phase && $applied) {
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
     * @param bool $same Paid verdict that the fact names the target generation
     * @return bool Whether the peer has applied this generation
     */
    private function appliedCatchUpTargetMatches(?FreezeTarget $target, ?FreezeApplied $fact, bool $same): bool
    {
        return $this->barrierFactMatches($target, $fact, $same)
            || ($same && $target?->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE
                && $target->phase === StateProtectedModeRuntime::PHASE_VERIFYING
                && $fact?->phase === StateProtectedModeRuntime::PHASE_VERIFYING);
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
     * @param int $remaining Unspent catch-up steps
     * @param ?RtWorkBudget $budget Current native catch-up share, when attached
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     * @throws RtActionsCollectionNameNullException When the protected-mode collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     */
    private function closeBarrier(FreezeIntent $intent, int &$remaining, ?RtWorkBudget $budget): void
    {
        $target = $intent->target;
        $prepared = null;
        if ($target?->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE
            && $budget !== null && $this->executor instanceof DaemonProtectedModeExecutor) {
            $view = $this->runtimeView();
            if ($view === null || isset($this->rtWaits[$intent])) {
                return;
            }
            $this->leaderBarrierIntent = $intent;
            $this->leaderBarrierWrite ??= $this->preparePhaseWrite($view->actions->prepareActive());
            self::advanceWalk($this->leaderBarrierWrite, $remaining, $budget);
            if (!$this->leaderBarrierWrite->valid()) {
                $prepared = $this->leaderBarrierWrite->getReturn();
                if (!$prepared?->isCurrent($view)) {
                    $this->leaderBarrierWrite = null;
                    $prepared = null;
                }
            }
            if ($prepared === null || !self::takeLeaderStep($remaining, $budget)) {
                $this->continueSlaveSync();
                return;
            }
            if (!$this->ownsIntent($intent) || $this->runtimeView()?->freezeGenerationBasis() !== $view->freezeGenerationBasis()) {
                $this->clearBarrierWrite();
                return;
            }
        }
        // The selected set is closed from this decision, including during local RT publication.
        $this->active = true;
        if ($target?->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE) {
            try {
                $this->executor->enterActive($prepared);
            } catch (RtWriteBackpressureException $failure) {
                $this->active = false;
                if ($prepared === null) {
                    throw $failure;
                }
                $this->parkLocalRtWrite($intent);
                return;
            } catch (Throwable $failure) {
                if ($this->leaderIntent === $intent && $this->runtimeView()?->phase === StateProtectedModeRuntime::PHASE_ACTIVATING) {
                    $this->active = false;
                }
                throw $failure;
            }
        }
        $this->clearBarrierWrite();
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

    /** Releases a superseded full barrier's exact phase write and capacity wait. */
    private function clearBarrierWrite(): void
    {
        if ($this->leaderBarrierIntent !== null) {
            $this->cancelLocalRtWait($this->leaderBarrierIntent);
        }
        $this->leaderBarrierIntent = null;
        $this->leaderBarrierWrite = null;
    }

    /**
     * @param string $fromNodeId Node whose enable can be answered after closure
     * @param ?PeerNodeSession $held Session that admitted a peer enable
     * @param ?PeerRequestReply $reply Original peer request's answer
     * @param ?int $deadlineAtMs Deadline before admitting this enable to the barrier
     * @return bool Whether the authority and reply were retained for the barrier
     * @throws EnvException When current leadership cannot be read
     */
    private function queueReady(string $fromNodeId, ?PeerNodeSession $held, ?PeerRequestReply $reply, ?int $deadlineAtMs): bool
    {
        if (self::requestExpired($deadlineAtMs, $reply)) {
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
        if ($this->activeFreeze !== $freeze || ($this->readyTerm !== null && $this->leaderReadyReply !== $reply)) {
            $reply?->refuse(DeliveryRefusalReason::FreezeConflict);
            return false;
        }
        if (self::requestExpired($deadlineAtMs, $reply)) {
            $reply?->expired();
            return false;
        }
        if ($held === null && $fromNodeId !== $this->selfNodeId) {
            return true;
        }
        $this->readySession = $held;
        $this->readyTerm = $term;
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

    /** @param DeliveryRefusalReason $reason Why this enable can no longer earn ready */
    private function cancelLeaderReady(DeliveryRefusalReason $reason): void
    {
        $this->detachLeaderReady($reason)();
    }

    /**
     * @param DeliveryRefusalReason $reason Why the departing enable can no longer earn ready
     * @return Closure(): void Settlement of only this ready, including its original local relay address
     */
    private function detachLeaderReady(DeliveryRefusalReason $reason): Closure
    {
        $term = $this->readyTerm;
        $reply = $this->leaderReadyReply;
        $freeze = $this->activeFreeze;
        $this->clearLeaderReady();
        return static function () use ($term, $reply, $freeze, $reason): void {
            if ($reply !== null) {
                if ($reply->isPendingDeferred()) {
                    $reply->refuse($reason);
                }
                return;
            }
            if ($term !== null && $freeze !== null) {
                Hilos::$cluster?->protectedModeInitiatorRelay()?->deliverProtectedModeRefused(
                    $freeze->initiatorAgentType,
                    $freeze->initiatorAgentIndex === null ? null : (string)$freeze->initiatorAgentIndex,
                    ProtectedModeRefusalCopy::forReason($reason),
                );
            }
        };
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
     * @param int $remaining Unspent leader steps
     * @param ?RtWorkBudget $budget Shared allowance for the placement visit and ready decision
     * @throws InvalidArgumentException Never: a structural step has no byte cost
     * @throws EnvException When current authority or initiator placement is unavailable
     */
    private function advanceLeaderReady(int &$remaining, ?RtWorkBudget $budget): void
    {
        if ($this->readyTerm === null) {
            return;
        }
        if (!self::takeLeaderStep($remaining, $budget)) {
            $this->continueSlaveSync();
            return;
        }
        $this->sendLeaderReady();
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
        if (!$this->isClosedReadyTarget($target, $target->entryMode) || !$this->localFactMatchesTarget($target)
            || $this->localApplied->phase !== $target->phase || !$this->localApplied->barrierReady) {
            return;
        }
        if ($target->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE && $target->window?->circle === null) {
            $input = $this->readWindowInput($target, $held)?->initiator;
            if ($input?->circle !== null && $this->matchesWindowInitiator($target, $input)) {
                // A fresh contribution already precedes this repeat on the requesting session.
                // Its accepted photograph travels with the next target before the repeat can earn ready.
                return;
            }
        }
        if ($held === null) {
            if (!$this->hasInstalledReadyCircle($target, $this->runtimeView())) {
                return;
            }
            $reply = $this->leaderReadyReply;
            $this->clearLeaderReady();
            if ($reply === null) {
                $this->executor->notifyInitiatorReady($freeze->freezeId);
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
        $isLocallyReady = $this->readyAdmission($intent, null, requireInstalledCircle: false);
        $mayAdmit = function () use ($held, $position, $freeze, $isLocallyReady): bool {
            $current = $this->leaderIntent;
            if ($current?->position !== $position || !$isLocallyReady()
                || $this->mesh->freezeSession($held->nodeId) !== $held || !$this->mesh->hasPositionedFreezeIntent($held, $current)) {
                return false;
            }
            $location = $this->mesh->locateAgent($freeze->initiatorAgentType, $freeze->initiatorAgentIndex);
            return $location->kind === AgentLocationKind::Node && $location->nodeId === $held->nodeId;
        };
        $this->clearLeaderReady();
        $reply->done(new PeerProtectedModeReadyDTO($generation), $mayAdmit);
    }

    /**
     * @param FreezeIntent $ready Closed fact behind the local ready
     * @param ?PeerNodeSession $held Original leader session for a follower
     * @param bool $requireInstalledCircle Whether this reply goes to a local worker that reads the photograph from RT
     * @return Closure(): bool Whether the same generation still permits delivery
     */
    private function readyAdmission(FreezeIntent $ready, ?PeerNodeSession $held, bool $requireInstalledCircle = true): Closure
    {
        $epoch = $this->windowAuthorityEpoch;
        $mode = $ready->target?->entryMode;
        $descriptor = $ready->target?->preparedDescriptor;
        return function () use ($epoch, $ready, $mode, $descriptor, $held, $requireInstalledCircle): bool {
            if ($this->slaveSyncDraining || $this->windowAuthorityEpoch !== $epoch || $descriptor === null) {
                return false;
            }
            $current = $held === null ? $this->leaderIntent : $this->readAuthority($held);
            $target = $current?->target;
            $view = $this->runtimeView();
            return $current?->term === $ready->term && ($held !== null || $this->ownsIntent($current))
                && $this->isClosedReadyTarget($target, $mode) && $this->descriptorsMatch($descriptor, $target->preparedDescriptor) === true
                && $this->localFactMatchesTarget($target) && $this->localApplied?->phase === $target->phase && $this->localApplied->barrierReady
                && $view?->phase === $target->phase && $view->entryMode === $mode
                && $this->installedGenerationMatches($view, $target->preparedDescriptor) === true
                && (!$requireInstalledCircle || $this->hasInstalledReadyCircle($target, $view));
        };
    }

    /**
     * @param FreezeTarget $target Closed target already matched to the local barrier
     * @param ?ProtectedModeRuntime $view Current local row for that barrier
     * @return bool Whether a ready can rely on the accepted full-round photograph
     */
    private function hasInstalledReadyCircle(FreezeTarget $target, ?ProtectedModeRuntime $view): bool
    {
        return $target->entryMode !== StateProtectedModeRuntime::ENTRY_MODE_FREEZE || $target->window?->circle === null
            || ($this->installedAcceptedCircle === $target->descriptor->freezeId && $view?->circlePhotographed === true);
    }

    /** Discards callbacks and a requested ready tied to authority that is gone. */
    private function clearAcceptedAuthority(): void
    {
        $this->standingFreezeRead = null;
        $this->retireStandingDisables();
        $this->windowAuthorityEpoch = new stdClass();
        $this->windowReductionEpoch = new stdClass();
        $this->windowReduction = null;
        $this->windowReductionDirty = true;
        $this->windowInputPending = false;
        $this->windowProgressPath = null;
        $this->observedProgressWriter = null;
        $this->forgetLocalWindowEffects();
        $this->appliedWindowIntent = null;
        $this->wakeWindowReassessments();
        $this->acceptedSession = null;
        $this->acceptedIntent = null;
        $this->workTarget = null;
        $this->descriptorComparison = null;
        $this->comparedDescriptor = null;
        $this->comparedBasis = null;
        $this->descriptorComparisonResult = null;
        $this->locallyLedFullGeneration = null;
        $this->promotionIntent = null;
        $this->promotionProof = null;
        $this->replaceLocalCatchUpWork();
        $this->clearRevokedReady(null);
    }

    /** Discards the live relay. A sent enable still reserves its session until its reply is read. */
    private function clearEnableRequest(): void
    {
        $this->requestSession = null;
        $this->requestTerm = null;
        $this->readyDescriptor = null;
        $this->pendingEnable = null;
        $this->pendingEnableReply = null;
    }

    /** @param ?FreezeTarget $target Latest decision checked for the request's authority */
    private function clearRevokedReady(?FreezeTarget $target): void
    {
        $ready = $this->readyDescriptor;
        if ($ready === null) {
            return;
        }
        if ($this->pendingEnable === null || !$this->matchesEnableReadyTarget($target, $this->pendingEnable)
            || $this->descriptorsMatch($ready, $target->preparedDescriptor) === false
            || ($this->installedGenerationMatches($this->runtimeView(), $ready) === true
                && $this->installedGenerationMatches($this->runtimeView(), $target->preparedDescriptor) === false)) {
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
            return $view->phase === StateProtectedModeRuntime::PHASE_INACTIVE;
        }

        return $view->phase === $target->phase && $view->entryMode === $target->entryMode
            && $this->installedGenerationMatches($view, $target->preparedDescriptor) === true
            && $view->freezeAttemptId === $target->descriptor->freezeAttemptId;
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
            return ($intent === $this->leaderIntent || ($intent === $this->promotionIntent && $work->promotionSource === $this->knownTargetSource))
                && $this->holdsFreezeTerm($intent->term);
        }
        return $this->acceptedSession === $held && $this->acceptedIntent === $intent && $this->readAuthority($held) === $intent;
    }

    /**
     * @param ?FreezeIntent $intent Fresh decision for this node, or null on withdrawal
     * @param ?PeerNodeSession $held Current authority session when following
     * @throws EnvException When current leadership or initiator placement cannot be read
     * @throws RtActionsCollectionNameNullException When the protected-mode row is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the row
     */
    private function syncLocalWindowProgress(?FreezeIntent $intent, ?PeerNodeSession $held): void
    {
        // On wake, derive the write again from the exact live row and authority path.
        if (isset($this->rtWaits[$this->windowEpochWrite])) {
            return;
        }
        $view = $this->runtimeView();
        $target = $intent?->target;
        $epoch = null;
        $sameGeneration = $target?->progressEpoch !== null ? $this->installedGenerationMatches($view, $target->preparedDescriptor) : false;
        $sameInitiator = $sameGeneration === true ? $this->installedInitiatorMatches($view, $target->preparedDescriptor) : false;
        if ($sameGeneration === null || $sameInitiator === null) {
            return;
        }
        if ($sameInitiator && $view->phase !== StateProtectedModeRuntime::PHASE_DEACTIVATING
            && $view->entryMode === $target->entryMode
            && ($held === null ? $this->ownsIntent($intent) : $this->readAuthority($held) === $intent)
            && $this->mesh->locateAgent($target->descriptor->initiatorAgentType, $target->descriptor->initiatorAgentIndex)->kind
                === AgentLocationKind::Here
            && str_starts_with($target->progressEpoch, FreezeWindowProgressPath::recipientPrefix(
                $this->selfNodeId, $this->mesh->localStart(), $this->mesh->localFreezeNodeRole(), $held?->id,
            ))) {
            if ($held === null) {
                if ($this->assignWindowProgressPath($intent)?->epoch === $target->progressEpoch) {
                    $epoch = $target->progressEpoch;
                }
            } elseif (($writer = $held->writer()) !== null && $this->mesh->workingFreezeSession($held->nodeId) === $held) {
                if ($this->observedProgressEpoch !== $target->progressEpoch) {
                    $this->observedProgressEpoch = $target->progressEpoch;
                    $this->observedProgressWriter = WeakReference::create($writer);
                }
                if ($this->observedProgressWriter?->get() === $writer) {
                    $epoch = $target->progressEpoch;
                }
            }
        }
        if ($epoch === null) {
            $this->observedProgressWriter = null;
        }
        if ($view !== null && $view->progressEpoch !== $epoch) {
            try {
                $view->actions->updateProgressEpoch($epoch);
            } catch (RtWriteBackpressureException) {
                $this->parkLocalRtWrite($this->windowEpochWrite);
            }
        }
    }

    /** @param FreezeWindowReduction $reduction Exact progress decision refused before writing RT */
    private function waitForWindowProgressMark(FreezeWindowReduction $reduction): void
    {
        if ($this->slaveSyncLoop === null || $this->rtWork?->transportLoop() === null) {
            $this->windowReductionDirty = true;
            $this->windowInputPending = true;
            $this->continueSlaveSync();
            return;
        }
        $this->windowProgressMarkWait = $reduction;
        $this->parkLocalRtWrite($reduction, static function (self $coordinator): void {
            // The original reduction may have an older RT version or progress position.
            // Reprove the step using the live intent and source before marking it.
            $coordinator->windowProgressMarkWait = null;
            $coordinator->windowReductionDirty = true;
            $coordinator->windowInputPending = true;
        });
    }

    /** Revokes the suspended mark together with the leader's authority. */
    private function cancelWindowProgressMark(): void
    {
        if ($this->windowProgressMarkWait !== null) {
            $this->cancelLocalRtWait($this->windowProgressMarkWait);
            $this->windowProgressMarkWait = null;
        }
    }

    /**
     * Keeps a pre-write refusal at its original publication point until RT makes room.
     *
     * @param object $attempt Exact local effect refused before publication
     * @param ?Closure(self): void $onWake Re-arms work owned outside local phase reconciliation
     */
    private function parkLocalRtWrite(object $attempt, ?Closure $onWake = null): void
    {
        if ($this->slaveSyncLoop === null || $this->rtWork?->transportLoop() === null) {
            $this->retryLocalTarget();
            return;
        }
        $ticket = new stdClass();
        $this->rtWaits[$attempt] = $ticket;
        $owner = WeakReference::create($this);
        $work = WeakReference::create($attempt);
        $this->rtWork->waitForRtCapacity($attempt, static function () use ($owner, $work, $ticket, $onWake): void {
            $coordinator = $owner->get();
            $attempt = $work->get();
            if ($coordinator !== null && $attempt !== null && ($coordinator->rtWaits[$attempt] ?? null) === $ticket) {
                unset($coordinator->rtWaits[$attempt]);
                $onWake?->__invoke($coordinator);
                $coordinator->noteSlaveSyncChanged();
            }
        });
    }

    /** @param object $attempt Superseded local write, which no longer owns its prepared RT operation */
    private function cancelLocalRtWait(object $attempt): void
    {
        unset($this->rtWaits[$attempt]);
        $this->rtWork?->cancelRtCapacityWait($attempt);
    }

    /** Keeps unfinished local work runnable without invalidating the leader's applied scan. */
    private function retryLocalTarget(): void
    {
        if (!$this->isLeader) {
            $this->slaveSyncDirty = true;
        }
        $this->continueSlaveSync();
    }

    /**
     * @param int $remaining Unspent local catch-up steps
     * @param ?RtWorkBudget $budget Shared allowance for local window preparation and application
     * @throws PeerTransportException When a freeze publication cannot be formed or sent
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     * @throws RtActionsCollectionNameNullException When the protected-mode collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     * @throws EventLoopException When the native deadline or local roster work cannot be scheduled
     */
    private function applySlaveSyncTarget(int &$remaining, ?RtWorkBudget $budget): void
    {
        $leader = $this->mesh->freezeAuthorityId();
        $held = $leader === null ? null : $this->mesh->freezeSession($leader);
        $intent = $held === null ? null : $this->readAuthority($held);
        if ($this->requestSession !== null && ($this->requestSession !== $held || $this->requestTerm !== $this->mesh->freezeTerm())) {
            $this->clearRevokedReady(null);
        }
        $previousDescriptor = $this->workTarget?->preparedDescriptor;
        if ($intent !== null && $held !== null) {
            $this->captureDecision($held, $intent);
            $incoming = $intent->target;
            if ($previousDescriptor !== null && $incoming !== null
                && $this->descriptorsMatch($previousDescriptor, $incoming->preparedDescriptor) === null
                && !$this->advanceDescriptorComparison($previousDescriptor, $incoming->preparedDescriptor, $remaining, $budget)) {
                $this->retryLocalTarget();
                return;
            }
            // Same-authority window updates can share the already reconciled basis.
            // A queued decision that changed it must settle before local work advances.
            $sameBasis = $this->acceptedSession === $held && $this->acceptedIntent !== null && $this->workTarget !== null
                && $this->pendingDecisionBasisChange?->get() === null
                && $this->sameLocalWindowBasis($this->acceptedIntent, $this->knownIntent)
                && $this->sameLocalWindowBasis($this->acceptedIntent, $intent);
            if (!$this->acceptedDecisions->isEmpty()) {
                $available = min($remaining, $budget?->availableSteps() ?? $remaining);
                $historySteps = $sameBasis ? $available - intdiv($available, 2) : $remaining;
                $remaining -= $historySteps;
                $this->advanceAcceptedDecisions($historySteps, $budget);
                $remaining += $historySteps;
                if (!$this->acceptedDecisions->isEmpty()) {
                    $this->retryLocalTarget();
                    if (!$sameBasis || $this->reconciledTargetReleased) {
                        return;
                    }
                }
            }
        }
        $target = $this->reconciledTargetReleased ? null : $intent?->target;
        if ($intent !== null) {
            $this->clearRevokedReady($target);
        }
        $this->syncLocalWindowProgress($target === null ? null : $intent, $held);
        if ($target === null) {
            $this->forgetLocalWindowEffects();
            $this->appliedWindowIntent = null;
            $this->wakeWindowReassessments();
        }
        if ($intent === null || $held === null) {
            $this->acceptedSession = null;
            $this->acceptedIntent = null;
            $this->replaceLocalCatchUpWork();
            return;
        }
        if ($this->acceptedSession !== $held || $this->acceptedIntent?->term !== $intent->term
            || $this->workTarget?->phase !== $target?->phase || $this->workTarget?->entryMode !== $target?->entryMode
            || ($previousDescriptor !== null && $target !== null
                && $this->descriptorsMatch($previousDescriptor, $target->preparedDescriptor) !== true)
            || ($this->acceptedIntent !== $intent && $this->slaveSyncLocalWork?->databaseVerdict?->complete === false)) {
            $this->replaceLocalCatchUpWork(new ProtectedModeCatchUpWork());
        }
        $this->acceptedSession = $held;
        $this->acceptedIntent = $intent;
        $this->workTarget = $target;
        $work = $this->slaveSyncLocalWork ??= new ProtectedModeCatchUpWork();
        $view = $this->runtimeView();
        if ($view === null || $this->rosterStopping || $this->rosterResuming || $this->localDatabaseWork !== null || isset($this->rtWaits[$work])) {
            return;
        }
        if ($target === null) {
            $this->applyRelease($intent, $held, $remaining, $budget, $intent->target?->preparedDescriptor);
            return;
        }
        $same = $this->advanceInstalledGenerationCheck($view, $target->preparedDescriptor, $remaining, $budget);
        if ($same === null) {
            return;
        }
        $next = $target->descriptor->freezeId;
        if (!$same && $view->phase !== StateProtectedModeRuntime::PHASE_INACTIVE) {
            $generation = $this->advanceRuntimeGeneration($view, $remaining, $budget) ?? $this->localLiftGeneration;
            if ($generation === null) {
                if ($view->generationValue() === null) {
                    $this->noteUnknownRelease(null);
                }
                return;
            }
            $allowed = $this->advanceLocalReleaseProof($work, $intent, $generation, $remaining, $budget);
            if ($allowed === null) {
                return;
            }
            if (!$allowed) {
                $continued = $this->advanceRefreezeProof($work, $view, $target, $intent, $remaining, $budget);
                if ($continued === null) {
                    return;
                }
                if ($continued === RefreezeProof::Unrelated) {
                    $this->noteUnknownRelease($generation);
                    return;
                }
            }
        }
        $this->unknownReleaseGeneration = null;
        if ($target->barrierClosed && $target->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE
            && !$same && $this->slaveWarningGeneration !== $next) {
            $this->slaveWarningGeneration = $next;
            $role = $this->mesh->localFreezeNodeRole();
            $this->warnCatchUp($this->selfNodeId, $role, $next, $target->phase,
                ProtectedModeSlaveAlertMailTemplate::REASON_MISSED_BARRIER, $target->descriptor->operation);
            if (!$this->isLocalWorkCurrent($held, $intent, $work)) {
                return;
            }
        }
        $this->applyOccupiedTarget($held, $intent, $target, $view, $work, $remaining, $budget);
    }

    /**
     * Pins evidence before local installation, while the originating authority is still exact.
     *
     * @param PeerNodeSession $held Authority session that supplied this decision
     * @param FreezeIntent $intent Fully accepted intent of that authority
     */
    private function captureDecision(PeerNodeSession $held, FreezeIntent $intent): void
    {
        if ($this->capturedDecision?->get() === $intent && $this->capturedDecisionSession?->get() === $held) {
            return;
        }
        $tail = $this->acceptedDecisions->isEmpty() ? null : $this->acceptedDecisions->top();
        if ($tail !== null && $tail->walk === null && $tail->session === $held && $tail->intent->term === $intent->term
            && $tail->intent->releases === $intent->releases && $tail->intent->target !== null && $intent->target !== null) {
            $this->acceptedDecisions->pop();
        }
        FreezePayloadRetirement::bind($intent->releases, $this->deferFreezeRelease);
        $intent->target?->deferWindowRelease($this->deferFreezeRelease);
        $this->capturedDecision = WeakReference::create($intent);
        $this->capturedDecisionSession = WeakReference::create($held);
        $decision = new FreezeDecisionPreparation($held, $intent);
        if ($this->acceptedSession !== $held || $this->acceptedIntent === null || $this->workTarget === null
            || !$this->sameLocalWindowBasis($this->acceptedIntent, $intent)) {
            $this->pendingDecisionBasisChange = WeakReference::create($decision);
        }
        $this->acceptedDecisions->enqueue($decision);
    }

    /**
     * @param int $remaining Unspent local catch-up steps
     * @param ?RtWorkBudget $budget Shared freeze allowance
     * @throws PeerTransportException When the combined release evidence is invalid
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     */
    private function advanceAcceptedDecisions(int &$remaining, ?RtWorkBudget $budget): void
    {
        while (!$this->acceptedDecisions->isEmpty()) {
            $work = $this->acceptedDecisions->bottom();
            $previous = $this->knownIntent;
            $intent = $work->intent;
            $terminal = $intent->target === null ? $previous?->target?->descriptor->freezeId : null;
            if ($terminal === null && ($previous === null || $previous->releases === $intent->releases)
                && ($intent->target === null || !$intent->releases->hasReleases())) {
                if ($budget !== null && !self::takeLeaderStep($remaining, $budget)) {
                    return;
                }
                $this->reconciledTargetReleased = false;
                $this->rememberDecision($intent, null);
            } else {
                $work->walk ??= $this->reconcileDecision($intent, $previous, $terminal);
                self::advanceWalk($work->walk, $remaining, $budget);
                if ($work->walk->valid()) {
                    return;
                }
                [$remembered, $releasedPrevious, $targetReleased] = $work->walk->getReturn();
                $this->reconciledTargetReleased = $targetReleased;
                $this->rememberDecision($remembered, null, $releasedPrevious, $intent);
            }
            $this->acceptedDecisions->dequeue();
        }
    }

    /**
     * @param FreezeIntent $incoming Complete decision of the authority at its original acceptance
     * @param ?FreezeIntent $previous Earlier accepted decision
     * @param ?string $terminal Occupied target against which the incoming decision could be terminal
     * @return Generator<int, int, mixed, array{FreezeIntent, bool, bool}> Prepared history, terminal proof and whether the target was released
     * @throws PeerTransportException When the combined release evidence is invalid
     */
    private function reconcileDecision(FreezeIntent $incoming, ?FreezeIntent $previous, ?string $terminal): Generator
    {
        yield 0;
        $released = $terminal !== null && (yield from $incoming->releases->provesRelease($terminal));
        $intent = $previous === null ? $incoming : yield from $incoming->withKnownReleases($previous, $this->deferFreezeRelease);
        $generation = $intent->target?->descriptor->freezeId;
        if ($generation !== null && $intent->releases->hasReleases() && (yield from $intent->releases->provesRelease($generation))) {
            // The contradiction settles this generation alone. An unrelated accepted target retains its own proof.
            $prior = $previous?->target?->descriptor->freezeId;
            $terminal = $prior !== null && (yield from FreezeScannedText::equal($prior, $generation));

            return [new FreezeIntent($intent->term, null, $intent->releases), $terminal, true];
        }

        return [$intent, $released, false];
    }

    /**
     * @param ProtectedModeCatchUpWork $work Current local transition
     * @param FreezeIntent $intent Decision carrying evidence across issuers
     * @param string $generation Local generation to release or replace
     * @param int $remaining Unspent local catch-up steps
     * @param ?RtWorkBudget $budget Shared freeze allowance
     * @param ?FreezePreparedDescriptor $terminal Already released accepted target, if supplied
     * @return ?bool Exact release verdict, or null while reconciliation is pending
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     */
    private function advanceLocalReleaseProof(
        ProtectedModeCatchUpWork $work,
        FreezeIntent $intent,
        string $generation,
        int &$remaining,
        ?RtWorkBudget $budget,
        ?FreezePreparedDescriptor $terminal = null,
    ): ?bool {
        if ($work->releaseEvidence !== $intent->releases || $work->releasedGeneration !== $generation || $work->releaseTarget !== $terminal) {
            $work->releaseEvidence = $intent->releases;
            $work->releasedGeneration = $generation;
            $work->releaseTarget = $terminal;
            $work->releaseProof = $terminal === null ? $intent->releases->provesRelease($generation)
                : FreezeScannedText::equal($generation, $terminal->value->freezeId);
        }
        self::advanceWalk($work->releaseProof, $remaining, $budget);
        if ($work->releaseProof->valid()) {
            $this->retryLocalTarget();
            return null;
        }

        return $work->releaseProof->getReturn();
    }

    /**
     * @param ProtectedModeCatchUpWork $work Current local transition
     * @param ProtectedModeRuntime $view Local row with the earlier generation
     * @param FreezeTarget $target Proposed next round
     * @param FreezeIntent $intent Decision carrying evidence across issuers
     * @param int $remaining Unspent local catch-up steps
     * @param ?RtWorkBudget $budget Shared freeze allowance
     * @return ?RefreezeProof Exact continuation verdict, or null while reconciliation is pending
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     */
    private function advanceRefreezeProof(
        ProtectedModeCatchUpWork $work, ProtectedModeRuntime $view, FreezeTarget $target, FreezeIntent $intent,
        int &$remaining, ?RtWorkBudget $budget,
    ): ?RefreezeProof {
        $basis = $view->freezeGenerationBasis();
        $source = VisitRestoreMark::needsContinuityProof($target->descriptor) ? ($work->promotionSource ?? $intent) : $intent->releases;
        if ($work->refreezeSource?->get() !== $source || $work->refreezeBasis !== $basis) {
            $work->phaseDraft = null;
            $work->refreezeBasis = $basis;
            $work->refreezeSource = WeakReference::create($source);
            $work->refreezeProof = $this->proveRefreeze($view, $target, $intent->releases, $work->promotionSource?->releases);
        }
        self::advanceWalk($work->refreezeProof, $remaining, $budget);
        if ($work->refreezeProof->valid()) {
            $this->retryLocalTarget();
            return null;
        }

        return $work->refreezeProof->getReturn();
    }

    /**
     * @param ProtectedModeRuntime $view Local row with the earlier generation
     * @param FreezeTarget $target Proposed next round
     * @param FreezeReleaseEvidence $releases Accepted evidence across issuers
     * @param ?FreezeReleaseEvidence $original Releases accompanying the inherited target before reconciliation
     * @return Generator<int, int, mixed, RefreezeProof> Operation continuity and any immediate release proven for visits
     */
    private function proveRefreeze(
        ProtectedModeRuntime $view, FreezeTarget $target, FreezeReleaseEvidence $releases, ?FreezeReleaseEvidence $original = null,
    ): Generator {
        yield 0;
        $old = yield from $this->prepareRuntimeGeneration($view);
        $next = $target->descriptor;
        if ($old === null || $view->entryMode !== StateProtectedModeRuntime::ENTRY_MODE_FREEZE
            || $target->entryMode !== $view->entryMode || $view->initiatorAgentIndex !== $next->initiatorAgentIndex
            || (yield from FreezeScannedText::equal($old, $next->freezeId))) {
            return RefreezeProof::Unrelated;
        }
        [$agent, $node] = $view->watchdogInitiatorValues();
        if (!(yield from $this->matchesRuntimeText($view->operationValue(), $next->operation))
            || !(yield from $this->matchesRuntimeText($agent, $next->initiatorAgentType))
            || !(yield from $this->matchesRuntimeText($node, $next->initiatorNodeId))) {
            return RefreezeProof::Unrelated;
        }
        $released = yield from $releases->provesRelease($old);
        if ($released && !VisitRestoreMark::needsContinuityProof($next)) {
            return RefreezeProof::SameOperation;
        }
        $before = yield from FreezeGeneration::parsePrepared($old);
        $after = yield from FreezeGeneration::parsePrepared($next->freezeId);
        $ordered = $before !== null && $after !== null && $before['ordinal'] < $after['ordinal']
            && (yield from FreezeScannedText::equal($before['issuer'], $after['issuer']));
        if ($released && $ordered && $after['ordinal'] - $before['ordinal'] === 1) {
            // An empty publication can add a release to history without ever naming this replacement.
            $observed = $this->observedDescriptor?->value;
            if ($observed?->operation === $next->operation && $observed->initiatorAgentType === $next->initiatorAgentType
                && $observed->initiatorAgentIndex === $next->initiatorAgentIndex
                && (yield from $this->matchesRuntimeText($node, $observed->initiatorNodeId))
                && ($original === null || $original === $releases || (yield from $original->provesRelease($old)))) {
                return RefreezeProof::ReleasedPredecessor;
            }
        }

        return $released || $ordered ? RefreezeProof::SameOperation : RefreezeProof::Unrelated;
    }

    /**
     * @param ?PeerNodeSession $held Authority for the effect, or null during promotion
     * @param FreezeIntent $intent Exact accepted decision
     * @param FreezeTarget $target Desired occupied phase
     * @param ProtectedModeRuntime $view Existing local row
     * @param ProtectedModeCatchUpWork $work Instance awaiting its own database result
     * @param int $remaining Unspent local catch-up steps
     * @param ?RtWorkBudget $budget Shared allowance for local window preparation and application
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
        ?RtWorkBudget $budget,
    ): void {
        if (isset($this->rtWaits[$work])) {
            return;
        }
        if ($budget !== null && ($remaining === 0 || $budget->availableSteps() === 0 || $budget->availableBytes() === 0)) {
            $this->retryLocalTarget();
            return;
        }
        $descriptor = $target->preparedDescriptor;
        $same = $this->advanceInstalledGenerationCheck($view, $descriptor, $remaining, $budget);
        if ($same === null || ($same && ($view->entryMode !== $target->entryMode
            || $this->advanceInstalledInitiatorCheck($view, $descriptor, $remaining, $budget) !== true))) {
            return;
        }
        $next = $target->descriptor->freezeId;
        $full = $target->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE;
        $verifying = $target->phase === StateProtectedModeRuntime::PHASE_VERIFYING;
        $source = $work->promotionSource ?? $intent;
        $sameWindow = $same && $view->phase === StateProtectedModeRuntime::PHASE_VERIFYING && $verifying;
        $preparePhase = $budget !== null && ($this->executor instanceof DaemonProtectedModeExecutor || $target->preparedDescriptor->hasLongText());
        $continuesRestore = false;
        $retainsRoster = $this->rosterStopped && $same;
        $closingWindow = $view->phase === StateProtectedModeRuntime::PHASE_VERIFYING
            && VisitRestoreMark::needsContinuityProof($target->descriptor);
        if ($full && !$same && ($this->rosterStopped || $closingWindow)) {
            $proof = $this->advanceRefreezeProof($work, $view, $target, $intent, $remaining, $budget);
            if ($proof === null) {
                return;
            }
            $retainsRoster = $this->rosterStopped && $proof !== RefreezeProof::Unrelated;
            $continuesRestore = $proof === RefreezeProof::ReleasedPredecessor && $this->observedTerm === $source->term
                && $this->observedBasis === $view->freezeGenerationBasis()
                && $this->observedDescriptor->value->freezeAttemptId === $view->freezeAttemptId;
        }
        if ($full && !$sameWindow && !$retainsRoster) {
            try {
                $acceptKey = $same ? $view->initiatorAcceptKey : null;
                $local = new LocalFreezeState(
                    $target->descriptor, $target->entryMode, StateProtectedModeRuntime::PHASE_ACTIVATING, $continuesRestore,
                );
                $prepared = null;
                if ($preparePhase) {
                    $work->phaseDraft ??= $this->preparePhaseWrite($view->actions->prepareFreezeActivation($local->descriptor, $acceptKey), $local);
                    $prepared = $this->advancePhaseDraft($work, $remaining, $budget);
                    if ($prepared === null) {
                        return;
                    }
                }
                if (!$this->isLocalWorkCurrent($held, $intent, $work)) {
                    return;
                }
                $this->startRosterStop($target->descriptor, $acceptKey, $prepared, $local);
                $this->recordInstalledDescriptor($target, $view, $source->term);
                $work->phaseDraft = null;
            } catch (RtWriteBackpressureException) {
                $this->parkLocalRtWrite($work);
                return;
            }
            if ($this->isLocalWorkCurrent($held, $intent, $work)) {
                $this->retireLocalWindowInput($next);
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
        if (!$full && $view->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE
            && !$this->hasVerifiedFullFreeze($this->runtimeGeneration($view)) && !$this->completeDatabaseCatchUp($held, $intent, $work)) {
            return;
        }
        $resume = $verifying && $this->rosterStopped && !$sameWindow;
        $installPhase = $resume && $full ? StateProtectedModeRuntime::PHASE_ACTIVE : $target->phase;
        if (!$this->isLocalWorkCurrent($held, $intent, $work)) {
            return;
        }
        $matchesRow = $same && $view->phase === $installPhase && $view->freezeAttemptId === $target->descriptor->freezeAttemptId;
        try {
            if (!$matchesRow) {
                $local = new LocalFreezeState($target->descriptor, $target->entryMode, $installPhase, $continuesRestore);
                $prepared = null;
                if ($preparePhase) {
                    $work->phaseDraft ??= $this->preparePhaseWrite($view->actions->prepareFreezeImport($local), $local);
                    $prepared = $this->advancePhaseDraft($work, $remaining, $budget);
                    if ($prepared === null) {
                        return;
                    }
                }
                if (!$this->isLocalWorkCurrent($held, $intent, $work)) {
                    return;
                }
                $this->executor->importLocalFreeze($local, $prepared);
                $this->recordInstalledDescriptor($target, $view, $source->term);
                $work->phaseDraft = null;
            }
            if (!$this->isLocalWorkCurrent($held, $intent, $work)
                || $this->installedGenerationMatches($view, $descriptor) !== true || $view->phase !== $installPhase) {
                return;
            }
            $this->alignLocalWindowGeneration($next);
            $circle = $target->barrierClosed ? $target->window?->circle : null;
            if (!$resume && $circle !== null && $this->installedAcceptedCircle !== $next) {
                $this->advanceInstalledCircle($view, $circle, $remaining, $budget);
                if ($this->installedAcceptedCircle !== $next) {
                    $this->retryLocalTarget();
                    return;
                }
            }
            if ($resume) {
                $prepared = null;
                if ($full && $budget !== null && $this->executor instanceof DaemonProtectedModeExecutor) {
                    $work->phaseDraft ??= $this->preparePhaseWrite($view->actions->prepareVerifying(deferCircleAccess: true));
                    $prepared = $this->advancePhaseDraft($work, $remaining, $budget);
                    if ($prepared === null || !$this->isLocalWorkCurrent($held, $intent, $work)) {
                        return;
                    }
                }
                $this->rosterResuming = true;
                if ($full) {
                    $this->executor->enterVerifying(true, $prepared);
                    $work->phaseDraft = null;
                    $this->installedAcceptedCircle = null;
                    $this->installedWindowCircle = null;
                    $this->fullWindowNotificationGeneration = $next;
                } else {
                    $this->executor->resumeStoppedRoster();
                }
                return;
            }
        } catch (RtWriteBackpressureException) {
            $this->rosterResuming = false;
            $this->parkLocalRtWrite($work);
            return;
        }
        if (!$full || !$verifying || $this->fullWindowNotificationGeneration !== $next) {
            $this->fullWindowNotificationGeneration = null;
        }
        if ($this->isLocalWorkCurrent($held, $intent, $work)) {
            $this->retireLocalWindowInput($next);
            $this->syncLocalWindowProgress($intent, $held);
            if (!$this->isLocalWorkCurrent($held, $intent, $work)) {
                return;
            }
            $this->localLiftGeneration = null;
            if ($matchesRow && $full && $view->phase === $target->phase) {
                $this->observeDescriptor($target, $view, $source->term);
            }
            $this->publishApplied($next, $target->phase, !$full || (!$verifying && $this->rosterStopped));
            if ($held !== null) {
                $this->refreshLocalFreshness();
                $this->relayReady($held, $intent, $remaining, $budget);
            }
            if ($verifying) {
                $this->advanceAcceptedWindowEffects($intent, $held, $work, $view, $remaining, $budget);
            }
        }
    }

    /**
     * @param ProtectedModeCatchUpWork $work Transition currently preparing an RT write
     * @param int $remaining Unspent local catch-up steps
     * @param RtWorkBudget $budget Shared freeze allowance
     * @return RtPreparedDraft|PreparedFreezeWrite|null Draft that can publish in this turn, or null while held
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     */
    private function advancePhaseDraft(
        ProtectedModeCatchUpWork $work, int &$remaining, RtWorkBudget $budget,
    ): RtPreparedDraft|PreparedFreezeWrite|null {
        self::advanceWalk($work->phaseDraft, $remaining, $budget);
        if (!$work->phaseDraft->valid()) {
            $prepared = $work->phaseDraft->getReturn();
            $view = $this->runtimeView();
            $current = $prepared instanceof PreparedFreezeWrite ? $view !== null && $prepared->isCurrent($view) : $prepared?->isCurrent();
            if ($current) {
                if (self::takeLeaderStep($remaining, $budget)) {
                    return $prepared;
                }
            } else {
                $work->phaseDraft = null;
            }
        }
        $this->retryLocalTarget();

        return null;
    }

    /**
     * @param Generator<int, RtWork, int, ?RtPreparedDraft> $transition Scoped RT action
     * @param ?LocalFreezeState $import Local proof accompanying a descriptor import
     * @return Generator<int, int, mixed, RtPreparedDraft|PreparedFreezeWrite|null> Prepared local transition
     */
    private function preparePhaseWrite(Generator $transition, ?LocalFreezeState $import = null): Generator
    {
        return $this->executor instanceof DaemonProtectedModeExecutor
            ? $this->executor->prepareFreezeWrite($transition, $import)
            : FreezeWindowLocalHashes::payRt($transition);
    }

    /**
     * A photograph is fixed within one authority's round. Progress updates can only carry it forward.
     *
     * @param ProtectedModeRuntime $view Local row where the circle is to take effect
     * @param FreezeCircle $circle Accepted photograph for this round
     * @param int $remaining Unspent local work
     * @param ?RtWorkBudget $budget Shared allowance, absent on the synchronous path
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     * @throws RtActionsCollectionNameNullException When the protected-mode row is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     * @throws HilosException When the runtime update cannot be prepared or published
     * @throws LogicException When an immutable row lease or writer is unavailable
     */
    private function advanceInstalledCircle(ProtectedModeRuntime $view, FreezeCircle $circle, int &$remaining, ?RtWorkBudget $budget): void
    {
        if ($budget !== null && ($circle->namedCount > 0 || $view->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE)) {
            $this->windowCirclePreparation ??= $this->prepareInstalledCircle($view, $circle);
            $packing = $this->windowCirclePreparation;
            self::advanceWalk($packing, $remaining, $budget);
            if ($packing->valid()) {
                return;
            }
            if ($packing->getReturn() instanceof RtPreparedDraft && !$packing->getReturn()->isCurrent()) {
                $this->windowCirclePreparation = null;
                return;
            }
        }
        if ($remaining === 0 || ($budget !== null && $budget->takeExact() === null)) {
            return;
        }
        --$remaining;
        if ($budget === null) {
            $view->actions->admitCircle($circle);
        } else {
            $view->actions->admitPreparedCircle($circle->namedCount, $this->windowCirclePreparation?->getReturn());
        }
        $this->windowCirclePreparation = null;
        $this->installedWindowCircle = $circle->namedCount > 0 ? $circle : null;
        $this->installedAcceptedCircle = $this->runtimeGeneration($view);
        $this->circleNoticeIndex = 0;
    }

    /**
     * @param ProtectedModeRuntime $view Installed row receiving the circle
     * @param FreezeCircle $circle Validated photograph of the accepted target
     * @return Generator<int, int, mixed, RtPreparedDraft|RtRowValues> Paid circle values, ordinary RT mutation and sync diff
     * @throws HilosException When the draft or ordinary operation cannot be prepared
     * @throws LogicException When an internal backing lease has closed
     */
    private function prepareInstalledCircle(ProtectedModeRuntime $view, FreezeCircle $circle): Generator
    {
        $hashes = yield from FreezeWindowLocalHashes::payRt(RtRowWriter::encode($circle->sessionTokenHashes, RtRowArena::process()));
        // An empty row and one short entry cannot trigger a long comparison at publication.
        $before = $view->circleHashValues();
        if (($before === null || $before->isEmptyMap()) && count($circle->sessionTokenHashes) <= 1
            && (!isset($circle->sessionTokenHashes[0]) || strlen($circle->sessionTokenHashes[0]) <= FreezePayloadRetirement::BYTES_PER_STEP)) {
            return $hashes;
        }

        return yield from FreezeWindowLocalHashes::payRt($view->actions->prepareCircleDraft($circle->namedCount, $hashes));
    }

    /**
     * @param ProtectedModeRuntime $view Installed row with the list to extend
     * @param bool $passes Whether the hash is a code or an admitted session
     * @param string $hash Validated fact to install
     * @param object $owner Local 101 queue or the exact accepted work
     * @param Closure(): bool $isCurrent The writer's generation and authority check
     * @param bool $retainOnBackpressure Whether to retain a refused RT draft until the capacity wake
     * @return Generator<int, int|FreezeWindowWritePause> Paid list preparation followed by the atomic RT write
     * @throws RtActionsCollectionNameNullException When the protected-mode row is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     * @throws RtWriteBackpressureException When the runtime FIFO is full
     * @throws InvalidArgumentException When the runtime sync cannot be named
     * @throws HilosException When the runtime update cannot be published
     * @throws LogicException When a prepared window list or its page lease is unavailable
     */
    private function installWindowHash(
        ProtectedModeRuntime $view, bool $passes, string $hash, object $owner, Closure $isCurrent, bool $retainOnBackpressure = false,
    ): Generator {
        $index = $passes ? $this->installedWindowPasses : $this->installedWindowAdmissions;
        yield from $index->install($view, $passes, $hash, $owner, $isCurrent, $retainOnBackpressure);
    }

    /**
     * @param FreezeIntent $intent Exact accepted verification target
     * @param ?PeerNodeSession $held Current authority session, or null on the leader
     * @param ProtectedModeCatchUpWork $work Local effect that installed this window
     * @param ProtectedModeRuntime $view Installed runtime window
     * @param int $remaining Unspent local catch-up steps
     * @param ?RtWorkBudget $budget Shared allowance for local window preparation and application
     * @throws EnvException When current leadership cannot be read
     * @throws RtActionsCollectionNameNullException When the protected-mode collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     * @throws HilosException When the runtime update cannot be prepared
     * @throws InvalidArgumentException When the runtime sync cannot be named
     */
    private function advanceAcceptedWindowEffects(
        FreezeIntent $intent,
        ?PeerNodeSession $held,
        ProtectedModeCatchUpWork $work,
        ProtectedModeRuntime $view,
        int &$remaining,
        ?RtWorkBudget $budget,
    ): void {
        $this->advanceInstalledWindowIndexes($view, $remaining, $budget);
        if ($this->installedWindowPasses->seed !== null || $this->installedWindowAdmissions->seed !== null) {
            $this->retryLocalTarget();
            return;
        }
        if ($this->localWindowEffectIntent !== $intent) {
            if ($this->localWindowEffectIntent !== null) {
                $same = $this->sameLocalWindowBasis($this->localWindowEffectIntent, $intent)
                    ? $this->advanceWindowWriteSelection($work, $intent->target->window, $remaining, $budget) : false;
                if ($same === null) {
                    $this->retryLocalTarget();
                    return;
                }
                if (!$same) {
                    $this->installedWindowPasses->cancelAppend($work);
                    $this->installedWindowAdmissions->cancelAppend($work);
                    $work->writeHash = null;
                    $work->writeWindow = null;
                    $work->windowWriteCheck = null;
                    $work->comparedWindow = null;
                    $this->forgetLocalWindowEffects();
                }
            }
            $this->localWindowEffectIntent = $intent;
            $this->localWindowEffects ??= $this->walkAcceptedWindow($intent, $held, $work, $budget !== null);
        }
        $effects = $this->localWindowEffects;
        if ($effects === null) {
            return;
        }
        if ($budget !== null && $this->rtWork?->transportLoop() === null
            && $this->installedWindowAdmissions->anotherWriterOwnsAppend($work)
            && !isset($intent->target->window->passHashes[$work->windowPassIndex])) {
            $this->continueSlaveSync();
            return;
        }
        try {
            if ($effects->current() === FreezeWindowWritePause::RtCapacity) {
                if (!self::takeLeaderStep($remaining, $budget)) {
                    $this->continueSlaveSync();
                    return;
                }
                $effects->next();
            }
            self::advanceWalk($effects, $remaining, $budget);
        } catch (RtWriteBackpressureException) {
            $this->forgetLocalWindowEffects();
            $this->retryLocalTarget();
            return;
        }
        if ($effects->current() === FreezeWindowWritePause::RtCapacity) {
            $this->parkLocalRtWrite($work);
        } elseif ($effects->valid()) {
            $this->continueSlaveSync();
        } elseif ($this->localWindowEffects === $effects) {
            $this->localWindowEffects = null;
            if ($this->appliedWindowIntent?->get() !== $intent && $this->isLocalWorkCurrent($held, $intent, $work)) {
                $this->installedWindowPasses->cancelAppend($work);
                $this->installedWindowAdmissions->cancelAppend($work);
                $this->localWindowEffectIntent = null;
                $this->retryLocalTarget();
            }
        }
    }

    /**
     * @param ProtectedModeCatchUpWork $work Current retained right and its original window
     * @param FreezeWindow $window Accepted update of that window
     * @param int $remaining Unspent local catch-up steps
     * @param ?RtWorkBudget $budget Shared freeze allowance
     * @return ?bool Whether the exact original right is still selected, or null until comparison finishes
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     */
    private function advanceWindowWriteSelection(
        ProtectedModeCatchUpWork $work, FreezeWindow $window, int &$remaining, ?RtWorkBudget $budget,
    ): ?bool {
        if ($work->writeHash === null || $work->writeWindow === $window) {
            return true;
        }
        if ($work->comparedWindow !== $window) {
            $candidate = $work->writingPass ? ($window->passHashes[$work->windowPassIndex] ?? null)
                : ($window->admittedSessionTokenHashes[$work->windowAdmissionIndex] ?? null);
            if ($candidate === null) {
                return false;
            }
            $work->comparedWindow = $window;
            $work->windowWriteCheck = FreezeScannedText::equal($work->writeHash, $candidate);
        }
        self::advanceWalk($work->windowWriteCheck, $remaining, $budget);
        if ($work->windowWriteCheck->valid()) {
            return null;
        }
        if (!$work->windowWriteCheck->getReturn()) {
            return false;
        }
        $work->writeWindow = $window;
        $work->comparedWindow = null;
        $work->windowWriteCheck = null;

        return true;
    }

    /**
     * @param FreezeIntent $intent Exact accepted target
     * @param ?PeerNodeSession $held Current authority session, or null on the leader
     * @param ProtectedModeCatchUpWork $work Exact local effect attempt
     * @param bool $portioned Whether RT preparation uses the shared native allowance
     * @return Generator<int, int|FreezeWindowWritePause|null> Next fact, capacity wait or notification to charge
     * @throws EnvException When current leadership cannot be read
     * @throws RtActionsCollectionNameNullException When the protected-mode collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     * @throws RtWriteBackpressureException When the runtime FIFO cannot take an accepted fact yet
     * @throws HilosException When the runtime update cannot be prepared
     * @throws InvalidArgumentException When the runtime sync cannot be named
     */
    private function walkAcceptedWindow(
        FreezeIntent $intent, ?PeerNodeSession $held, ProtectedModeCatchUpWork $work, bool $portioned,
    ): Generator {
        yield 0;
        $target = $intent->target;
        $window = $target->window;
        $view = $this->runtimeView();
        if ($window === null || $view === null || $target->phase !== StateProtectedModeRuntime::PHASE_VERIFYING) {
            return;
        }
        $generation = $this->runtimeGeneration($view);
        $direct = $target->entryMode === StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW;
        $windowIsActive = fn (): bool => !$this->rosterResuming && !$this->rosterStopping
            && $this->localDatabaseWork === null && $this->localFactMatchesTarget($target)
            && $this->localApplied->phase === $target->phase && (!$direct || $this->localApplied->barrierReady)
            && $view->phase === $target->phase && $view->entryMode === $target->entryMode
            && $this->installedInitiatorMatches($view, $target->preparedDescriptor) === true;
        $isCurrent = fn (): bool => $this->localWindowEffectIntent !== null
            && $this->sameLocalWindowBasis($intent, $this->localWindowEffectIntent)
            && $this->isLocalWorkCurrent($held, $this->localWindowEffectIntent, $work) && $windowIsActive();
        $currentWindow = fn (): ?FreezeWindow => $this->localWindowEffectIntent?->target?->window;
        $source = $held === null ? null : WeakReference::create($held);
        $basis = $target->preparedDescriptor;
        $mode = $target->entryMode;
        $term = $intent->term;
        $retainWrites = $portioned && $this->rtWork?->transportLoop() !== null;
        $mayReassess = fn (string $hash, bool $awaitApplication = true): FreezeReassessmentDecision => $this->acceptedWindowReassessment(
            $source, $term, $basis, $mode, $work, $hash, $awaitApplication,
        );
        $stillSelected = fn (): bool => $isCurrent() && $currentWindow() === $work->writeWindow;
        while (($hash = $currentWindow()?->passHashes[$work->windowPassIndex] ?? null) !== null) {
            $work->writeWindow = $currentWindow();
            $work->writeHash = $hash;
            $work->writingPass = true;
            yield from FreezePayloadRetirement::portions(strlen($hash));
            if (!$stillSelected()) {
                return;
            }
            $installed = $portioned && strlen($hash) > FreezePayloadRetirement::BYTES_PER_STEP
                ? (yield from $this->installedWindowPasses->lookup($hash)) : $this->installedWindowPasses->contains($hash);
            if (!$installed) {
                if ($portioned) {
                    yield from $this->installWindowHash($view, true, $hash, $work, $stillSelected, $retainWrites);
                    if (!$stillSelected()) {
                        return;
                    }
                } else {
                    $view->actions->issuePass($hash);
                    $this->installedWindowPasses->include($hash);
                }
            }
            ++$work->windowPassIndex;
            $work->writeHash = null;
        }
        while (($hash = $currentWindow()?->admittedSessionTokenHashes[$work->windowAdmissionIndex] ?? null) !== null) {
            $work->writeWindow = $currentWindow();
            $work->writeHash = $hash;
            $work->writingPass = false;
            yield from FreezePayloadRetirement::portions(strlen($hash));
            if (!$stillSelected()) {
                return;
            }
            $installed = $portioned && strlen($hash) > FreezePayloadRetirement::BYTES_PER_STEP
                ? (yield from $this->installedWindowAdmissions->lookup($hash)) : $this->installedWindowAdmissions->contains($hash);
            if (!$installed) {
                if ($portioned) {
                    yield from $this->installWindowHash($view, false, $hash, $work, $stillSelected, $retainWrites);
                    if (!$stillSelected()) {
                        return;
                    }
                } else {
                    $view->actions->admitSession($hash);
                    $this->installedWindowAdmissions->include($hash);
                }
                if ($this->openedAcceptedWindow === $generation) {
                    yield from $this->notifyWindowSession($view, $hash, $isCurrent, $mayReassess);
                }
            }
            ++$work->windowAdmissionIndex;
            $work->writeHash = null;
        }
        $work->writeWindow = null;
        if ($this->appliedWindowIntent?->get() !== $this->localWindowEffectIntent) {
            yield 0;
            if (!$isCurrent()) {
                return;
            }
            $window = $currentWindow();
            if (isset($window->passHashes[$work->windowPassIndex]) || isset($window->admittedSessionTokenHashes[$work->windowAdmissionIndex])) {
                return;
            }
            $this->appliedWindowIntent = WeakReference::create($this->localWindowEffectIntent);
            $this->wakeWindowReassessments();
        }
        $window = $currentWindow();
        $circle = $target->barrierClosed ? $window?->circle : null;
        if (!$this->announcedWindowPass && $window->passHashes !== []) {
            yield 0;
            if (!$isCurrent()) {
                return;
            }
            $this->executor->announcePassIssued();
            $this->announcedWindowPass = true;
        }
        if ((!$direct || $circle !== null) && $this->openedAcceptedWindow !== $generation) {
            yield 0;
            if (!$isCurrent()) {
                return;
            }
            $this->openedAcceptedWindow = $generation;
            $this->fullWindowNotificationGeneration = null;
            $this->executor->finishVerifying(new FreezeWindowNotification($isCurrent));
        }
        $initiator = $view->browserInitiatorHash();
        if (!$work->windowInitiatorConsidered && $this->openedAcceptedWindow === $generation && $initiator !== null) {
            yield from FreezePayloadRetirement::portions(strlen($initiator));
            if (!$isCurrent()) {
                return;
            }
            yield from $this->notifyWindowSession($view, $initiator, $isCurrent, $mayReassess);
            $work->windowInitiatorConsidered = true;
        }
        while (isset($this->installedWindowCircle?->sessionTokenHashes[$this->circleNoticeIndex])) {
            $hash = $this->installedWindowCircle->sessionTokenHashes[$this->circleNoticeIndex];
            yield from FreezePayloadRetirement::portions(strlen($hash));
            if (!$isCurrent()) {
                return;
            }
            yield from $this->notifyWindowSession($view, $hash, $isCurrent, $mayReassess);
            ++$this->circleNoticeIndex;
        }
        // A successor's picture may omit rights already installed on this node.
        while (($hash = $this->installedWindowAdmissions->hashAt($work->windowAdmissionNoticeIndex)) !== null) {
            yield from FreezePayloadRetirement::portions(strlen($hash));
            if (!$isCurrent()) {
                return;
            }
            yield from $this->notifyWindowSession($view, $hash, $isCurrent, $mayReassess);
            ++$work->windowAdmissionNoticeIndex;
        }
    }

    /**
     * @param ?WeakReference<PeerNodeSession> $source Original authority session, or null on the leader
     * @param int $term Original authority term
     * @param FreezePreparedDescriptor $descriptor Window generation and initiator identity
     * @param string $mode Entry mode installed for the original decision
     * @param ProtectedModeCatchUpWork $work Local application of that authority's window
     * @param string $hash Session whose effects are still owed
     * @param bool $awaitApplication Whether admission crosses a transport boundary behind RT
     * @return FreezeReassessmentDecision Disposition against the exact source's latest decision
     * @throws EnvException When current leadership cannot be read
     */
    private function acceptedWindowReassessment(
        ?WeakReference $source,
        int $term,
        FreezePreparedDescriptor $descriptor,
        string $mode,
        ProtectedModeCatchUpWork $work,
        string $hash,
        bool $awaitApplication,
    ): FreezeReassessmentDecision {
        $held = $source?->get();
        $current = $source === null
            ? ($this->holdsFreezeTerm($term) ? $this->leaderIntent : null)
            : ($held === null ? null : $this->readAuthority($held));
        $target = $current?->target;
        if ($target?->window === null || $current->term !== $term || $this->slaveSyncLocalWork !== $work
            || $target->phase !== StateProtectedModeRuntime::PHASE_VERIFYING || $target->entryMode !== $mode) {
            return FreezeReassessmentDecision::Revoke;
        }
        $same = $this->descriptorsMatch($descriptor, $target->preparedDescriptor);
        if ($same === false) {
            return FreezeReassessmentDecision::Revoke;
        }
        if ($same === null || ($awaitApplication
            && ($current !== $this->appliedWindowIntent?->get() || $this->rosterResuming || $this->localDatabaseWork !== null))) {
            return FreezeReassessmentDecision::Wait;
        }
        $permitted = $hash === $target->descriptor->initiatorSessionTokenHash
            || $target->window->admits($hash)
            || ($target->barrierClosed && $target->window->circle?->admits($hash) === true);

        return $permitted ? FreezeReassessmentDecision::Release : FreezeReassessmentDecision::Revoke;
    }

    /**
     * @param string $hash Pending browser session
     * @return bool Whether the installed list grants access and already has its worker RT positions
     */
    private function peerWindowAdmissionIsStreamed(string $hash): bool
    {
        $streamed = $this->streamedWindowAdmissions?->get();

        return $streamed !== null && $this->installedWindowAdmissions?->contains($hash) === true
            && $this->runtimeView()?->windowHashValues(false)?->rootIdentity()->get() === $streamed;
    }

    /**
     * @param int $id Exact request participating in the applied window
     * @param PeerNodeSession $origin Exact source of the contribution
     * @param FreezeTarget $target Original verification round
     * @param string $hash Session of the pending page request
     * @param Closure(): bool $isCurrent Original authority and accepted round still stand
     * @param Closure(): bool $isLive Original connection and subscription still stand
     * @param Closure(?Closure, bool): void $resume Resume with an IPC guard, or report a withdrawn round
     * @param ?WeakReference<FreezeWindowInput> $provedInput Input whose exact pair was already proved
     * @param ?WeakReference<FreezeWindow> $provedWindow Accepted codes used for that proof
     * @param ?string $provedPass Exact code in the already proved pair
     * @return Generator<int, int> Paid visits to the fresh contribution and the existing window wait
     */
    private function walkPeerWindowAdmission(
        int $id, PeerNodeSession $origin, FreezeTarget $target, string $hash, Closure $isCurrent, Closure $isLive, Closure $resume,
        ?WeakReference $provedInput = null, ?WeakReference $provedWindow = null, ?string $provedPass = null,
    ): Generator {
        yield 0;
        while ($isLive() && $isCurrent()) {
            $input = $this->readWindowInput($target, $origin);
            $window = $this->leaderIntent->target->window;
            $current = fn (): bool => $isLive() && $isCurrent() && $this->readWindowInput($target, $origin) === $input
                && $this->leaderIntent->target->window === $window;
            if ($input === null || $input !== $provedInput?->get() || $window !== $provedWindow?->get()) {
                $pass = $input === null ? null : (yield from $this->findPeerWindowPass($input, $window, $hash, $current, $provedPass));
                if (!$current()) {
                    continue;
                }
                if ($pass === null) {
                    $resume(null, $provedPass !== null);
                    return;
                }
                $provedInput = WeakReference::create($input);
                $provedWindow = WeakReference::create($window);
                $provedPass = $pass;
            }
            $view = $this->runtimeView();
            if ($view?->phase === StateProtectedModeRuntime::PHASE_VERIFYING && $this->localFactMatchesTarget($target)) {
                $generation = $this->windowGenerationGuard($view);
                $admissions = $this->installedWindowAdmissions ??= new FreezeWindowLocalHashes(
                    $view->windowHashValues(false), $this->deferFreezeRelease,
                );
                yield from $admissions->seedFor(static fn (): bool => $current() && $generation());
                if (!$current()) {
                    continue;
                }
                if ($generation() && $this->peerWindowAdmissionIsStreamed($hash)) {
                    $resume(fn (): bool => $isCurrent() && $generation() && $this->installedWindowAdmissions?->contains($hash) === true
                        && $this->readWindowInput($target, $origin)?->hasAdmissionPair($provedPass, $hash) === true
                        && $this->leaderIntent->target->window->hasShortPass($provedPass), false);
                    return;
                }
            }
            $waits = $this->peerWindowAdmissionWaits;
            $waits->park($id, fn () => $this->queueDiagnosticRetirement($waits->cursor($id,
                $this->walkPeerWindowAdmission($id, $origin, $target, $hash, $isCurrent, $isLive, $resume, $provedInput, $provedWindow, $provedPass),
            )));
            return;
        }
        if ($isLive()) {
            $resume(null, true);
        }
    }

    /**
     * @param FreezeWindowInput $input Fresh contribution on the exact browser master session
     * @param FreezeWindow $window Accepted verification target
     * @param string $hash Original browser session hash
     * @param Closure(): bool $current Whether both proof sources still stand after a yield
     * @param ?string $prior Previously proved code for this session, if any
     * @return Generator<int, int, mixed, ?string> Paid lookup and a code witnessed by both sources
     */
    private function findPeerWindowPass(FreezeWindowInput $input, FreezeWindow $window, string $hash, Closure $current, ?string $prior): Generator
    {
        if ($prior !== null && $input->hasAdmissionPair($prior, $hash) && $window->hasShortPass($prior)) {
            return $prior;
        }
        foreach ($input->admissionEntries() as $fact) {
            yield from FreezePayloadRetirement::portions(strlen($fact->sessionTokenHash));
            if (!$current()) {
                return null;
            }
            if (!hash_equals($hash, $fact->sessionTokenHash)) {
                continue;
            }
            $lookup = $window->hasPass($fact->passHash);
            foreach ($lookup as $bytes) {
                yield $bytes;
                if (!$current()) {
                    return null;
                }
            }
            if ($lookup->getReturn()) {
                return $fact->passHash;
            }
        }

        return null;
    }

    /**
     * @param int $id Original request between the proved window and its physical IPC line
     * @param Closure(): bool $alive Whether the exact registration and connection still stand
     * @param Closure(): bool $guard Whether the proved authority and installed window still stand
     * @param Closure(bool): void $withdraw Releases the present stage and reports a refusal while the original address is live
     */
    private function watchPeerWindowAdmission(int $id, Closure $alive, Closure $guard, Closure $withdraw): void
    {
        $this->peerWindowAdmissionWaits->park($id, function () use ($id, $alive, $guard, $withdraw): void {
            if (!$alive()) {
                return;
            }
            if (!$guard()) {
                $this->peerWindowAdmissionWaits->remove($id);
                $withdraw(true);
                return;
            }
            $this->watchPeerWindowAdmission($id, $alive, $guard, $withdraw);
        });
    }

    /** Makes the first peer subscriptions eligible after a window or source fact. */
    private function wakePeerWindowAdmissions(): void
    {
        $wakes = $this->peerWindowAdmissionWaits->wake();
        if ($wakes !== null) {
            $this->queueDiagnosticRetirement($wakes);
        }
    }

    /**
     * @param int $slot Index position of the session whose application is pending
     * @param Closure(): void $resume Original transport visit
     * @param int $bytes Encoded effect size
     */
    private function waitForWindowReassessment(int $slot, Closure $resume, int $bytes): void
    {
        ($this->windowReassessmentWaits[$slot] ??= new SplQueue())->enqueue([$resume, $bytes]);
    }

    /**
     * Makes only the visits already waiting at this change eligible for another attempt.
     *
     * @param ?int $slot Session that earned independent local access, or null on a target change
     */
    private function wakeWindowReassessments(?int $slot = null): void
    {
        if ($slot === null) {
            $this->wakePeerWindowAdmissions();
        }
        if ($slot !== null) {
            $pending = $this->windowReassessmentWaits[$slot] ?? null;
            if ($pending !== null) {
                unset($this->windowReassessmentWaits[$slot]);
                $this->queueDiagnosticRetirement(self::resumeWindowReassessments($pending));
            }
        } elseif ($this->windowReassessmentWaits !== []) {
            $pending = $this->windowReassessmentWaits;
            $this->windowReassessmentWaits = [];
            $this->queueDiagnosticRetirement(self::resumeWindowSessions($pending));
        }
    }

    /**
     * @param array<int, SplQueue<array{Closure(): void, int}>> $pending Session buckets at the applied boundary
     * @return Generator<int, int> One bucket or original visit per paid step
     */
    private static function resumeWindowSessions(array $pending): Generator
    {
        while (($slot = array_key_first($pending)) !== null) {
            yield 0;
            $visits = $pending[$slot];
            unset($pending[$slot]);
            yield from self::resumeWindowReassessments($visits);
        }
    }

    /**
     * @param SplQueue<array{Closure(): void, int}> $pending Waiters detached at a decision boundary
     * @return Generator<int, int> One original transport visit per paid step
     */
    private static function resumeWindowReassessments(SplQueue $pending): Generator
    {
        while (!$pending->isEmpty()) {
            yield $pending->bottom()[1];
            [$resume] = $pending->dequeue();
            $resume();
        }
    }

    /**
     * @param ProtectedModeRuntime $view Installed verification window
     * @param string $hash First or additional proof for this session
     * @param Closure(): bool $isCurrent Whether the locally earned right still belongs to this window
     * @throws RtActionsCollectionNameNullException When the protected-mode row is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the row
     * @throws RtWriteBackpressureException When the runtime FIFO cannot take the admission yet
     * @throws HilosException When the runtime update cannot be prepared
     * @throws InvalidArgumentException When the runtime sync cannot be named
     */
    private function applyLocalWindowAdmission(ProtectedModeRuntime $view, string $hash, Closure $isCurrent): void
    {
        if (!$view->admits($hash)) {
            $view->actions->admitSession($hash);
            $this->installedWindowAdmissions?->include($hash);
        }
        foreach ($this->notifyWindowSession($view, $hash, $isCurrent) as $_) {
        }
    }

    /**
     * @param ProtectedModeRuntime $view Installed verification window
     * @param string $hash Session whose first admission is now effective
     * @param Closure(): bool $isCurrent Whether this work still has authority to notify
     * @param ?Closure(string, bool=): FreezeReassessmentDecision $mayReassess Authority across a target update, null for a local 101
     * @return Generator<int, int> Paid index lookup before ordering the original notification
     */
    private function notifyWindowSession(ProtectedModeRuntime $view, string $hash, Closure $isCurrent, ?Closure $mayReassess = null): Generator
    {
        $generation = $this->runtimeGeneration($view);
        if (($hash === $view->browserInitiatorHash() && $this->openedAcceptedWindow !== $generation) || !$isCurrent()) {
            return;
        }
        $keys = $this->windowNoticeKeys ??= new FreezeStringIndex($this->deferFreezeRelease);
        $next = $this->nextWindowNotice++;
        $placement = $keys->rememberPosition($hash, $next);
        if (strlen($hash) <= FreezePayloadRetirement::BYTES_PER_STEP) {
            // The caller's short hash visit already paid for this exact key.
            foreach ($placement as $_) {
            }
        } else {
            foreach ($placement as $bytes) {
                yield $bytes;
            }
        }
        $slot = $placement->getReturn() ?? $next;
        if ($keys !== $this->windowNoticeKeys || !$isCurrent()) {
            return;
        }
        $notice = $this->notifiedWindowSessions[$slot] ??= new FreezeWindowSessionNotice();
        $authority = $notice->authority?->get();
        if ($authority === null) {
            if ($notice->scheduled || $notice->complete) {
                return;
            }
            $stillInstalled = $this->windowGenerationGuard($view);
            $authority = new FreezeWindowSessionAuthority(
                fn (): bool => $stillInstalled() && $this->windowNoticeKeys === $keys,
                fn (): bool => $view->phase === StateProtectedModeRuntime::PHASE_VERIFYING
                    && ($view->browserInitiatorHash() === $hash || $this->installedWindowAdmissions?->contains($hash) === true
                        || $this->installedWindowCircle?->admits($hash) === true),
                fn (Closure $resume, int $bytes) => $this->waitForWindowReassessment($slot, $resume, $bytes),
            );
            $notice->authority = WeakReference::create($authority);
        }
        if ($mayReassess === null) {
            $authority->local = $isCurrent;
            $this->wakeWindowReassessments($slot);
        }
        if ($notice->scheduled || $notice->complete) {
            return;
        }
        if ($mayReassess !== null) {
            $authority->original = static fn (): bool => $isCurrent() || $mayReassess($hash, false) === FreezeReassessmentDecision::Release;
            $authority->accepted = static fn (): FreezeReassessmentDecision => $mayReassess($hash);
        }
        $notice->scheduled = true;
        if ($notice->resume !== null) {
            ($notice->resume)();
            return;
        }
        $this->executor->finishVerifying(new FreezeWindowNotification(function () use ($notice, $authority): bool {
            if ($authority->decide(reassessment: false) === FreezeReassessmentDecision::Release) {
                return true;
            }
            if (!$authority->isWindowCurrent()) {
                $notice->finish();
                return false;
            }
            $notice->scheduled = false;
            $this->circleNoticeIndex = 0;
            if ($this->slaveSyncLocalWork !== null) {
                $this->slaveSyncLocalWork->windowAdmissionNoticeIndex = 0;
                $this->slaveSyncLocalWork->windowInitiatorConsidered = false;
            }
            $this->forgetLocalWindowEffects();
            $this->retryLocalTarget();
            return false;
        }, $hash, $notice));
    }

    /**
     * Retires the exact authority's partial writes while preserving the installed window.
     *
     * @param ?ProtectedModeCatchUpWork $next New attempt, or no remaining authority
     */
    private function replaceLocalCatchUpWork(?ProtectedModeCatchUpWork $next = null): void
    {
        if ($this->slaveSyncLocalWork !== null) {
            $this->cancelLocalRtWait($this->slaveSyncLocalWork);
            $this->installedWindowPasses?->cancelAppend($this->slaveSyncLocalWork);
            $this->installedWindowAdmissions?->cancelAppend($this->slaveSyncLocalWork);
        }
        $this->windowCirclePreparation = null;
        $this->forgetLocalWindowEffects();
        $this->slaveSyncLocalWork = $next;
        $this->wakeWindowReassessments();
    }

    /**
     * @param FreezeIntent $original Target that began preparing this window
     * @param ?FreezeIntent $current Latest target of the same authority
     * @return bool Whether both targets use the same local window and barrier
     */
    private function sameLocalWindowBasis(FreezeIntent $original, ?FreezeIntent $current): bool
    {
        $target = $original->target;
        $next = $current?->target;
        return $next !== null && $current->term === $original->term
            && $next->phase === $target?->phase && $next->entryMode === $target->entryMode
            && $next->barrierClosed === $target->barrierClosed
            && $this->descriptorsMatch($target->preparedDescriptor, $next->preparedDescriptor) === true;
    }

    /**
     * @param FreezePreparedDescriptor $basis Known basis of the local work
     * @param FreezePreparedDescriptor $candidate New complete descriptor
     * @return ?bool Exact match, or null until the separate long basis is reconciled
     */
    private function descriptorsMatch(FreezePreparedDescriptor $basis, FreezePreparedDescriptor $candidate): ?bool
    {
        $basis = $this->descriptorBases[$basis] ?? $basis;
        $known = $this->descriptorBases[$candidate] ?? $candidate;
        if ($basis === $known) {
            return true;
        }
        if ($this->comparedDescriptor === $candidate && $this->comparedBasis === $basis) {
            return $this->descriptorComparisonResult;
        }

        return $basis->matchesBriefly($known);
    }

    /**
     * @param FreezePreparedDescriptor $basis Original local work's basis
     * @param FreezePreparedDescriptor $candidate Latest descriptor to compare with local work
     * @param int $remaining Unspent local catch-up steps
     * @param ?RtWorkBudget $budget Shared freeze allowance
     * @return bool Whether exact comparison is complete
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     */
    private function advanceDescriptorComparison(
        FreezePreparedDescriptor $basis, FreezePreparedDescriptor $candidate, int &$remaining, ?RtWorkBudget $budget,
    ): bool {
        $basis = $this->descriptorBases[$basis] ?? $basis;
        if ($this->comparedDescriptor !== $candidate || $this->comparedBasis !== $basis) {
            $this->comparedDescriptor = $candidate;
            $this->comparedBasis = $basis;
            $this->descriptorComparisonResult = null;
            $this->descriptorComparison = $candidate->matches($basis->value);
        }
        $comparison = $this->descriptorComparison;
        self::advanceWalk($comparison, $remaining, $budget);
        if ($comparison->valid()) {
            return false;
        }
        $this->descriptorComparisonResult = $comparison->getReturn();
        if ($this->descriptorComparisonResult) {
            $this->descriptorBases[$candidate] = $basis;
        }

        return true;
    }

    /** Detaches a superseded cursor. Its payload is retired by the existing freeze owners. */
    private function forgetLocalWindowEffects(): void
    {
        $this->localWindowEffectIntent = null;
        $this->localWindowEffects = null;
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
        if ($held !== null && $this->requestSession === $held && $this->readyDescriptor !== null
            && $this->readyDescriptor->generationMatchesBriefly($intent->target->preparedDescriptor) !== false
            && $work->databaseVerdict?->complete === false) {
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
     * @param int $remaining Unspent local catch-up steps
     * @param ?RtWorkBudget $budget Shared freeze allowance
     * @param ?FreezePreparedDescriptor $releasedTarget Occupied wire target already released by the reconciled history
     * @throws PeerTransportException When the local applied fact cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     * @throws EnvException When current leadership cannot be read
     * @throws RtActionsCollectionNameNullException When the protected-mode collection is unavailable
     * @throws InvalidArgumentException When the lift signal cannot be named or a cursor cost is invalid
     * @throws RtTruthSourceWriteNotAllowedException When this master cannot write the protected-mode row
     */
    private function applyRelease(
        FreezeIntent $intent, ?PeerNodeSession $held, int &$remaining, ?RtWorkBudget $budget, ?FreezePreparedDescriptor $releasedTarget = null,
    ): void {
        $view = $this->runtimeView();
        if ($view === null || $this->rosterStopping || $this->rosterResuming || $this->localDatabaseWork !== null) {
            return;
        }
        $basis = $view->generationValue()?->rootIdentity()->get();
        $occupied = $view->phase !== StateProtectedModeRuntime::PHASE_INACTIVE;
        $work = $this->slaveSyncLocalWork ??= new ProtectedModeCatchUpWork();
        if (isset($this->rtWaits[$work])) {
            return;
        }
        $released = $releasedTarget !== null && $occupied
            ? $this->advanceInstalledGenerationCheck($view, $releasedTarget, $remaining, $budget) : null;
        if ($releasedTarget !== null && $occupied && $released === null) {
            return;
        }
        $generation = $this->advanceRuntimeGeneration($view, $remaining, $budget) ?? $this->localLiftGeneration;
        if ($generation === null && $basis !== null) {
            return;
        }
        $released ??= $generation === null ? false
            : $this->advanceLocalReleaseProof($work, $intent, $generation, $remaining, $budget, $releasedTarget);
        if ($released === null) {
            return;
        }
        if (!$released) {
            if ($occupied) {
                $this->noteUnknownRelease($generation);
            }
            return;
        }
        $this->unknownReleaseGeneration = null;
        if (!$this->isLocalWorkCurrent($held, $intent, $work)) {
            return;
        }
        if (!self::takeLeaderStep($remaining, $budget)) {
            $this->retryLocalTarget();
            return;
        }
        if ($occupied) {
            $full = $view->entryMode === StateProtectedModeRuntime::ENTRY_MODE_FREEZE;
            if ($full && !$this->hasVerifiedFullFreeze($generation) && ($held !== null || $generation !== $this->locallyLedFullGeneration)
                && !$this->completeDatabaseCatchUp($held, $intent, $work)) {
                return;
            }
            if ($held === null && $full && $view->phase !== StateProtectedModeRuntime::PHASE_DEACTIVATING) {
                $prepared = null;
                if ($budget !== null && $this->executor instanceof DaemonProtectedModeExecutor) {
                    $work->phaseDraft ??= $this->preparePhaseWrite($view->actions->prepareDeactivating());
                    $prepared = $this->advancePhaseDraft($work, $remaining, $budget);
                    if ($prepared === null || !$this->isLocalWorkCurrent($held, $intent, $work)
                        || $view->generationValue()?->rootIdentity()->get() !== $basis) {
                        return;
                    }
                }
                try {
                    $this->executor->enterDeactivating($prepared);
                } catch (RtWriteBackpressureException $failure) {
                    if ($prepared === null) {
                        throw $failure;
                    }
                    $this->parkLocalRtWrite($work);
                    return;
                }
                $work->phaseDraft = null;
            }
            if ($view->generationValue()?->rootIdentity()->get() !== $basis) {
                $this->retryLocalTarget();
                return;
            }
            $this->beginLift($view, $held, $intent, $work, $generation, $full);
        }
        if (!$this->rosterResuming && $this->localLiftGeneration === $generation
            && $this->phaseIs(StateProtectedModeRuntime::PHASE_INACTIVE) && $this->isLocalWorkCurrent($held, $intent, $work)) {
            $this->retireLocalWindowInput(null);
            $this->localLiftGeneration = null;
            $this->installedDescriptor = null;
            $this->installedGeneration = null;
            $this->observedDescriptor = null;
            $this->observedTerm = null;
            $this->observedBasis = null;
            $this->readGeneration = null;
            $this->readGenerationRoot = null;
            $this->initiatorCheck = null;
            $this->initiatorCheckTarget = null;
            if ($this->localLiftWasDirect && $intent->target === null && $this->executor instanceof DaemonProtectedModeExecutor) {
                $this->executor->finishDirectLift($this->directLiftGuard($view, $held, $intent, $work));
            } else {
                $this->executor->finishLift();
            }
            if ($this->isLocalWorkCurrent($held, $intent, $work) && $this->phaseIs(StateProtectedModeRuntime::PHASE_INACTIVE)) {
                $this->publishApplied($generation, StateProtectedModeRuntime::PHASE_INACTIVE, false);
            }
        }
    }

    /**
     * Keeps the notice tied to this terminal decision without extending the life of its inputs.
     *
     * @param ProtectedModeRuntime $view Local row whose generation was released
     * @param ?PeerNodeSession $held Exact accepted leader session, or null on the leader
     * @param FreezeIntent $intent Accepted release for the removed generation
     * @param ProtectedModeCatchUpWork $work Local attempt that proved the release
     * @return Closure(): bool Whether the original release still authorizes a reload
     */
    private function directLiftGuard(
        ProtectedModeRuntime $view, ?PeerNodeSession $held, FreezeIntent $intent, ProtectedModeCatchUpWork $work,
    ): Closure {
        $owner = WeakReference::create($this);
        $row = WeakReference::create($view->getState());
        $session = $held === null ? null : WeakReference::create($held);
        $decision = WeakReference::create($intent);
        $attempt = WeakReference::create($work);
        return static function () use ($owner, $row, $session, $decision, $attempt): bool {
            $mode = $owner->get();
            $view = $mode?->runtimeView();
            $held = $session?->get();
            $intent = $decision->get();
            $work = $attempt->get();
            return $view !== null && $view->getState() === $row->get() && $view->phase === StateProtectedModeRuntime::PHASE_INACTIVE
                && ($session === null || $held !== null) && $intent !== null && $work !== null
                && $mode->isLocalWorkCurrent($held, $intent, $work);
        };
    }

    /**
     * @param ProtectedModeRuntime $view Local row whose generation was proved released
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
        ProtectedModeRuntime $view,
        ?PeerNodeSession $held,
        FreezeIntent $intent,
        ProtectedModeCatchUpWork $work,
        string $generation,
        bool $full,
    ): void {
        if ($this->runtimeView()?->getState() !== $view->getState() || !$this->isLocalWorkCurrent($held, $intent, $work)) {
            return;
        }
        $this->executor->enterInactive(
            fn (): bool => $this->isLocalWorkCurrent($held, $intent, $work),
            function () use ($generation, $full, $held): void {
                if ($held === null) {
                    $this->activeFreeze = null;
                }
                $this->localLiftGeneration = $generation;
                $this->localLiftWasDirect = !$full;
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
     * @param int $remaining Unspent local catch-up steps
     * @param ?RtWorkBudget $budget Shared freeze allowance
     * @throws EnvException When current authority cannot be read
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     * @throws PeerTransportException When the ready reply declares an invalid delivery class
     */
    private function relayReady(PeerNodeSession $held, FreezeIntent $intent, int &$remaining, ?RtWorkBudget $budget): void
    {
        $target = $intent->target;
        $ready = $this->readyDescriptor;
        $request = $this->pendingEnable;
        if ($ready === null || $request === null || !$this->matchesEnableReadyTarget($target, $request)
            || $this->requestSession !== $held || $intent->term !== $this->requestTerm
            || !$this->localFactMatchesTarget($target) || $this->localApplied?->phase !== $target->phase || !$this->localApplied->barrierReady
            || $this->readAuthority($held) !== $intent) {
            return;
        }

        $installed = $target->preparedDescriptor;
        $same = $this->descriptorsMatch($ready, $installed) ?? $this->descriptorsMatch($installed, $ready);
        if ($same === null) {
            // Use the installed target as the basis so its established comparison stays reusable.
            if (!$this->advanceDescriptorComparison($installed, $ready, $remaining, $budget)) {
                $this->retryLocalTarget();
                return;
            }
            $same = $this->descriptorsMatch($installed, $ready);
        }

        if ($this->readyDescriptor === $ready && $this->pendingEnable !== null
            && $this->requestSession === $held && $this->readAuthority($held) === $intent) {
            if ($same !== true || $target->descriptor->freezeId === null) {
                $this->finishEnableRequest(new PeerRequestOutcome(DeliveryOutcome::Unknown));
                return;
            }
            $reply = $this->pendingEnableReply;
            if ($reply === null) {
                $this->finishEnableRequest(new PeerRequestOutcome(
                    DeliveryOutcome::Done, reply: new PeerProtectedModeReadyDTO($target->descriptor->freezeId),
                ));
                return;
            }
            $this->clearEnableRequest();
            $reply->done(new PeerProtectedModeReadyDTO($target->descriptor->freezeId), $this->readyAdmission($intent, $held));
        }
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
     * @param ProtectedModeRuntime $view Exact installed verification row
     * @return Closure(): bool Whether the same installed window still owns the effect
     */
    private function windowGenerationGuard(ProtectedModeRuntime $view): Closure
    {
        $generation = $view->generationValue()?->rootIdentity();

        return fn (): bool => !$this->slaveSyncDraining && $this->runtimeView()?->getState() === $view->getState()
            && $view->phase === StateProtectedModeRuntime::PHASE_VERIFYING && $generation?->get() !== null
            && $generation->get() === $view->generationValue()?->rootIdentity()->get();
    }

    /**
     * @param FreezeTarget $target Target whose local effect is being tested
     * @return bool Whether the local fact belongs to the generation still installed
     */
    private function localFactMatchesTarget(FreezeTarget $target): bool
    {
        $view = $this->runtimeView();
        $root = $view?->generationValue()?->rootIdentity()->get();

        return $root !== null && $this->localAppliedGeneration?->get() === $root
            && $this->installedGenerationMatches($view, $target->preparedDescriptor) === true;
    }

    /**
     * @param ?ProtectedModeRuntime $view Local row whose generation is needed
     * @param FreezePreparedDescriptor $target Exact accepted descriptor
     * @return ?bool Match, mismatch, or an identity needing the portioned comparison
     */
    private function installedGenerationMatches(?ProtectedModeRuntime $view, FreezePreparedDescriptor $target): ?bool
    {
        $installed = $view?->generationValue();
        if ($installed === null) {
            return false;
        }
        $root = $installed->rootIdentity()->get();
        if ($this->installedDescriptor !== null && $this->installedGeneration?->rootIdentity()->get() === $root
            && $this->descriptorsMatch($this->installedDescriptor, $target) === true) {
            return true;
        }
        if ($this->generationCheckTarget === $target && $this->generationCheckRoot?->get() === $root && !$this->generationCheck->valid()) {
            return $this->generationCheck->getReturn();
        }

        return $target->matchesShortGeneration($installed);
    }

    /**
     * @param ProtectedModeRuntime $view Exact local row
     * @param FreezePreparedDescriptor $target Accepted generation to compare
     * @param int $remaining Unspent local catch-up steps
     * @param ?RtWorkBudget $budget Shared freeze allowance
     * @return ?bool Exact verdict, or null until the rest of the comparison can be paid
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     */
    private function advanceInstalledGenerationCheck(
        ProtectedModeRuntime $view, FreezePreparedDescriptor $target, int &$remaining, ?RtWorkBudget $budget,
    ): ?bool {
        $same = $this->installedGenerationMatches($view, $target);
        if ($same !== null) {
            return $same;
        }
        $installed = $view->generationValue();
        $root = $installed->rootIdentity();
        try {
            if ($this->generationCheckTarget !== $target || $this->generationCheckRoot?->get() !== $root->get()) {
                $this->generationCheckTarget = $target;
                $this->generationCheckRoot = $root;
                $this->generationCheck = FreezeWindowLocalHashes::payRt(
                    FreezeScannedText::matchesRow($installed->reader(), $target->value->freezeId),
                );
            }
            self::advanceWalk($this->generationCheck, $remaining, $budget);
        } catch (InvalidFormatException|LogicException $failure) {
            $this->generationCheckTarget = null;
            $this->generationCheck = null;
            Logger::error('Protected mode: the installed generation could not be compared: ' . $failure->getMessage());
            return false;
        }
        if ($this->generationCheck->valid() || $view->generationValue()?->rootIdentity()->get() !== $root->get()) {
            $this->retryLocalTarget();
            return null;
        }

        return $this->generationCheck->getReturn();
    }

    /**
     * @param ProtectedModeRuntime $view Installed runtime row with matching generation
     * @param FreezePreparedDescriptor $target The selected target with that same generation
     * @return ?bool Whether the initiating agent matches, or null until the type comparison completes
     */
    private function installedInitiatorMatches(ProtectedModeRuntime $view, FreezePreparedDescriptor $target): ?bool
    {
        if ($this->installedDescriptor !== null && $this->installedGeneration?->rootIdentity()->get()
            === $view->generationValue()?->rootIdentity()->get() && $this->descriptorsMatch($this->installedDescriptor, $target) === true) {
            return true;
        }
        [$type] = $view->watchdogInitiatorValues();
        if ($type === null || $view->initiatorAgentIndex !== $target->value->initiatorAgentIndex) {
            return false;
        }
        if (strlen($target->value->initiatorAgentType) <= self::SHORT_RUNTIME_TEXT_BYTES) {
            return $type->shortText(self::SHORT_RUNTIME_TEXT_BYTES) === $target->value->initiatorAgentType;
        }
        if ($this->initiatorCheckTarget === $target && $this->initiatorCheckRoot?->get() === $type->rootIdentity()->get()
            && $this->initiatorCheck?->valid() === false) {
            return $this->initiatorCheck->getReturn();
        }

        return null;
    }

    /**
     * @param ProtectedModeRuntime $view Local row whose initiator must match
     * @param FreezePreparedDescriptor $target Candidate with a matching generation
     * @param int $remaining Unspent catch-up steps
     * @param ?RtWorkBudget $budget Shared freeze allowance
     * @return ?bool Exact verdict, or null while the type comparison still needs an allowance
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     */
    private function advanceInstalledInitiatorCheck(
        ProtectedModeRuntime $view, FreezePreparedDescriptor $target, int &$remaining, ?RtWorkBudget $budget,
    ): ?bool {
        $same = $this->installedInitiatorMatches($view, $target);
        if ($same !== null) {
            return $same;
        }
        [$type] = $view->watchdogInitiatorValues();
        $root = $type->rootIdentity();
        if ($this->initiatorCheckTarget !== $target || $this->initiatorCheckRoot?->get() !== $root->get()) {
            $this->initiatorCheckRoot = $root;
            $this->initiatorCheckTarget = $target;
            $this->initiatorCheck = $this->matchesRuntimeText($type, $target->value->initiatorAgentType);
        }
        self::advanceWalk($this->initiatorCheck, $remaining, $budget);
        if ($this->initiatorCheck->valid()) {
            $this->retryLocalTarget();
            return null;
        }

        return $this->installedInitiatorMatches($view, $target);
    }

    /**
     * @param FreezeTarget $target Descriptor just published by a local runtime action
     * @param ?ProtectedModeRuntime $view Local row whose immutable identity carries the descriptor
     * @param int $term Term of the original decision
     */
    private function recordInstalledDescriptor(FreezeTarget $target, ?ProtectedModeRuntime $view, int $term): void
    {
        $this->installedDescriptor = $target->preparedDescriptor;
        $this->installedGeneration = $view?->generationValue();
        if ($view !== null) {
            $this->observeDescriptor($target, $view, $term);
        }
    }

    /**
     * A confirmed match after bootstrap counts for visits without replacing the cache of actual RT writes.
     *
     * @param FreezeTarget $target Locally installed or confirmed target
     * @param ProtectedModeRuntime $view Row checked by this application
     * @param int $term Term of the publication that supplied the descriptor
     */
    private function observeDescriptor(FreezeTarget $target, ProtectedModeRuntime $view, int $term): void
    {
        if ($this->runtimeView()?->getState() !== $view->getState() || $view->entryMode !== $target->entryMode
            || $view->freezeAttemptId !== $target->descriptor->freezeAttemptId
            || $this->installedGenerationMatches($view, $target->preparedDescriptor) !== true) {
            return;
        }
        $this->observedBasis = $view->freezeGenerationBasis();
        $this->observedDescriptor = $target->preparedDescriptor;
        $this->observedTerm = $term;
    }

    /**
     * @param ?ProtectedModeRuntime $view Current row, if mounted
     * @return ?string Generation from the version that is still installed
     */
    private function runtimeGeneration(?ProtectedModeRuntime $view): ?string
    {
        $current = $view?->generationValue();
        if ($current === null) {
            return null;
        }
        $root = $current->rootIdentity()->get();
        if ($this->installedGeneration?->rootIdentity()->get() === $root) {
            return $this->installedDescriptor?->value->freezeId;
        }
        if ($this->readGenerationRoot?->get() === $root) {
            return $this->readGeneration;
        }
        if ($this->generationCheckTarget !== null && $this->generationCheckRoot?->get() === $root
            && $this->generationCheck?->valid() === false && $this->generationCheck->getReturn()) {
            return $this->generationCheckTarget->value->freezeId;
        }

        return $this->slaveSyncLoop === null ? $view->freezeId : $current->shortText(self::SHORT_RUNTIME_TEXT_BYTES);
    }

    /**
     * @param ProtectedModeRuntime $view Live row being examined
     * @param ?Closure(): bool $isCurrent Original work that is still entitled to the read
     * @return Generator<int, int, mixed, ?string> Unchanged installed identity, read in paid portions
     */
    private function prepareRuntimeGeneration(ProtectedModeRuntime $view, ?Closure $isCurrent = null): Generator
    {
        $current = $view->generationValue();
        $generation = $this->runtimeGeneration($view);
        if ($current === null || $generation !== null) {
            return $generation;
        }
        $root = $current->rootIdentity();
        $read = $this->readRuntimeText($current);
        foreach ($read as $bytes) {
            yield $bytes;
            if ($isCurrent?->__invoke() === false || $view->generationValue()?->rootIdentity()->get() !== $root->get()) {
                return null;
            }
        }
        $this->readGenerationRoot = $root;
        return $this->readGeneration = $read->getReturn();
    }

    /**
     * @param ProtectedModeRuntime $view Exact earlier local row
     * @param int $remaining Unspent catch-up steps
     * @param ?RtWorkBudget $budget Shared freeze allowance
     * @return ?string Installed identity, or null until its original cursor settles
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     */
    private function advanceRuntimeGeneration(ProtectedModeRuntime $view, int &$remaining, ?RtWorkBudget $budget): ?string
    {
        $generation = $this->runtimeGeneration($view);
        $root = $view->generationValue()?->rootIdentity();
        if ($generation !== null || $root === null) {
            $this->generationRead = null;
            return $generation;
        }
        if ($this->generationRead === null || $this->generationReadRoot?->get() !== $root->get()) {
            $this->generationReadRoot = $root;
            $this->generationRead = $this->prepareRuntimeGeneration($view);
        }
        self::advanceWalk($this->generationRead, $remaining, $budget);
        if ($this->generationRead->valid()) {
            $this->retryLocalTarget();
            return null;
        }
        $generation = $this->generationRead->getReturn();
        $this->generationRead = null;

        return $generation;
    }

    /**
     * @param ?RtRowValues $value Immutable installed text
     * @return Generator<int, int, mixed, ?string> Exact original text in paid fragments
     */
    private function readRuntimeText(?RtRowValues $value): Generator
    {
        $short = $value?->shortText(self::SHORT_RUNTIME_TEXT_BYTES);
        if ($value === null || $short !== null) {
            return $short;
        }
        try {
            return yield from WorkerCircleWork::paidRtSteps(FreezeScannedText::readRow($value->reader()));
        } catch (InvalidFormatException|LogicException $failure) {
            Logger::error('Protected mode: installed identity could not be read: ' . $failure->getMessage());
            return null;
        }
    }

    /**
     * @param ?RtRowValues $value Immutable installed text
     * @param ?string $expected Exact corresponding text from a checked decision
     * @return Generator<int, int, mixed, bool> Exact comparison in paid fragments
     */
    private function matchesRuntimeText(?RtRowValues $value, ?string $expected): Generator
    {
        if ($value === null || $expected === null) {
            return $value === null && $expected === null;
        }
        if (strlen($expected) <= self::SHORT_RUNTIME_TEXT_BYTES) {
            return $value->shortText(self::SHORT_RUNTIME_TEXT_BYTES) === $expected;
        }
        try {
            return yield from WorkerCircleWork::paidRtSteps(FreezeScannedText::matchesRow($value->reader(), $expected));
        } catch (InvalidFormatException|LogicException $failure) {
            Logger::error('Protected mode: installed identity could not be compared: ' . $failure->getMessage());
            return false;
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
