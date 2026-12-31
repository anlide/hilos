<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Generator;
use Hilos\Cluster\AgentSignalSink;
use Hilos\Cluster\ClientSignalSink;
use Hilos\Cluster\Consensus\ClusterConsensusConfig;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\Connections\ClusterAcceptKey;
use Hilos\Cluster\ClusterNode;
use Hilos\Cluster\LeadershipObserver;
use Hilos\Cluster\MembershipObserver;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\RtSyncSink;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerFreezePartDTO;
use Hilos\Cluster\Peer\DTO\PeerPingDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerPongDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeDisableDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeEnableDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeReadyDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSyncStreamDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\DTO\PeerWelcomeDTO;
use Hilos\Cluster\Peer\PeerCleanup;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Peer\Request\PeerRequests;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Cluster\Peer\Topic\FreezeWindowAdmission;
use Hilos\Cluster\Peer\Topic\FreezeTopic;
use Hilos\Cluster\Peer\Topic\FreezeWindowInput;
use Hilos\Cluster\Peer\Topic\FreezeApplied;
use Hilos\Cluster\Peer\Topic\FreezeChange;
use Hilos\Cluster\Peer\Topic\FreezeIntent;
use Hilos\Cluster\Peer\Topic\FreezeJsonWriter;
use Hilos\Cluster\Peer\Topic\FreezePeerInput;
use Hilos\Cluster\Peer\Topic\FreezePicture;
use Hilos\Cluster\Peer\Topic\FreezeScannedText;
use Hilos\Cluster\Peer\Topic\FreezeTarget;
use Hilos\Cluster\Peer\Topic\FreezeWindow;
use Hilos\Cluster\Peer\Topic\HostedAgentsChange;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\Topic\MembershipLeadershipClaim;
use Hilos\Cluster\Peer\Topic\PeerPlacementTopicSession;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Placement\AgentLocation;
use Hilos\Cluster\Placement\NodeCapacities;
use Hilos\Cluster\Placement\PlacementExecutor;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\ResourceProfile;
use Hilos\Cluster\WorkerPlacement;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\SocketConstants;
use Hilos\Core\Daemon\ActionRequestSource;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\PeerActionRequestSource;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalDelivery;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Database\DTO\ReHydrateVerdict;
use Hilos\Hilos;
use Hilos\ProtectedMode\ClusterProtectedMode;
use Hilos\ProtectedMode\DTO\ProtectedModeCircleSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeDisableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeEnableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModePassSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeProgressSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\ProtectedMode\DTO\ProtectedModeRefreezeSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeVerifySignalData;
use Hilos\ProtectedMode\FreezeDispatchBudget;
use Hilos\ProtectedMode\ProtectedModeRefusalCopy;
use Hilos\Runtime\Ordinary\RtOrdinaryAdmission;
use Hilos\Runtime\Ordinary\RtOrdinaryQueue;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Runtime\RtRowValues;
use Hilos\Backup\BackupScope;
use Hilos\Runtime\State\Item\BackupRuntime;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Runtime\Stream\RtSyncStreamFrame;
use Hilos\Runtime\Stream\RtSyncStreamSettle;
use Hilos\Runtime\View\Item\ProtectedModeRuntime as ProtectedModeView;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\Worker\WorkerCircleWork;
use Hilos\Tests\Unit\Cluster\Placement\FakePlacementExecutor;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Tests\Unit\ProtectedMode\ClusterProtectedModeTestRtContext;
use Hilos\Tests\Unit\ProtectedMode\FakeClusterInitiatorRelay;
use Hilos\Tests\Unit\ProtectedMode\FakeProtectedModeExecutor;
use Hilos\Tests\Unit\ProtectedMode\ProtectedModeCatchUpRequests;
use Hilos\TruthSource\RtNodeSourceMap;
use Hilos\TruthSource\RtReplicaOriginMap;
use Hilos\TruthSource\RtTruthSourceRegistry;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use SplQueue;

require_once dirname(__DIR__, 2) . '/ProtectedMode/ClusterProtectedModeTest.php';

/** A stand tick cannot isolate individual freeze frames. Real peer servers use scripted streams here. */
final class PeerFreezeTopicTest extends TestCase
{
    use ProtectedModeCatchUpRequests;

    private const string LEADER = 'leader';
    private const string WITNESS = 'witness';
    private const string FOLLOWER = 'follower';
    private const string SLAVE = 'slave';
    private const string AGENT = HilosAgentType::HILOS_BACKUP;
    private const string VISITOR_KEY = 'visitor-connection';
    private const string INITIATOR_HASH = 'initiator-session-hash';
    private const string PASS_HASH = 'verification-pass-hash';
    private const string ADMITTED_HASH = 'admitted-session-hash';
    private const string CIRCLE_HASH = 'circle-session-hash';

    private ScriptedPeerNetwork $network;

    private ScriptedPeerPipe $votingPipe;

    /** @var array<string, ClusterProtectedMode> Coordinators by node */
    private array $modes = [];

    /** @var array<string, FakeProtectedModeExecutor> Observable local effects by node */
    private array $executors = [];

    /** @var array<string, ClusterCoordinator> Master consensus by node */
    private array $masters = [];

    private WorkerCircleWork $leaderRtWork;

    private ?string $heldFreezeNode = null;
    private string $initiator = self::WITNESS;
    private int $now = 1000;
    private ?int $requestClock = null;
    private int $requestMs = 1000;

    /** Mount the stable voting pair used during the cuts. */
    protected function setUp(): void
    {
        $this->network = new ScriptedPeerNetwork();
        $this->leaderRtWork = new WorkerCircleWork(new FreezeDispatchBudget());
        RtTruthSourceRegistry::registerDaemon(ProtectedModeRuntime::RT_ITEM);
        $this->addNode(self::LEADER, NodeRole::Master);
        $this->addNode(self::WITNESS, NodeRole::Master);
        $this->votingPipe = $this->network->link(self::WITNESS, self::LEADER);
        $this->network->run();
        $this->tickConsensus();
        $this->now += 2;
        $this->network->within(self::LEADER, fn () => $this->masters[self::LEADER]->tick($this->now));
        $this->settle();
        self::assertTrue($this->masters[self::LEADER]->amLeader());
        $this->tickConsensus();
        $this->settle();
        self::assertSame(self::LEADER, $this->masters[self::WITNESS]->leaderId());
    }

    /** Restore the process-wide runtime registration and scripted transports. */
    protected function tearDown(): void
    {
        try {
            $this->network->close();
        } finally {
            RtTruthSourceRegistry::unregisterDaemon(ProtectedModeRuntime::RT_ITEM);
        }
    }

    /**
     * @param NodeRole $role Role of the initiator whose target is lost
     */
    #[TestWith([NodeRole::Master], 'follower master')]
    #[TestWith([NodeRole::Slave], 'slave')]
    public function testFullEntryReplaysTheActivatingTargetBeforeReady(NodeRole $role): void
    {
        $peer = $this->addParticipant($role);
        $this->initiator = $peer;
        $pipe = $this->connect($peer);
        $held = $this->session(self::LEADER, $peer);
        $pipe->hold(self::LEADER);
        $generation = $this->enable();
        $lost = $this->cutBefore($pipe, self::LEADER, self::intentFrame(ProtectedModeRuntime::PHASE_ACTIVATING, false));
        $this->stop(self::LEADER, self::WITNESS);
        self::assertSame([$peer], $this->modes[self::LEADER]->pendingNodeIds());
        self::assertSame(ProtectedModeRuntime::PHASE_INACTIVE, $this->row($peer)->phase);
        self::assertSame([], $this->executors[$peer]->calls);

        $resumed = $this->connect($peer);
        $this->assertReplay($held, $peer, $resumed, self::LEADER, $lost);
        self::assertSame($generation, $this->row($peer)->freezeId);
        self::assertSame(ProtectedModeRuntime::PHASE_ACTIVATING, $this->row($peer)->phase);
        self::assertTrue($this->row($peer)->locksOut(null, self::INITIATOR_HASH));
        $this->assertEffect($peer, 'enterActivating', 1);
        $this->assertEffect($peer, 'notifyInitiatorReady', 0);
        self::assertNull($this->picture(self::LEADER, $peer)?->applied);

        $this->network->within($peer, $this->modes[$peer]->onRosterStopped(...));
        $this->tickFreeze($peer);
        $this->network->run();
        $this->tickFreeze(self::LEADER);
        $this->network->run();
        self::assertCount(1, $this->readyOutcomes($resumed->deliveredFrames(self::LEADER)));
        self::assertSame(ProtectedModeRuntime::PHASE_ACTIVATING, $this->row($peer)->phase);
        $this->assertEffect($peer, 'notifyInitiatorReady', 0);

        $this->settle();
        $this->assertReady($peer, $resumed, $generation, ProtectedModeRuntime::PHASE_ACTIVE);
        $this->assertEffect($peer, 'enterActivating', 1);
    }

    /**
     * @param NodeRole $role Role of the initiator whose direct window is lost
     */
    #[TestWith([NodeRole::Master], 'follower master')]
    #[TestWith([NodeRole::Slave], 'slave')]
    public function testDirectEntryReplaysVerifyingBeforeTheLiveRequestIsReady(NodeRole $role): void
    {
        $peer = $this->addParticipant($role);
        $this->initiator = $peer;
        $pipe = $this->connect($peer);
        $held = $this->session(self::LEADER, $peer);
        $pipe->hold(self::LEADER);
        $generation = $this->enable(direct: true);
        $lost = $this->cutBefore($pipe, self::LEADER, self::intentFrame(ProtectedModeRuntime::PHASE_VERIFYING, false));
        self::assertSame([$peer], $this->modes[self::LEADER]->pendingNodeIds());
        self::assertSame(ProtectedModeRuntime::PHASE_INACTIVE, $this->row($peer)->phase);
        $this->assertEffect($peer, 'notifyInitiatorReady', 0);

        $resumed = $this->connect($peer);
        $this->assertReplay($held, $peer, $resumed, self::LEADER, $lost);
        $this->assertReady($peer, $resumed, $generation, ProtectedModeRuntime::PHASE_VERIFYING);
        $this->assertEffect($peer, 'importLocalFreeze', 1);
        $this->assertEffect($peer, 'enterActivating', 0);
        $this->assertEffect($peer, 'catchUpLocalDatabase', 0);
        self::assertFalse($this->row($peer)->locksOut(self::VISITOR_KEY, self::INITIATOR_HASH));
        self::assertTrue($this->row($peer)->locksOut(self::VISITOR_KEY, 'unrelated-session'));

        $resumed->hold(self::LEADER);
        $this->photographCircle();
        self::assertFalse($this->row($peer)->locksOut(self::VISITOR_KEY, self::CIRCLE_HASH));
        self::assertFalse($this->row($peer)->circlePhotographed);
        $this->assertEffect($peer, 'finishVerifying', 0);
        $resumed->release(self::LEADER);
        $this->settle();
        $this->assertEffect($peer, 'finishVerifying', 1);
        self::assertFalse($this->row($peer)->locksOut(self::VISITOR_KEY, self::CIRCLE_HASH));
        self::assertFalse($this->row(self::LEADER)->locksOut(self::VISITOR_KEY, self::CIRCLE_HASH));
        $this->assertEffect($peer, 'notifyInitiatorReady', 1);
    }

    /** @param bool $direct Whether closing moves to verifying or active */
    #[TestWith([false], 'full stop')]
    #[TestWith([true], 'direct window')]
    public function testLiveEnableWaitsForPositionAndForLocalApplication(bool $direct): void
    {
        $peer = $this->addParticipant(NodeRole::Slave);
        $this->initiator = $peer;
        $pipe = $this->connect($peer);
        $generation = $this->enable($direct, beforeClosure: true, freezeAttemptId: 'attempt-first');
        if (!$direct) {
            foreach ([self::LEADER, self::WITNESS, $peer] as $node) {
                $this->network->within($node, $this->modes[$node]->onRosterStopped(...));
                if ($node !== self::LEADER) {
                    $this->tickFreeze($node);
                }
            }
            $this->network->run();
        }

        $server = $this->network->server(self::LEADER);
        $held = $this->session(self::LEADER, $peer);
        $pipe->hold($peer);
        $this->network->within(self::LEADER, static fn () => $held->rtSyncStream()->send(
            new RtSyncCreatedSignalData('test_collection', 'row', ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]),
            self::LEADER,
        ));
        $this->tickFreeze(self::LEADER);
        $this->network->run();

        $phase = $direct ? ProtectedModeRuntime::PHASE_VERIFYING : ProtectedModeRuntime::PHASE_ACTIVE;
        $intent = new ReflectionProperty(ClusterProtectedMode::class, 'leaderIntent')->getValue($this->modes[self::LEADER]);
        self::assertTrue($intent->target->barrierClosed);
        self::assertSame($generation, $intent->target->descriptor->freezeId);
        self::assertSame($phase, $this->row(self::LEADER)->phase);
        self::assertFalse($server->hasPositionedFreezeIntent($held, $intent));
        $frameTypes = array_map(ScriptedPeerTransport::frameType(...), $pipe->deliveredFrames(self::LEADER));
        self::assertContains(PeerRtSyncStreamDTO::MESSAGE_TYPE, $frameTypes);
        self::assertSame([], $this->readyOutcomes($pipe->deliveredFrames(self::LEADER)));
        $this->assertEffect($peer, 'notifyInitiatorReady', 0);

        $pipe->release($peer);
        $this->network->run();
        self::assertTrue($server->hasPositionedFreezeIntent($held, $intent));
        $this->tickFreeze(self::LEADER);
        $this->network->run();
        self::assertTrue($this->picture($peer, self::LEADER)?->intent?->target?->barrierClosed);
        self::assertSame('attempt-first', $this->picture($peer, self::LEADER)?->intent?->target?->descriptor->freezeAttemptId);
        self::assertSame($direct ? $phase : ProtectedModeRuntime::PHASE_ACTIVATING, $this->row($peer)->phase);
        self::assertCount(1, $this->readyOutcomes($pipe->deliveredFrames(self::LEADER)));
        $this->assertEffect($peer, 'notifyInitiatorReady', 0);

        $this->settle();
        $this->assertReady($peer, $pipe, $generation, $phase);
        $original = $this->readyOutcomes($pipe->deliveredFrames(self::LEADER))[0];
        $this->network->within(self::LEADER, static fn () => $server->sendToNode($peer, $original));
        $this->settle();
        $this->assertEffect($peer, 'notifyInitiatorReady', 1);

        $effects = $this->executors[$peer]->calls;
        $leaderEffects = $this->executors[self::LEADER]->calls;
        $beforeRetry = count($pipe->deliveredFrames(self::LEADER));
        self::assertSame($generation, $this->enable($direct, freezeAttemptId: 'attempt-second'));
        $retryFrames = array_slice($pipe->deliveredFrames(self::LEADER), $beforeRetry);
        self::assertSame([DeliveryRefusalReason::FreezeConflict], $this->refusalReasons($retryFrames));
        self::assertSame([], $this->readyOutcomes($retryFrames));

        self::assertSame($generation, $this->enable($direct, freezeAttemptId: 'attempt-first'));
        self::assertSame('attempt-first', $this->row($peer)->freezeAttemptId);
        self::assertSame('attempt-first', $this->row(self::LEADER)->freezeAttemptId);
        self::assertSame([...$effects, 'notifyInitiatorReady'], $this->executors[$peer]->calls);
        self::assertSame($leaderEffects, $this->executors[self::LEADER]->calls);
        $retryFrames = array_slice($pipe->deliveredFrames(self::LEADER), $beforeRetry);
        self::assertCount(1, $this->readyOutcomes($retryFrames));
        $this->assertApplied($peer, $generation, $phase, true);
    }

    /** @param string $initiator Node where the numbered repeat originates */
    #[TestWith([self::WITNESS], 'follower')]
    #[TestWith([self::LEADER], 'local leader')]
    public function testANewRequestCanConfirmTheSameClosedFullFreeze(string $initiator): void
    {
        $this->initiator = $initiator;
        $generation = $this->enable(freezeAttemptId: 'original-attempt');
        $this->stop(self::LEADER, self::WITNESS);
        $this->photographCircle();
        $skippedFrames = count($this->votingPipe->deliveredFrames(self::LEADER));
        $effects = array_map(static fn (FakeProtectedModeExecutor $executor): array => $executor->calls, $this->executors);
        $repeat = new ProtectedModeEnableSignalData(
            'restore', null, null, self::AGENT, null, $initiator, freezeAttemptId: 'repeat-attempt', expectedFreezeId: $generation,
        );

        $outcomes = $this->requestEnableWithReply($repeat);

        $this->assertSame([DeliveryOutcome::Done], array_column($outcomes, 'outcome'));
        $this->assertEquals(new PeerProtectedModeReadyDTO($generation), $outcomes[0]->reply);
        $frames = array_slice($this->votingPipe->deliveredFrames(self::LEADER), $skippedFrames);
        $this->assertCount($initiator === self::WITNESS ? 1 : 0, $this->readyOutcomes($frames));
        $this->assertSame([], $this->refusalReasons($frames));
        foreach ([self::LEADER, self::WITNESS] as $node) {
            $this->assertSame($generation, $this->row($node)->freezeId);
            $this->assertSame('original-attempt', $this->row($node)->freezeAttemptId);
            $this->assertSame(1, $this->row($node)->circleNamedCount);
            $this->assertSame([self::CIRCLE_HASH], $this->row($node)->circleSessionTokenHashes);
            $this->assertSame($effects[$node], $this->executors[$node]->calls);
        }
    }

    /**
     * @param bool $empty Whether the leader accepted a photograph with no named verifiers
     * @param int $namedCount Named verifiers in a nonempty photograph
     */
    #[TestWith([false], 'named photograph')]
    #[TestWith([true], 'empty photograph')]
    #[TestWith([false, 70], 'photograph larger than the retirement budget')]
    public function testTheRestartedInitiatorReceivesTheAcceptedPhotographBeforeReady(bool $empty, int $namedCount = 1): void
    {
        $other = $this->addParticipant(NodeRole::Master);
        $otherPipe = $this->connect($other);
        $generation = $this->enable(freezeAttemptId: 'original-attempt');
        $this->stop(self::LEADER, self::WITNESS, $other);
        $hashes = $empty ? [] : ($namedCount === 1 ? [self::CIRCLE_HASH]
            : array_map(static fn (int $number): string => hash('sha256', "verifier-{$number}"), range(1, $namedCount)));
        $this->ask(self::WITNESS, static fn (ClusterProtectedMode $mode) =>
            $mode->requestCircle(new ProtectedModeCircleSignalData(self::AGENT, null, count($hashes), $hashes, $generation)));
        self::assertTrue($this->row(self::LEADER)->circlePhotographed);
        $stored = ProtectedModeRuntime::fromRow($this->row(self::WITNESS)->toArray());
        $previous = $this->session(self::LEADER, self::WITNESS);
        $this->votingPipe->cut();
        $this->network->run();
        $this->expire(self::WITNESS);
        $this->addNode(self::WITNESS, NodeRole::Master, $stored);
        $fresh = $this->connect(self::WITNESS);
        self::assertNotSame($previous, $this->session(self::LEADER, self::WITNESS));
        $this->stop(self::WITNESS);
        $this->assertApplied(self::WITNESS, $generation, ProtectedModeRuntime::PHASE_ACTIVE, true);
        self::assertTrue($this->row(self::WITNESS)->circlePhotographed);
        self::assertSame($hashes, $this->row(self::WITNESS)->circleSessionTokenHashes);
        $freshBefore = count($fresh->deliveredFrames(self::LEADER));
        $otherBefore = count($otherPipe->deliveredFrames(self::LEADER));
        $repeat = new ProtectedModeEnableSignalData(
            'restore', null, null, self::AGENT, null, self::WITNESS, freezeAttemptId: 'repeat-attempt', expectedFreezeId: $generation,
        );

        $atReady = null;
        $topic = new ReflectionProperty(PeerServer::class, 'freezeTopic')->getValue($this->network->server(self::LEADER));
        $loop = new EventLoop();
        $topic->bindDeliveryLoop($loop);
        try {
            $outcomes = $this->requestEnableWithReply($repeat, static function () use (&$atReady): void {
                $view = Hilos::$rt->hilosProtectedModeRuntime;
                $atReady = [$view->circlePhotographed, $view->circleNamedCount, $view->circleSessionTokenHashes];
            });
            $this->drainFreezeBudget(self::LEADER, $topic, $loop);
            $this->settle();
        } finally {
            $topic->bindDeliveryLoop(null);
            $loop->close();
        }

        self::assertSame([DeliveryOutcome::Done], array_column($outcomes, 'outcome'));
        $numbered = $this->numberedFrames($fresh->deliveredFrames(self::LEADER));
        $photos = array_values(array_filter($numbered, static fn (array $pair): bool =>
            self::photographedTarget($pair[1])?->descriptor->freezeId === $generation));
        $ready = $this->readyOutcomes(array_slice($fresh->deliveredFrames(self::LEADER), $freshBefore));
        self::assertCount(1, $ready);
        self::assertSame($generation, $ready[0]->reply->freezeId);
        $readyPosition = array_find($numbered, static fn (array $pair): bool => $pair[1] == $ready[0]);
        self::assertNotEmpty($photos);
        self::assertLessThan($readyPosition[0], $photos[0][0]);
        $snapshot = self::photographedTarget($photos[0][1])->window->circle;
        self::assertSame(count($hashes), $snapshot->namedCount);
        self::assertSame($hashes, $snapshot->sessionTokenHashes);
        self::assertSame([true, $snapshot->namedCount, $snapshot->sessionTokenHashes], $atReady);
        self::assertSame('original-attempt', $this->row(self::WITNESS)->freezeAttemptId);
        self::assertSame($snapshot->sessionTokenHashes, $this->row(self::WITNESS)->circleSessionTokenHashes);
        $otherFrames = array_slice($otherPipe->deliveredFrames(self::LEADER), $otherBefore);
        self::assertSame([], $this->readyOutcomes($otherFrames));
    }

    /**
     * @param string $initiator Node where the repeat originates
     * @param bool $replace Whether another full freeze follows the release
     */
    #[TestWith([self::WITNESS, false], 'follower after release')]
    #[TestWith([self::WITNESS, true], 'follower after replacement')]
    #[TestWith([self::LEADER, false], 'local leader after release')]
    #[TestWith([self::LEADER, true], 'local leader after replacement')]
    public function testADelayedRepeatRefusesAfterTheObservedFullFreezeEnds(string $initiator, bool $replace): void
    {
        $this->initiator = $initiator;
        $generation = $this->enable(freezeAttemptId: 'original-attempt');
        $this->stop(self::LEADER, self::WITNESS);
        $repeat = new ProtectedModeEnableSignalData(
            'restore', null, null, self::AGENT, null, $initiator, freezeAttemptId: 'repeat-attempt', expectedFreezeId: $generation,
        );
        $this->disable();
        $this->resume(self::LEADER, self::WITNESS);

        $current = null;
        if ($replace) {
            $current = $this->enable(freezeAttemptId: 'replacement-attempt');
            $this->stop(self::LEADER, self::WITNESS);
            $this->assertNotSame($generation, $current);
        }
        $effects = array_map(static fn (FakeProtectedModeExecutor $executor): array => $executor->calls, $this->executors);

        $this->assertEquals(
            [new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::FreezeMismatch)],
            $this->requestEnableWithReply($repeat),
        );
        foreach ([self::LEADER, self::WITNESS] as $node) {
            $this->assertSame($replace ? ProtectedModeRuntime::PHASE_ACTIVE : ProtectedModeRuntime::PHASE_INACTIVE, $this->row($node)->phase);
            $this->assertSame($current, $this->row($node)->freezeId);
            $this->assertSame($replace ? 'replacement-attempt' : null, $this->row($node)->freezeAttemptId);
            $this->assertSame($effects[$node], $this->executors[$node]->calls);
        }
    }

    /**
     * @param ProtectedModeEnableSignalData $data Enable as carried from the initiating worker
     * @param ?Closure(): void $onReady Inspects the runtime row at the ready handoff
     * @return list<PeerRequestOutcome> Outcomes sent on the original local reply
     */
    private function requestEnableWithReply(ProtectedModeEnableSignalData $data, ?Closure $onReady = null): array
    {
        $outcomes = [];
        $reply = new PeerRequestReply(static function (PeerRequestOutcome $outcome, ?Closure $mayAdmit) use (&$outcomes, $onReady): void {
            if ($mayAdmit !== null) {
                self::assertTrue($mayAdmit());
                $onReady?->__invoke();
            }
            $outcomes[] = $outcome;
        });
        $this->ask($this->initiator, static fn (ClusterProtectedMode $mode) =>
            $reply->handle(static function (PeerRequestReply $answer) use ($mode, $data): void {
                $answer->defer();
                $mode->requestEnable($data, reply: $answer);
            }));
        return $outcomes;
    }

    #[TestWith([DeliveryOutcome::Done])]
    #[TestWith([DeliveryOutcome::Refused])]
    #[TestWith([DeliveryOutcome::NotDelivered])]
    #[TestWith([DeliveryOutcome::Unknown])]
    #[TestWith([DeliveryOutcome::Expired])]
    public function testNumberedEnableOutcomes(DeliveryOutcome $expected): void
    {
        $held = $this->session(self::WITNESS, self::LEADER);
        $prior = $expected === DeliveryOutcome::Refused ? $this->enable(direct: true, freezeAttemptId: 'earlier-attempt') : null;
        $results = [];
        $this->requestThroughPeer($expected, function (PeerServer $server, int $term, Closure $answer, ?int $deadline) use ($held): void {
            $data = new ProtectedModeEnableSignalData(
                'restore', null, self::INITIATOR_HASH, self::AGENT, null, self::WITNESS,
                ProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW, 'new-attempt',
            );
            $server->sendEnable($held, $term, $data, $answer, $deadline);
        }, $results);

        if ($expected === DeliveryOutcome::Unknown) {
            $this->tickFreeze(self::WITNESS);
            $this->network->run();
            $this->votingPipe->hold(self::LEADER);
            $this->tickFreeze(self::LEADER);
            $this->network->run();
            self::assertTrue($this->picture(self::LEADER, self::WITNESS)->applied->barrierReady);
            $this->loseRequestSession($results);
        } else {
            $this->settle();
        }

        self::assertCount(1, $results);
        self::assertSame($expected, $results[0]->outcome);
        self::assertSame($expected === DeliveryOutcome::Refused ? DeliveryRefusalReason::FreezeConflict : null, $results[0]->reason);
        $generation = $this->row(self::LEADER)->freezeId;
        if ($expected === DeliveryOutcome::Done || $expected === DeliveryOutcome::Unknown) {
            self::assertNotNull($generation);
            self::assertSame('new-attempt', $this->row(self::LEADER)->freezeAttemptId);
        } else {
            self::assertSame($prior, $generation);
        }
        if ($expected === DeliveryOutcome::Done) {
            self::assertEquals(new PeerProtectedModeReadyDTO($generation), $results[0]->reply);
        } else {
            self::assertNull($results[0]->reply);
        }
    }

    #[TestWith([DeliveryOutcome::Done])]
    #[TestWith([DeliveryOutcome::Refused])]
    #[TestWith([DeliveryOutcome::NotDelivered])]
    #[TestWith([DeliveryOutcome::Unknown])]
    #[TestWith([DeliveryOutcome::Expired])]
    public function testNumberedDisableOutcomes(DeliveryOutcome $expected): void
    {
        $held = $this->session(self::WITNESS, self::LEADER);
        $observed = $this->enable(direct: true, freezeAttemptId: 'observed-attempt');
        $current = $observed;
        if ($expected === DeliveryOutcome::Refused) {
            $this->disable();
            $current = $this->enable(direct: true, freezeAttemptId: 'later-attempt');
        }
        if ($expected === DeliveryOutcome::Unknown) {
            $this->votingPipe->hold(self::LEADER);
        }

        $results = [];
        $this->requestThroughPeer($expected, static function (
            PeerServer $server, int $term, Closure $answer, ?int $deadline,
        ) use ($held, $observed): void {
            $data = new ProtectedModeDisableSignalData(self::AGENT, null, 'observed-attempt', $observed, 'attempt');
            $server->sendDisable($held, $term, $data, $answer, $deadline);
        }, $results);
        if ($expected === DeliveryOutcome::Unknown) {
            $this->loseRequestSession($results);
            $this->settle();
        } else {
            $this->settle();
        }

        self::assertEquals([new PeerRequestOutcome(
            $expected, $expected === DeliveryOutcome::Refused ? DeliveryRefusalReason::FreezeMismatch : null,
        )], $results);
        if ($expected === DeliveryOutcome::Done || $expected === DeliveryOutcome::Unknown) {
            self::assertNull($this->row(self::LEADER)->freezeId);
            if ($expected === DeliveryOutcome::Done) {
                self::assertTrue($this->picture(self::WITNESS, self::LEADER)->intent->allowsRelease($observed));
            }
        } else {
            self::assertSame($current, $this->row(self::LEADER)->freezeId);
        }
    }

    /**
     * @param DeliveryOutcome $expected Scenario determining route or deadline setup
     * @param Closure(PeerServer, int, Closure, ?int): void $send Request under test
     * @param list<PeerRequestOutcome> $results Completions delivered to the fixture sender
     */
    private function requestThroughPeer(DeliveryOutcome $expected, Closure $send, array &$results): void
    {
        $sender = $this->network->server(self::WITNESS);
        $term = $this->network->within(self::WITNESS, $sender->freezeTerm(...));
        self::assertNotNull($term);
        if ($expected === DeliveryOutcome::NotDelivered) {
            $this->votingPipe->cut();
            $this->network->run();
        }
        $deadline = $this->requestMs + 1;
        $this->network->within(self::WITNESS, static function () use ($send, $sender, $term, &$results, $deadline): void {
            $send($sender, $term, static function (PeerRequestOutcome $outcome) use (&$results): void {
                $results[] = $outcome;
            }, $deadline);
        });
        self::assertSame([], $results);
        if ($expected === DeliveryOutcome::Expired) {
            $this->requestMs = $deadline;
        }
        $this->network->run();
        $this->requestMs = $deadline;
    }

    /** @param list<PeerRequestOutcome> $results Completions still waiting on the original session */
    private function loseRequestSession(array $results): void
    {
        self::assertSame([], $results);
        $this->votingPipe->cut();
        $this->network->run();
        $this->network->outlast(self::WITNESS, self::LEADER);
        $this->network->run();
    }

    public function testTheLeaderCanRefuseAnEnableBeforePublishingAnyTarget(): void
    {
        $peer = $this->addParticipant(NodeRole::Slave);
        $pipe = $this->connect($peer);
        $relay = new FakeClusterInitiatorRelay();
        $this->network->within($peer, static fn () => Hilos::$cluster->registerProtectedModeInitiatorRelay($relay));
        $data = new ProtectedModeEnableSignalData('restore', null, null, self::AGENT, null, initiatorNodeId: null);
        $this->ask($peer, fn (ClusterProtectedMode $mode) => $mode->requestEnable($data));

        self::assertNull($this->picture($peer, self::LEADER)?->intent?->target);
        $frames = $pipe->deliveredFrames(self::LEADER);
        self::assertSame([DeliveryRefusalReason::FreezeConflict], $this->refusalReasons($frames));
        self::assertSame([
            ['agentType' => self::AGENT, 'agentIndex' => null, 'reason' => ProtectedModeRefusalCopy::ANOTHER_OPERATION],
        ], $relay->refusedCalls);
        $this->assertEffect($peer, 'notifyInitiatorReady', 0);
    }

    public function testTheNextEnableCanBeSentAfterTheRefusalReplaysOnTheSameSession(): void
    {
        $this->addParticipant(NodeRole::Master);
        $this->connect(self::FOLLOWER);
        $generation = $this->enable();
        $this->stop(self::LEADER, self::WITNESS, self::FOLLOWER);
        $this->assertEffect(self::WITNESS, 'notifyInitiatorReady', 1);
        $relay = new FakeClusterInitiatorRelay();
        $this->network->within(self::WITNESS, static fn () => Hilos::$cluster->registerProtectedModeInitiatorRelay($relay));
        $pipe = $this->votingPipe;
        $held = $this->session(self::WITNESS, self::LEADER);
        $pipe->hold(self::LEADER);
        $before = count($pipe->deliveredFrames(self::WITNESS));
        $first = new ProtectedModeEnableSignalData('manual_maintenance', null, null, HilosAgentType::HILOS_INDEX, null,
            self::WITNESS, ProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW);
        $this->ask(self::WITNESS, fn (ClusterProtectedMode $mode) => $mode->requestEnable($first));
        self::assertSame($generation, $this->enable());
        $requests = array_slice($pipe->deliveredFrames(self::WITNESS), $before);
        $types = array_map(ScriptedPeerTransport::frameType(...), $requests);
        self::assertCount(1, array_keys($types, PeerProtectedModeEnableDTO::MESSAGE_TYPE, true));
        $localRefusal = ['agentType' => self::AGENT, 'agentIndex' => null, 'reason' => ProtectedModeRefusalCopy::ANOTHER_OPERATION];
        self::assertSame([$localRefusal], $relay->refusedCalls);
        $this->assertEffect(self::WITNESS, 'notifyInitiatorReady', 1);

        $pipe->cut();
        $this->settle();
        $resumed = $this->connect(self::WITNESS);
        self::assertSame($held, $this->session(self::WITNESS, self::LEADER));
        self::assertSame([
            $localRefusal,
            ['agentType' => HilosAgentType::HILOS_INDEX, 'agentIndex' => null, 'reason' => ProtectedModeRefusalCopy::ANOTHER_OPERATION],
        ], $relay->refusedCalls);
        self::assertSame($generation, $this->enable());
        $types = array_map(ScriptedPeerTransport::frameType(...), $resumed->deliveredFrames(self::WITNESS));
        self::assertCount(1, array_keys($types, PeerProtectedModeEnableDTO::MESSAGE_TYPE, true));
        $this->assertEffect(self::WITNESS, 'notifyInitiatorReady', 2);
    }

    public function testDisableRefusesAnUnansweredDirectEnableOnItsLiveSession(): void
    {
        $held = $this->session(self::WITNESS, self::LEADER);
        $generation = $this->enable(direct: true, beforeClosure: true);
        $this->network->within(self::WITNESS, fn () =>
            $this->modes[self::WITNESS]->requestDisable(new ProtectedModeDisableSignalData(self::AGENT, null)));
        $this->network->run();
        $this->settle();
        self::assertSame($held, $this->session(self::WITNESS, self::LEADER));
        self::assertSame(ProtectedModeRuntime::PHASE_INACTIVE, $this->row(self::WITNESS)->phase);
        $frames = $this->votingPipe->deliveredFrames(self::LEADER);
        self::assertSame([DeliveryRefusalReason::FreezeCanceledByDisable], $this->refusalReasons($frames));
        self::assertSame([], $this->readyOutcomes($frames));

        self::assertNotSame($generation, $this->enable(direct: true));
        $this->assertEffect(self::WITNESS, 'notifyInitiatorReady', 1);
        $this->disable();
        $frames = $this->votingPipe->deliveredFrames(self::LEADER);
        self::assertSame([DeliveryRefusalReason::FreezeCanceledByDisable], $this->refusalReasons($frames));
    }

    public function testVerifyWaitsForLocalActiveAndRefreezeAllowsAnotherEnable(): void
    {
        $peer = $this->addParticipant(NodeRole::Slave);
        $this->initiator = $peer;
        $pipe = $this->connect($peer);
        $generation = $this->enable(beforeClosure: true);
        foreach ([self::LEADER, self::WITNESS, $peer] as $node) {
            $this->network->within($node, $this->modes[$node]->onRosterStopped(...));
            if ($node !== self::LEADER) {
                $this->tickFreeze($node);
            }
        }
        $this->network->run();
        $held = $this->session(self::LEADER, $peer);
        $pipe->hold($peer);
        $this->network->within(self::LEADER, static fn () => $held->rtSyncStream()->send(
            new RtSyncCreatedSignalData('test_collection', 'row', ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]),
            self::LEADER,
        ));
        $this->tickFreeze(self::LEADER);
        $this->network->run();
        $closed = new ReflectionProperty(ClusterProtectedMode::class, 'leaderIntent')->getValue($this->modes[self::LEADER]);
        self::assertSame(ProtectedModeRuntime::PHASE_ACTIVE, $closed->target->phase);
        self::assertFalse($this->network->server(self::LEADER)->hasPositionedFreezeIntent($held, $closed));

        $verify = new ProtectedModeVerifySignalData(self::AGENT, null, $generation);
        $early = $this->network->within($peer, fn () => $this->modes[$peer]->acceptWindowContribution($verify));
        self::assertSame(DeliveryOutcome::Refused, $early);
        $pipe->release($peer);
        $this->settle();
        self::assertSame($held, $this->session(self::LEADER, $peer));
        $this->assertEffect($peer, 'notifyInitiatorReady', 1);

        $this->ask($peer, fn (ClusterProtectedMode $mode) => $mode->requestVerify($verify));
        self::assertSame(ProtectedModeRuntime::PHASE_VERIFYING, $this->row(self::LEADER)->phase);
        $this->resume(self::LEADER, self::WITNESS, $peer);
        $refreeze = new ProtectedModeRefreezeSignalData(self::AGENT, null, $generation);
        $this->ask($peer, fn (ClusterProtectedMode $mode) => $mode->requestRefreeze($refreeze));
        $this->stop(self::LEADER, self::WITNESS, $peer);
        self::assertNotSame($generation, $this->enable());
        self::assertSame($held, $this->session(self::LEADER, $peer));
        $this->assertEffect($peer, 'notifyInitiatorReady', 2);
        self::assertCount(2, $this->readyOutcomes($pipe->deliveredFrames(self::LEADER)));
    }

    public function testVerifyRefusesTheLiveEnableStillWaitingForItsPhotograph(): void
    {
        $generation = $this->enable(freezeAttemptId: 'original-attempt');
        $this->stop(self::LEADER, self::WITNESS);
        $server = $this->network->server(self::LEADER);
        $held = $this->session(self::LEADER, self::WITNESS);
        $topic = new ReflectionProperty(PeerServer::class, 'freezeTopic')->getValue($server);
        $intent = new ReflectionProperty(ClusterProtectedMode::class, 'leaderIntent');
        $loop = new EventLoop();
        $before = count($this->votingPipe->deliveredFrames(self::LEADER));
        $members = array_map(static fn (int $number): string => hash('sha256', "named-{$number}"), range(1, 96));
        try {
            $this->heldFreezeNode = self::LEADER;
            $this->ask(self::WITNESS, static fn (ClusterProtectedMode $mode) => $mode->requestCircle(
                new ProtectedModeCircleSignalData(self::AGENT, null, count($members), $members, $generation),
            ));
            self::assertSame($members, $this->picture(self::LEADER, self::WITNESS)?->windowInput?->initiator?->circle?->sessionTokenHashes);
            $topic->bindDeliveryLoop($loop);
            $this->heldFreezeNode = null;
            $this->settle();

            $this->issueEnable(direct: false, freezeAttemptId: 'original-attempt');
            $this->settle();

            $standing = $intent->getValue($this->modes[self::LEADER]);
            self::assertNotNull($standing->target->window?->circle);
            self::assertSame($members, $standing->target->window->circle->sessionTokenHashes);
            self::assertFalse($server->hasPositionedFreezeIntent($held, $standing));
            self::assertSame([], $this->readyOutcomes(array_slice($this->votingPipe->deliveredFrames(self::LEADER), $before)));

            $this->ask(self::WITNESS, static fn (ClusterProtectedMode $mode) =>
                $mode->requestVerify(new ProtectedModeVerifySignalData(self::AGENT, null, $generation)));
            $intake = new ReflectionMethod(FreezeTopic::class, 'advanceIncoming');
            $incoming = new ReflectionProperty(FreezeTopic::class, 'incoming');
            $work = new ReflectionProperty(FreezeTopic::class, 'deliveryWork')->getValue($topic);
            // Accept the verify input while the publisher still owes the photograph's final position.
            for ($turn = 0; $turn < ScriptedPeerNetwork::MAX_ROUNDS
                && $this->row(self::LEADER)->phase === ProtectedModeRuntime::PHASE_ACTIVE; ++$turn) {
                $this->network->within(self::LEADER, static function () use ($topic, $intake, $incoming, $loop, $work): void {
                    $work->cancel();
                    $loop->tick();
                    $budget = new RtWorkBudget();
                    while (!$incoming->getValue($topic)->isEmpty() && $budget->hasExactStep()) {
                        $spent = $budget->usedSteps();
                        $intake->invoke($topic, $budget);
                        if ($spent === $budget->usedSteps()) {
                            break;
                        }
                    }
                });
                $this->settle();
            }
            self::assertSame(ProtectedModeRuntime::PHASE_VERIFYING, $this->row(self::LEADER)->phase);
            $work->markReady();
            $this->drainFreezeBudget(self::LEADER, $topic, $loop);
            $this->settle();
            $frames = array_slice($this->votingPipe->deliveredFrames(self::LEADER), $before);
            self::assertSame($held, $this->session(self::LEADER, self::WITNESS));
            self::assertSame([DeliveryRefusalReason::FreezeCanceledByVerify], $this->refusalReasons($frames));
            self::assertSame([], $this->readyOutcomes($frames));
        } finally {
            $this->heldFreezeNode = null;
            $topic->bindDeliveryLoop(null);
            $loop->close();
        }
    }

    #[TestWith(['ended'], 'positioned session ends before the first visit')]
    #[TestWith(['release'], 'leader releases before the first visit')]
    #[TestWith(['new version'], 'new version still waits behind an RT write')]
    public function testLatePeerOwesCatchUpOnceTheIntentHasAPosition(string $change): void
    {
        $generation = $this->enable(direct: true);
        $peer = $this->addParticipant(NodeRole::Slave);
        $pipe = $this->network->link($peer, self::LEADER);
        $this->network->run();
        $server = $this->network->server(self::LEADER);
        $held = $this->session(self::LEADER, $peer);
        $intentProperty = new ReflectionProperty(ClusterProtectedMode::class, 'leaderIntent');
        $leader = $this->modes[self::LEADER];
        $intent = $intentProperty->getValue($leader);
        self::assertTrue($server->hasPositionedFreezeIntent($held, $intent));
        self::assertNotContains($peer, $intent->target->barrierNodeIds);
        self::assertNull($server->freezePicture($held)?->applied);

        if ($change === 'ended') {
            $pipe->cut();
            $this->network->run();
            $this->network->outlast(self::LEADER, $peer);
            self::assertSame(PeerSessionEndReason::Silence, $held->session->endReason());
        } elseif ($change === 'release') {
            $this->network->within(self::WITNESS, fn () =>
                $this->modes[self::WITNESS]->requestDisable(new ProtectedModeDisableSignalData(self::AGENT, null)));
            $this->network->run();
            self::assertNull($intentProperty->getValue($leader)->target);
        } else {
            $pipe->hold($peer);
            $this->network->within(self::LEADER, static fn () => $held->rtSyncStream()->send(
                new RtSyncCreatedSignalData('test_collection', 'row', ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]),
                self::LEADER,
            ));
            $pass = new ProtectedModePassSignalData(self::AGENT, null, self::PASS_HASH, $generation);
            $this->network->within(self::WITNESS, fn () => $this->modes[self::WITNESS]->requestPass($pass));
            $this->network->run();
            $this->tickFreeze(self::LEADER);
            $this->network->run();
            $latest = $intentProperty->getValue($leader);
            self::assertNotSame($intent, $latest);
            self::assertSame($generation, $latest->target->descriptor->freezeId);
            self::assertFalse($server->hasPositionedFreezeIntent($held, $latest));
        }

        $this->tickFreeze(self::LEADER);
        $requests = $this->catchUpRequests($leader);
        self::assertSame([$generation], array_keys($requests[$peer] ?? []));
        self::assertSame($change === 'release' ? ProtectedModeRuntime::PHASE_INACTIVE : ProtectedModeRuntime::PHASE_VERIFYING,
            $requests[$peer][$generation]['phase']);
    }

    #[TestWith([false], 'applied on the existing decision')]
    #[TestWith([true], 'applied and a replaced decision')]
    public function testAcceptedAppliedCannotMoveCatchUpAheadOfTheNextNativeOwner(bool $replaceTarget): void
    {
        $this->initiator = self::LEADER;
        $peer = $this->addParticipant(NodeRole::Slave);
        $pipe = $this->connect($peer);
        $pipe->hold($peer);
        for ($round = 0; $round < 41; ++$round) {
            $last = $this->enable(direct: true, beforeClosure: true);
            $this->disable();
        }

        $leader = $this->modes[self::LEADER];
        $warned = fn (): int => count(array_filter(
            $this->catchUpRequests($leader)[$peer],
            static fn (array $request): bool => $request['alerted'],
        ));
        self::assertCount(41, $this->catchUpRequests($leader)[$peer]);
        $server = $this->network->server(self::LEADER);
        $loop = new EventLoop();
        $this->network->within(self::LEADER, fn () => $server->attachEventLoop($loop));
        try {
            // The witness's own terminal fact is delivered in the first native prefix.
            $fact = new FreezeApplied($last, ProtectedModeRuntime::PHASE_INACTIVE, false);
            $this->network->within(self::WITNESS, function () use ($fact): void {
                $this->network->server(self::WITNESS)->publishFreezeApplied($fact);
                $this->session(self::WITNESS, self::LEADER)->writer()->write();
            });
            $arrived = false;
            $loop->createReadyWork(function () use ($fact, $replaceTarget, &$arrived): void {
                $held = $this->session(self::LEADER, self::WITNESS);
                $held->writer()->read();
                self::assertEquals($fact, $this->network->server(self::LEADER)->freezePicture($held)?->applied);
                $arrived = true;
                if ($replaceTarget) {
                    $this->issueEnable(direct: true);
                }
            })->markReady();
            for ($owner = 1; $owner < 64; ++$owner) {
                $loop->createReadyWork(static function (): void {})->markReady();
            }
            $seen = null;
            $loop->createReadyWork(function () use (&$seen, $warned): void {
                $seen = $warned();
            })->markReady();

            $this->network->within(self::LEADER, $server->onTick(...));
            $firstPortion = $warned();
            self::assertGreaterThan(0, $firstPortion);
            self::assertLessThan(41, $firstPortion);

            $this->network->within(self::LEADER, function () use ($loop, $server): void {
                $loop->tick();
                $server->onTick();
            });
            self::assertTrue($arrived);
            self::assertNull($seen);
            self::assertSame($firstPortion, $warned());

            $this->network->within(self::LEADER, function () use ($loop, $server): void {
                $loop->tick();
                $server->onTick();
            });
            self::assertSame($firstPortion, $seen);
            // A replacement may make the held scan revisit its whole cohort with a smaller shared allowance.
            for ($turn = 0; $turn < 41 && $warned() < 41; ++$turn) {
                $this->network->within(self::LEADER, function () use ($loop, $server): void {
                    $loop->tick();
                    $server->onTick();
                });
            }
            self::assertSame(41, $warned());
        } finally {
            $this->network->within(self::LEADER, $server->detachEventLoop(...));
            $loop->close();
        }
    }

    public function testAcceptedTerminalsRemoveTheGapBetweenPositionedGenerations(): void
    {
        $this->initiator = self::LEADER;
        $peer = $this->addParticipant(NodeRole::Slave);
        $pipe = $this->connect($peer);
        $pipe->hold($peer);
        $server = $this->network->server(self::LEADER);
        $held = $this->session(self::LEADER, $peer);
        $leader = $this->modes[self::LEADER];
        $intentProperty = new ReflectionProperty(ClusterProtectedMode::class, 'leaderIntent');
        $survivors = [];
        for ($round = 0; $round < 72; ++$round) {
            $this->issueEnable(direct: true);
            $this->network->run();
            $intent = $intentProperty->getValue($leader);
            self::assertTrue($server->hasPositionedFreezeIntent($held, $intent));
            if ($round === 0 || $round === 71) {
                $survivors[] = $intent->target->descriptor->freezeId;
            } else {
                $this->tickFreeze($peer);
                $this->network->run();
            }
            $this->network->within(self::LEADER, fn () =>
                $leader->requestDisable(new ProtectedModeDisableSignalData(self::AGENT, null)));
            $this->network->run();
            $this->tickFreeze($peer);
            $this->network->run();
        }

        $peers = new ReflectionProperty(ClusterProtectedMode::class, 'catchUpPeers')->getValue($leader);
        $observed = $peers->peer($peer);
        $index = new ReflectionProperty($observed, 'byPosition')->getValue($observed);
        $root = new ReflectionProperty($index, 'root');
        self::assertGreaterThan(2, $root->getValue($index)->height);
        $pipe->release($peer);
        $this->network->run();
        self::assertSame($held, $this->session(self::LEADER, $peer));
        self::assertSame(2, $root->getValue($index)->height);
        self::assertSame($survivors[0], $root->getValue($index)->left->value->id);
        self::assertSame($survivors[1], $root->getValue($index)->right->value->id);
        $released = $intentProperty->getValue($leader);
        foreach ($survivors as $generation) {
            self::assertTrue($released->allowsRelease($generation));
        }
        // The voting peer has its own positions ahead of the slave in the observation order.
        $this->tickFreeze(self::LEADER);
        $this->tickFreeze(self::LEADER);
        self::assertSame($survivors, array_keys($this->catchUpRequests($leader)[$peer] ?? []));

        foreach (array_reverse($survivors) as $generation) {
            $this->network->within($peer, fn () => $this->network->server($peer)->publishFreezeApplied(
                new FreezeApplied($generation, ProtectedModeRuntime::PHASE_INACTIVE, false),
            ));
            $this->network->run();
            self::assertNull($observed->generation($generation));
        }
        self::assertNull($root->getValue($index));
        $this->tickFreeze(self::LEADER);
        self::assertArrayNotHasKey($peer, $this->catchUpRequests($leader));
    }

    public function testNativeClosePublishesTwoOrderedVersionsInBoundedRecipientPortions(): void
    {
        $pipes = [self::WITNESS => $this->votingPipe];
        for ($index = 1; $index <= 34; ++$index) {
            $nodeId = "slave-{$index}";
            $this->addNode($nodeId, NodeRole::Slave);
            $pipes[$nodeId] = $this->network->link($nodeId, self::LEADER);
        }
        $this->settle();
        $generation = $this->enable();
        $this->network->within(self::LEADER, $this->modes[self::LEADER]->onRosterStopped(...));
        $this->network->within(self::LEADER, fn () => $this->modes[self::LEADER]->tickSlaveSync($this->now));
        foreach (array_keys($pipes) as $nodeId) {
            $this->network->within($nodeId, $this->modes[$nodeId]->onRosterStopped(...));
            $this->tickFreeze($nodeId);
        }
        $this->network->run();
        $server = $this->network->server(self::LEADER);
        $topic = new ReflectionProperty(PeerServer::class, 'freezeTopic')->getValue($server);
        $before = $topic->publisher->snapshot()->version;
        $loop = new EventLoop();
        $this->network->within(self::LEADER, fn () => $server->attachEventLoop($loop));
        try {
            $tick = function () use ($loop, $server): void {
                $this->network->within(self::LEADER, function () use ($loop, $server): void {
                    $loop->tick();
                    $server->onTick();
                });
            };
            for ($round = 0; $round < 12 && $topic->publisher->snapshot()->version === $before; ++$round) {
                $tick();
            }
            $closed = $topic->publisher->snapshot();
            self::assertSame($before + 2, $closed->version);
            self::assertTrue($closed->picture->intent->target->barrierClosed);
            self::assertEquals(new FreezeApplied($generation, ProtectedModeRuntime::PHASE_ACTIVE, true), $closed->picture->applied);

            foreach (array_keys($pipes) as $nodeId) {
                self::assertFalse($server->hasPositionedFreezeIntent($this->session(self::LEADER, $nodeId), $closed->picture->intent));
            }

            $this->addNode(self::SLAVE, NodeRole::Slave);
            $late = $this->network->link(self::SLAVE, self::LEADER);
            $this->network->run();
            for ($round = 0; $round < 256 && $this->picture(self::SLAVE, self::LEADER) === null; ++$round) {
                $tick();
                $this->network->run();
            }
            self::assertSame($closed->version, $this->assertFreshBootstrap($late, self::LEADER)->version);

            $closedVersions = function (ScriptedPeerPipe $pipe) use ($before): array {
                $versions = [];
                foreach ($this->numberedFrames($pipe->deliveredFrames(self::LEADER)) as [$position, $frame]) {
                    if ($frame instanceof PeerTopicChangeDTO && $frame->topic === PeerTopicName::Freeze && $frame->version > $before) {
                        $versions[$position] = $frame->version;
                    }
                }
                return $versions;
            };
            $countSent = static fn (): int => array_sum(array_map(
                static fn (ScriptedPeerPipe $pipe): int => count($closedVersions($pipe)), $pipes,
            ));
            $sent = $countSent();
            $workBudget = new ReflectionProperty(FreezeTopic::class, 'workBudget')->getValue($topic);
            for ($dispatch = 0; $dispatch < 512 && $sent < 2 * count($pipes); ++$dispatch) {
                $tick();
                $this->network->run();
                $total = $countSent();
                $budget = $workBudget->peer($loop);
                self::assertGreaterThan(0, $budget->usedSteps());
                self::assertLessThanOrEqual(32, $budget->usedSteps() + $topic->syncBudget()->usedSteps());
                self::assertLessThanOrEqual(32768, $budget->usedBytes() + $topic->syncBudget()->usedBytes());
                self::assertLessThanOrEqual(32, $total - $sent);
                $sent = $total;
            }
            self::assertSame(2 * count($pipes), $sent);
            foreach ($pipes as $pipe) {
                self::assertSame([$before + 1, $before + 2], array_values($closedVersions($pipe)));
            }
            self::assertSame([], $closedVersions($late));
        } finally {
            $this->network->within(self::LEADER, $server->detachEventLoop(...));
            $loop->close();
        }
    }

    #[TestWith(['verify', NodeRole::Master, true, false], 'verify source replay')]
    #[TestWith(['progress', NodeRole::Slave, true, true], 'progress source fresh snapshot')]
    #[TestWith(['pass', NodeRole::Slave, false, false], 'pass target replay')]
    #[TestWith(['admit', NodeRole::Master, true, true], 'admission source fresh snapshot')]
    #[TestWith(['circle', NodeRole::Master, false, true], 'circle target fresh snapshot')]
    #[TestWith(['refreeze', NodeRole::Slave, false, false], 'refreeze target replay')]
    public function testLostWindowFactConverges(string $fact, NodeRole $role, bool $source, bool $fresh): void
    {
        $peer = $this->addParticipant($role);
        $this->initiator = $source && $fact !== 'admit' ? $peer : self::WITNESS;
        $pipe = $this->connect($peer);
        $held = $this->session(self::LEADER, $peer);
        $full = $fact === 'verify' || $fact === 'refreeze';
        $generation = $this->enable(direct: !$full);
        if ($full) {
            $this->stop(self::LEADER, self::WITNESS, $peer);
        }
        if ($fact === 'refreeze') {
            $verify = new ProtectedModeVerifySignalData(self::AGENT, null, $generation);
            $this->ask($this->initiator, fn (ClusterProtectedMode $mode) => $mode->requestVerify($verify));
            $this->resume(self::LEADER, self::WITNESS, $peer);
        }
        if ($fact === 'admit') {
            $pass = new ProtectedModePassSignalData(self::AGENT, null, self::PASS_HASH, $generation);
            $this->ask($this->initiator, fn (ClusterProtectedMode $mode) => $mode->requestPass($pass));
            self::assertSame([self::PASS_HASH], $this->row($peer)->passHashes);
        }

        $sender = $source ? $peer : self::LEADER;
        $pipe->hold($sender);
        $before = count($pipe->deliveredFrames($sender));
        $origin = $fact === 'admit' ? $peer : $this->initiator;
        $epoch = $this->row($origin)->progressEpoch;
        $this->ask($origin, function (ClusterProtectedMode $mode) use ($fact, $generation, $epoch): void {
            $outcome = match ($fact) {
                'verify' => $mode->acceptWindowContribution(new ProtectedModeVerifySignalData(self::AGENT, null, $generation)),
                'refreeze' => $mode->acceptWindowContribution(new ProtectedModeRefreezeSignalData(self::AGENT, null, $generation)),
                'pass' => $mode->acceptWindowContribution(new ProtectedModePassSignalData(self::AGENT, null, self::PASS_HASH, $generation)),
                'circle' => $mode->acceptWindowContribution(new ProtectedModeCircleSignalData(self::AGENT, null, 0, [], $generation)),
                'progress' => $mode->acceptWindowContribution(new ProtectedModeProgressSignalData(self::AGENT, null, $generation, $epoch)),
                'admit' => $mode->recordWindowAdmission($generation, self::PASS_HASH, self::ADMITTED_HASH),
            };
            self::assertSame(DeliveryOutcome::Done, $outcome);
        });
        self::assertCount($before, $pipe->deliveredFrames($sender));
        $pipe->cut();
        $this->settle();
        if ($fresh) {
            $this->expire($peer);
        }
        $this->connect($peer);
        $current = $this->session(self::LEADER, $peer);
        if ($fresh) {
            self::assertNotSame($held, $current);
        } else {
            self::assertSame($held, $current);
        }
        $target = $this->picture($peer, self::LEADER)->intent->target;
        $leader = $this->row(self::LEADER);
        $follower = $this->row($peer);
        self::assertSame($leader->freezeId, $follower->freezeId);
        self::assertSame($leader->phase, $follower->phase);
        switch ($fact) {
            case 'verify':
                self::assertSame(ProtectedModeRuntime::PHASE_VERIFYING, $target->phase);
                $this->resume(self::LEADER, self::WITNESS, $peer);
                $this->assertEffect($peer, 'finishVerifying', 1);
                break;
            case 'refreeze':
                self::assertNotSame($generation, $target->descriptor->freezeId);
                self::assertTrue($this->picture($peer, self::LEADER)->intent->allowsRelease($generation));
                self::assertNull($target->window);
                break;
            case 'pass':
                self::assertSame([self::PASS_HASH], $follower->passHashes);
                self::assertSame($leader->passHashes, $follower->passHashes);
                $this->assertEffect($peer, 'announcePassIssued', 1);
                break;
            case 'admit':
                self::assertSame([self::ADMITTED_HASH], $leader->admittedSessionTokenHashes);
                self::assertSame($leader->admittedSessionTokenHashes, $follower->admittedSessionTokenHashes);
                break;
            case 'circle':
                self::assertSame(0, $target->window->circle->namedCount);
                self::assertSame([], $target->window->circle->sessionTokenHashes);
                $this->assertEffect($peer, 'finishVerifying', 1);
                break;
            case 'progress':
                self::assertNotNull($epoch);
                self::assertSame(1, $target->progressSeen[0]->seq);
                self::assertSame($peer, $target->progressSeen[0]->nodeId);
                self::assertNotSame($epoch, $target->progressEpoch);
                $second = new ProtectedModeProgressSignalData(self::AGENT, null, $generation, $follower->progressEpoch);
                $this->ask($origin, fn (ClusterProtectedMode $mode) => $mode->requestProgress($second));
                self::assertSame(2, $this->picture($peer, self::LEADER)->intent->target->progressSeen[0]->seq);
                break;
        }
    }

    public function testPublishedCircleRetiresInTheSameBudgetAsFreezeDeliveries(): void
    {
        $generation = $this->enable(direct: true);
        $hashes = array_map(static fn (int $number): string => hash('sha256', "verifier-{$number}"), range(1, 70));
        $photo = new ProtectedModeCircleSignalData(self::AGENT, null, count($hashes), $hashes, $generation);
        $this->ask($this->initiator, fn (ClusterProtectedMode $mode) => $mode->requestCircle($photo));

        $server = $this->network->server(self::WITNESS);
        $topic = new ReflectionProperty(PeerServer::class, 'freezeTopic')->getValue($server);
        $loop = new EventLoop();
        $topic->bindDeliveryLoop($loop);
        try {
            $this->disable();
            $this->network->within(self::WITNESS, $loop->tick(...));
            self::assertTrue($topic->hasDelivery());
            for ($turn = 0; $turn < 20 && $topic->hasDelivery(); ++$turn) {
                $this->network->within(self::WITNESS, $loop->tick(...));
                $this->settle();
            }
            self::assertFalse($topic->hasDelivery());
            self::assertNull($server->localFreezeWindowInput());
            self::assertTrue($this->picture(self::WITNESS, self::LEADER)->intent->allowsRelease($generation));
        } finally {
            $topic->bindDeliveryLoop(null);
            $loop->close();
        }
    }

    #[TestWith([false, false, false], 'direct cut before visiting')]
    #[TestWith([true, false, false], 'direct cut after visiting')]
    #[TestWith([false, false, false, true], 'direct resume before visiting')]
    #[TestWith([true, false, false, true], 'direct resume after visiting')]
    #[TestWith([false, true, false], 'exact session ends before visiting')]
    #[TestWith([false, false, true], 'full entry adds a session-ready slave')]
    public function testTheInitialBarrierKeepsTheWorkingRoutesAtEntry(
        bool $visited, bool $ended, bool $full, bool $resumeDuringWalk = false,
    ): void {
        $this->initiator = self::LEADER;
        $this->addParticipant(NodeRole::Slave);
        $selected = $this->connect(self::SLAVE);
        $old = $this->session(self::LEADER, self::SLAVE);
        $returning = 'returning-slave';
        $this->addNode($returning, NodeRole::Slave);
        $offline = $this->connect($returning);
        $held = $this->session(self::LEADER, $returning);
        $offline->cut();
        $this->network->run();
        self::assertNull($this->network->server(self::LEADER)->workingFreezeSession($returning));

        $loop = new EventLoop();
        $leader = $this->modes[self::LEADER];
        $leader->attachSlaveSyncEventLoop($loop);
        try {
            $drive = function (int $steps) use ($leader, $loop): int {
                $loop->tick();
                $budget = new RtWorkBudget($steps, FreezeDispatchBudget::BYTES);
                $this->network->within(self::LEADER, fn () => $leader->dispatchSlaveSyncReady($this->now, $budget));
                self::assertLessThanOrEqual($steps, $budget->usedSteps());
                self::assertLessThanOrEqual(FreezeDispatchBudget::BYTES, $budget->usedBytes());
                return $budget->usedSteps();
            };
            $this->issueEnable(direct: !$full);
            self::assertSame($visited ? 3 : 1, $drive($visited ? 3 : 1));
            self::assertNull($this->row(self::LEADER)->freezeId);
            $selected->cut();
            $this->network->run();
            if ($ended) {
                $this->network->outlast(self::LEADER, self::SLAVE);
                $this->network->outlast(self::SLAVE, self::LEADER);
                self::assertSame(PeerSessionEndReason::Silence, $old->session->endReason());
            }
            if ($resumeDuringWalk) {
                $this->network->link(self::SLAVE, self::LEADER);
                $this->network->run();
                self::assertSame($old, $this->network->server(self::LEADER)->workingFreezeSession(self::SLAVE));
            } else {
                self::assertNull($this->network->server(self::LEADER)->workingFreezeSession(self::SLAVE));
            }
            $this->network->link($returning, self::LEADER);
            $this->network->run();
            self::assertSame($held, $this->network->server(self::LEADER)->workingFreezeSession($returning));
            if ($full) {
                $this->addNode('late-slave', NodeRole::Slave);
                $this->network->link('late-slave', self::LEADER);
                $this->network->run();
            }
            for ($turn = 0; $turn < 24 && $this->row(self::LEADER)->freezeId === null; ++$turn) {
                $drive(3);
            }
            self::assertNotNull($this->row(self::LEADER)->freezeId);
        } finally {
            $leader->detachSlaveSyncEventLoop();
            $loop->close();
        }
        $this->settle();
        $target = $this->picture(self::WITNESS, self::LEADER)->intent->target;
        self::assertSame($full
            ? [self::WITNESS, self::SLAVE, self::LEADER, $returning, 'late-slave']
            : [self::WITNESS, self::SLAVE], $target->barrierNodeIds);
        self::assertSame($resumeDuringWalk, $target->barrierClosed);
        if ($resumeDuringWalk) {
            $this->assertEffect(self::LEADER, 'notifyInitiatorReady', 1);
            return;
        }
        $this->assertEffect(self::LEADER, 'notifyInitiatorReady', 0);

        $this->connect(self::SLAVE);
        $fresh = $this->session(self::LEADER, self::SLAVE);
        if ($ended) {
            self::assertNotSame($old, $fresh);
        } else {
            self::assertSame($old, $fresh);
        }
        if ($full) {
            $this->stop(self::SLAVE, self::WITNESS, $returning, 'late-slave');
            $this->assertEffect(self::LEADER, 'notifyInitiatorReady', 0);
            $this->stop(self::LEADER);
        }
        self::assertTrue($this->picture(self::WITNESS, self::LEADER)->intent->target->barrierClosed);
        $this->assertEffect(self::LEADER, 'notifyInitiatorReady', 1);
    }

    /** A local stop whose applied frame was lost remains earned on a replacement writer. */
    public function testStoppedMasterReplaysItsAppliedFactAndTheBarrierWaitsForANewSlave(): void
    {
        $peer = $this->addParticipant(NodeRole::Master);
        $pipe = $this->connect($peer);
        $held = $this->session(self::LEADER, $peer);
        $generation = $this->enable();
        $this->stop(self::LEADER, self::WITNESS);
        $pipe->hold($peer);
        $this->stop($peer);
        $lost = $this->cutBefore($pipe, $peer, self::appliedFrame($generation, ProtectedModeRuntime::PHASE_ACTIVATING, true));
        self::assertSame([$peer], $this->modes[self::LEADER]->pendingNodeIds());
        self::assertNull($this->picture(self::LEADER, $peer)?->applied);

        $this->addNode(self::SLAVE, NodeRole::Slave);
        $fresh = $this->connect(self::SLAVE);
        $this->assertFreshBootstrap($fresh, self::LEADER);
        self::assertSame([$peer, self::SLAVE], $this->modes[self::LEADER]->pendingNodeIds());
        self::assertSame($generation, $this->row(self::SLAVE)->freezeId);

        $resumed = $this->connect($peer);
        $this->assertReplay($held, $peer, $resumed, $peer, $lost);
        self::assertSame([self::SLAVE], $this->modes[self::LEADER]->pendingNodeIds());
        $this->assertEffect(self::WITNESS, 'notifyInitiatorReady', 0);
        $this->stop(self::SLAVE);
        $this->assertApplied($peer, $generation, ProtectedModeRuntime::PHASE_ACTIVE, true);
        $this->assertEffect($peer, 'enterActivating', 1);
        $this->assertEffect(self::WITNESS, 'notifyInitiatorReady', 1);
    }

    /** A successor's old open picture can omit a slave even when every member it names has stopped. */
    public function testElectionAfterSessionEndCannotCloseTheOpenFullRosterFromAnEarlierVersion(): void
    {
        $this->addParticipant(NodeRole::Master);
        $this->connect(self::FOLLOWER);
        $this->network->link(self::FOLLOWER, self::WITNESS);
        $this->settle();
        $generation = $this->enable();
        $previous = $this->picture(self::WITNESS, self::LEADER)->intent;
        self::assertEqualsCanonicalizing([self::LEADER, self::WITNESS, self::FOLLOWER], $previous->target->barrierNodeIds);
        self::assertFalse($previous->target->barrierClosed);

        $this->stop(self::LEADER, self::FOLLOWER);
        $pipe = $this->votingPipe;
        $pipe->hold(self::WITNESS);
        $this->stop(self::WITNESS);
        $applied = new FreezeApplied($generation, ProtectedModeRuntime::PHASE_ACTIVATING, true);
        self::assertEquals($applied, $this->picture(self::FOLLOWER, self::WITNESS)->applied);
        $pipe->hold(self::LEADER);
        $this->addParticipant(NodeRole::Slave);
        $this->connect(self::SLAVE);
        $lost = $this->cutBefore($pipe, self::LEADER, self::intentFrame(ProtectedModeRuntime::PHASE_ACTIVATING, false), 1);
        self::assertSame(PeerTopicName::Membership, $lost[0][1]->topic);
        self::assertContains(self::SLAVE, $lost[1][1]->change->value->target->barrierNodeIds);
        self::assertEquals($previous, $this->picture(self::WITNESS, self::LEADER)->intent);

        ob_start();
        try {
            $this->expire(self::WITNESS);
            $this->network->within(self::WITNESS, function (): void {
                $this->masters[self::WITNESS]->triggerDesignatedElection();
                $this->masters[self::WITNESS]->tick(++$this->now);
            });
            $this->settle();
            self::assertTrue($this->masters[self::WITNESS]->amLeader());
            $this->network->link(self::WITNESS, self::LEADER);
            $this->settle();
        } finally {
            $diagnostic = ob_get_clean();
        }
        foreach ([self::LEADER, self::FOLLOWER] as $node) {
            self::assertEquals($applied, $this->picture(self::WITNESS, $node)->applied);
        }
        self::assertEquals($applied, $this->picture(self::FOLLOWER, self::WITNESS)->applied);
        self::assertNull($this->network->server(self::WITNESS)->freezeSession(self::SLAVE));
        self::assertNull($this->picture(self::FOLLOWER, self::WITNESS)->intent?->target);
        self::assertSame($generation, $this->row(self::WITNESS)->freezeId);
        self::assertSame(ProtectedModeRuntime::PHASE_ACTIVATING, $this->row(self::WITNESS)->phase);
        self::assertTrue($this->row(self::WITNESS)->locksOut(null, self::INITIATOR_HASH));
        self::assertStringContainsString('cannot prove the full barrier roster', $diagnostic);
        $this->assertEffect(self::WITNESS, 'enterActivating', 1);
        $this->assertEffect(self::WITNESS, 'notifyInitiatorReady', 0);
    }

    /** Explicit disable retires both rounds even while the successor is still catching up to the first. */
    public function testTheSuccessorReleasesTheNewFullGenerationStillHeldByAnotherNode(): void
    {
        $this->initiator = self::LEADER;
        $this->addParticipant(NodeRole::Master);
        $this->connect(self::FOLLOWER);
        $this->network->link(self::FOLLOWER, self::WITNESS);
        $this->settle();
        $old = $this->enable();
        $this->stop(self::LEADER, self::WITNESS, self::FOLLOWER);
        $this->executors[self::WITNESS]->delayDatabase = true;
        $this->ask($this->initiator, fn (ClusterProtectedMode $mode) =>
            $mode->requestVerify(new ProtectedModeVerifySignalData(self::AGENT, null, $this->row($this->initiator)->freezeId)));
        $this->resume(self::LEADER, self::FOLLOWER);
        $this->ask($this->initiator, fn (ClusterProtectedMode $mode) =>
            $mode->requestRefreeze(new ProtectedModeRefreezeSignalData(self::AGENT, null, $this->row($this->initiator)->freezeId)));
        $next = $this->picture(self::WITNESS, self::LEADER)->intent;
        $new = $next->target->descriptor->freezeId;
        self::assertNotSame($old, $new);
        self::assertTrue($next->allowsRelease($old));
        self::assertFalse($next->target->barrierClosed);
        self::assertSame($old, $this->row(self::WITNESS)->freezeId);
        self::assertSame($new, $this->row(self::FOLLOWER)->freezeId);
        $this->stop(self::FOLLOWER);

        $this->votingPipe->cut();
        $this->settle();
        $this->expire(self::WITNESS);
        $this->network->within(self::WITNESS, function (): void {
            $this->masters[self::WITNESS]->triggerDesignatedElection();
            $this->masters[self::WITNESS]->tick(++$this->now);
        });
        $this->settle();
        self::assertTrue($this->masters[self::WITNESS]->amLeader());
        $this->network->within(self::WITNESS, fn () => $this->masters[self::WITNESS]->tick(++$this->now));
        $this->settle();
        self::assertSame(self::WITNESS, $this->masters[self::FOLLOWER]->leaderId());
        $held = $this->picture(self::FOLLOWER, self::WITNESS)->intent;
        self::assertNull($held->target);
        self::assertFalse($held->allowsRelease($old));
        self::assertFalse($held->allowsRelease($new));
        self::assertSame($new, $this->row(self::FOLLOWER)->freezeId);

        $this->initiator = self::WITNESS;
        $this->disable();
        $lift = $this->picture(self::FOLLOWER, self::WITNESS)->intent;
        self::assertNull($lift->target);
        self::assertTrue($lift->allowsRelease($old));
        self::assertTrue($lift->allowsRelease($new));
        self::assertSame($old, $this->row(self::WITNESS)->freezeId);
        self::assertSame(ProtectedModeRuntime::PHASE_INACTIVE, $this->row(self::FOLLOWER)->phase);
        self::assertEquals(new FreezeApplied($old, ProtectedModeRuntime::PHASE_ACTIVE, true),
            $this->picture(self::FOLLOWER, self::WITNESS)->applied);
        $this->resume(self::FOLLOWER);
        self::assertEquals(new FreezeApplied($new, ProtectedModeRuntime::PHASE_INACTIVE, false),
            $this->picture(self::WITNESS, self::FOLLOWER)->applied);

        $this->completeDatabase(self::WITNESS);
        self::assertSame($old, $this->row(self::WITNESS)->freezeId);
        self::assertCount(2, $this->executors[self::WITNESS]->databaseContinuations);
        $this->ask(self::WITNESS, fn () =>
            ($this->executors[self::WITNESS]->databaseContinuations[1])(new ReHydrateVerdict(null, null, true, [])));
        self::assertSame(ProtectedModeRuntime::PHASE_INACTIVE, $this->row(self::WITNESS)->phase);
        $this->assertEffect(self::WITNESS, 'finishLift', 0);
        $this->resume(self::WITNESS);
        self::assertEquals(new FreezeApplied($old, ProtectedModeRuntime::PHASE_INACTIVE, false),
            $this->picture(self::FOLLOWER, self::WITNESS)->applied);
        $this->assertEffect(self::LEADER, 'notifyInitiatorReady', 1);
        $this->assertEffect(self::WITNESS, 'notifyInitiatorReady', 0);
    }

    /** A late master can inherit a closed full target while its own roster finishes stopping. */
    public function testLateMasterPublishesTheProvenFullClosureInItsNewTerm(): void
    {
        $generation = $this->enable(freezeAttemptId: 'attempt-first');
        $this->stop(self::LEADER, self::WITNESS);
        $closed = $this->picture(self::WITNESS, self::LEADER)->intent;
        self::assertTrue($closed->target->barrierClosed);
        $this->assertEffect(self::WITNESS, 'notifyInitiatorReady', 1);
        $this->addParticipant(NodeRole::Master);
        $this->connect(self::FOLLOWER);
        $this->network->link(self::FOLLOWER, self::WITNESS);
        $this->settle();
        self::assertSame($generation, $this->row(self::FOLLOWER)->freezeId);
        self::assertSame('attempt-first', $this->picture(self::FOLLOWER, self::LEADER)?->intent?->target?->descriptor->freezeAttemptId);
        self::assertSame('attempt-first', $this->row(self::FOLLOWER)->freezeAttemptId);
        self::assertNotContains(self::FOLLOWER, $closed->target->barrierNodeIds);

        $this->network->within(self::FOLLOWER, function (): void {
            $this->masters[self::FOLLOWER]->triggerDesignatedElection();
            $this->masters[self::FOLLOWER]->tick(++$this->now);
        });
        $this->settle();
        self::assertTrue($this->masters[self::FOLLOWER]->amLeader());
        self::assertNull($this->picture(self::WITNESS, self::FOLLOWER)->intent);
        self::assertSame(ProtectedModeRuntime::PHASE_ACTIVATING, $this->row(self::FOLLOWER)->phase);

        $this->stop(self::FOLLOWER);
        $recovered = $this->picture(self::WITNESS, self::FOLLOWER)->intent;
        self::assertGreaterThan($closed->term, $recovered->term);
        self::assertEquals(
            $closed->target->withWindow($closed->target->window, null, $closed->target->progressSeen),
            $recovered->target->withWindow($recovered->target->window, null, $recovered->target->progressSeen),
        );
        self::assertNotSame($closed->target->progressEpoch, $recovered->target->progressEpoch);
        self::assertSame(ProtectedModeRuntime::PHASE_ACTIVE, $this->row(self::FOLLOWER)->phase);
        $this->assertEffect(self::FOLLOWER, 'enterActivating', 1);
        $this->assertEffect(self::FOLLOWER, 'notifyInitiatorReady', 0);
        $this->assertEffect(self::WITNESS, 'notifyInitiatorReady', 1);
    }

    /** Once the barrier closed, a new session can learn active without repeating the stop or ready. */
    public function testLostClosedActiveIsReplacedByAFreshSnapshotAndAppliedFact(): void
    {
        $peer = $this->addParticipant(NodeRole::Slave);
        $pipe = $this->connect($peer);
        $held = $this->session(self::LEADER, $peer);
        $generation = $this->enable();
        $this->stop(self::LEADER, self::WITNESS);
        $pipe->hold(self::LEADER);
        $this->stop($peer);
        $lost = $this->cutBefore($pipe, self::LEADER, self::intentFrame(ProtectedModeRuntime::PHASE_ACTIVE, true));
        self::assertSame(ProtectedModeRuntime::PHASE_ACTIVATING, $this->row($peer)->phase);
        self::assertSame(ProtectedModeRuntime::PHASE_ACTIVE, $this->row(self::LEADER)->phase);
        $this->assertEffect(self::WITNESS, 'notifyInitiatorReady', 1);

        $this->expire($peer);
        $this->renameReturningSlave($peer);
        $fresh = $this->connect($peer);
        self::assertNotSame($held->id, $this->session(self::LEADER, $peer)->id);
        $snapshot = $this->assertFreshBootstrap($fresh, self::LEADER);
        self::assertEquals($lost[0][1]->change->value, $snapshot->picture->intent);
        self::assertSame($generation, $this->row($peer)->freezeId);
        self::assertSame(ProtectedModeRuntime::PHASE_ACTIVE, $this->row($peer)->phase);
        $this->assertApplied($peer, $generation, ProtectedModeRuntime::PHASE_ACTIVE, true);
        $this->assertEffect($peer, 'enterActivating', 1);
        $this->assertEffect(self::WITNESS, 'notifyInitiatorReady', 1);
        $this->assertEffect($peer, 'notifyInitiatorReady', 0);
    }

    #[TestWith([false, null], 'named photograph on a new session')]
    #[TestWith([true, null], 'empty photograph on a new session')]
    #[TestWith([true, self::FOLLOWER], 'empty photograph with a new leader')]
    #[TestWith([false, self::WITNESS], 'the live source takes leadership')]
    public function testTheInitiatorOffersItsAcceptedFullPhotographAfterReconnecting(bool $empty, ?string $newLeader): void
    {
        $peer = $this->addParticipant(NodeRole::Master);
        $this->connect($peer);
        $generation = $this->enable();
        $this->stop(self::LEADER, self::WITNESS, $peer);
        $held = $this->session(self::LEADER, self::WITNESS);
        $this->votingPipe->cut();
        $this->network->run();
        $this->expire(self::WITNESS);

        $hashes = $empty ? [] : [self::CIRCLE_HASH];
        $count = $empty ? 0 : 1;
        $this->ask(self::WITNESS, static fn (ClusterProtectedMode $mode) =>
            $mode->requestCircle(new ProtectedModeCircleSignalData(self::AGENT, null, $count, $hashes, $generation)));
        self::assertTrue($this->row(self::WITNESS)->circlePhotographed);
        self::assertFalse($this->row(self::LEADER)->circlePhotographed);

        if ($newLeader !== null) {
            $this->network->link(self::WITNESS, $peer);
            $this->settle();
            $this->network->within($newLeader, function () use ($newLeader): void {
                $this->masters[$newLeader]->triggerDesignatedElection();
                $this->masters[$newLeader]->tick(++$this->now);
            });
            $this->network->run();
            self::assertTrue($this->masters[$newLeader]->amLeader());
            // The peer tick services the winner's immediate heartbeat before advancing its freeze.
            $this->network->within($newLeader, fn () => $this->masters[$newLeader]->tick(++$this->now));
            $this->settle();
            self::assertSame($newLeader, $this->masters[self::WITNESS]->leaderId());
        } else {
            $this->connect(self::WITNESS);
            self::assertNotSame($held, $this->session(self::LEADER, self::WITNESS));
        }
        $recipients = $newLeader === self::WITNESS ? [$peer, self::WITNESS] : [$peer, self::WITNESS, self::LEADER];
        foreach ($recipients as $node) {
            self::assertSame($generation, $this->row($node)->freezeId);
            self::assertTrue($this->row($node)->circlePhotographed);
            self::assertSame($count, $this->row($node)->circleNamedCount);
            self::assertSame($hashes, $this->row($node)->circleSessionTokenHashes);
        }
    }

    /** @param bool $onRequester Whether placement is holding the photograph on the requesting session */
    #[TestWith([true], 'requesting session waits')]
    #[TestWith([false], 'another session keeps making progress')]
    public function testReadyFollowsThePhotographWhilePlacementWaits(bool $onRequester): void
    {
        $recipient = self::WITNESS;
        if (!$onRequester) {
            $recipient = $this->addParticipant(NodeRole::Master);
            $this->connect($recipient);
        }
        $generation = $this->enable(freezeAttemptId: 'original-attempt');
        $this->stop(self::LEADER, self::WITNESS);
        if (!$onRequester) {
            $this->stop($recipient);
        }
        $held = $this->session(self::LEADER, $recipient);
        $hosted = $this->parkPlacementTurn(self::LEADER, $held);
        $before = count($this->votingPipe->deliveredFrames(self::LEADER));
        $this->photographCircle();
        self::assertTrue($this->row(self::LEADER)->circlePhotographed);
        $this->issueEnable(direct: false, freezeAttemptId: 'original-attempt');
        $this->settle();
        self::assertTrue($hosted->holdsAgent(PeerLink::orderAgentId('document', '1')));

        $frames = array_slice($this->votingPipe->deliveredFrames(self::LEADER), $before);
        $numbered = $this->numberedFrames($frames);
        $photos = array_values(array_filter($numbered, static fn (array $pair): bool => self::photographedTarget($pair[1]) !== null));
        $ready = array_values(array_filter($numbered, static fn (array $pair): bool =>
            $pair[1] instanceof PeerRequestOutcomeDTO && $pair[1]->reply instanceof PeerProtectedModeReadyDTO));
        self::assertCount(1, $photos);
        self::assertCount(1, $ready);
        self::assertSame($generation, self::photographedTarget($photos[0][1])->descriptor->freezeId);
        self::assertLessThan($ready[0][0], $photos[0][0]);
        self::assertSame($held, $this->session(self::LEADER, $recipient));
        $this->assertEffect(self::WITNESS, 'notifyInitiatorReady', 2);
    }

    /** @param bool $conditional Whether the repeat names a previously observed generation */
    #[TestWith([false], 'original attempt')]
    #[TestWith([true], 'conditional repeat')]
    public function testReadyWaitsForItsNativePhotographVisitAcrossAWriterChange(bool $conditional): void
    {
        $peer = $this->addParticipant(NodeRole::Master);
        $this->connect($peer);
        $generation = $this->enable(freezeAttemptId: 'original-attempt');
        $this->stop(self::LEADER, self::WITNESS, $peer);
        $server = $this->network->server(self::LEADER);
        $held = $this->session(self::LEADER, self::WITNESS);
        $topic = new ReflectionProperty(PeerServer::class, 'freezeTopic')->getValue($server);
        $loop = new EventLoop();
        $topic->bindDeliveryLoop($loop);
        try {
            $before = count($this->votingPipe->deliveredFrames(self::LEADER));
            $this->photographCircle(empty: true);
            self::assertTrue($this->row(self::WITNESS)->circlePhotographed);
            $repeat = new ProtectedModeEnableSignalData(
                'restore', null, null, self::AGENT, null, self::WITNESS,
                freezeAttemptId: $conditional ? 'repeat-attempt' : 'original-attempt',
                expectedFreezeId: $conditional ? $generation : null,
            );
            $this->ask(self::WITNESS, static fn (ClusterProtectedMode $mode) => $mode->requestEnable($repeat));
            $frames = array_slice($this->votingPipe->deliveredFrames(self::LEADER), $before);
            self::assertSame([], $this->readyOutcomes($frames));

            $this->votingPipe->cut();
            $this->network->run();
            $resumed = $this->connect(self::WITNESS);
            self::assertSame($held, $this->session(self::LEADER, self::WITNESS));
            self::assertSame([], $this->readyOutcomes($resumed->deliveredFrames(self::LEADER)),
                json_encode(array_map(ScriptedPeerTransport::frameType(...), $resumed->deliveredFrames(self::LEADER))));

            for ($turn = 0; $turn < 4; ++$turn) {
                $this->drainFreezeBudget(self::LEADER, $topic, $loop);
                $this->settle();
            }
            $numbered = $this->numberedFrames($resumed->deliveredFrames(self::LEADER));
            $photos = array_values(array_filter($numbered, static fn (array $pair): bool => self::photographedTarget($pair[1]) !== null));
            $ready = array_values(array_filter($numbered, static fn (array $pair): bool =>
                $pair[1] instanceof PeerRequestOutcomeDTO && $pair[1]->reply instanceof PeerProtectedModeReadyDTO));
            self::assertCount(1, $photos, json_encode(array_map(ScriptedPeerTransport::frameType(...), $resumed->deliveredFrames(self::LEADER))));
            self::assertCount(1, $ready);
            self::assertLessThan($ready[0][0], $photos[0][0]);
            self::assertSame($generation, self::photographedTarget($photos[0][1])->descriptor->freezeId);
            self::assertSame([], self::photographedTarget($photos[0][1])->window->circle->sessionTokenHashes);
            $this->assertEffect(self::WITNESS, 'notifyInitiatorReady', 2);
        } finally {
            $topic->bindDeliveryLoop(null);
            $loop->close();
        }
    }

    public function testVerifyFollowsTheFullPhotographWhilePlacementWaits(): void
    {
        $generation = $this->enable();
        $this->stop(self::LEADER, self::WITNESS);
        $held = $this->session(self::WITNESS, self::LEADER);
        $hosted = $this->parkPlacementTurn(self::WITNESS, $held, fillPortion: true);
        $before = count($this->votingPipe->deliveredFrames(self::WITNESS));
        $this->photographCircle();
        self::assertTrue($this->row(self::LEADER)->circlePhotographed);
        $this->ask(self::WITNESS, static fn (ClusterProtectedMode $mode) =>
            $mode->requestVerify(new ProtectedModeVerifySignalData(self::AGENT, null, $generation)));
        self::assertTrue($hosted->holdsAgent(PeerLink::orderAgentId('document', '1')));

        $frames = $this->numberedFrames(array_slice($this->votingPipe->deliveredFrames(self::WITNESS), $before));
        $window = array_values(array_filter(array_map(self::windowInputInFrame(...), array_column($frames, 1))));
        self::assertCount(2, $window);
        self::assertSame($generation, $window[0]->freezeId);
        self::assertSame([self::CIRCLE_HASH], $window[0]->initiator->circle->sessionTokenHashes);
        self::assertFalse($window[0]->initiator->verify);
        self::assertTrue($window[1]->initiator->verify);
        self::assertEquals($window[0]->initiator->circle, $window[1]->initiator->circle);
        self::assertSame(ProtectedModeRuntime::PHASE_VERIFYING, $this->row(self::LEADER)->phase);
        $this->resume(self::LEADER, self::WITNESS);
        self::assertSame([self::CIRCLE_HASH], $this->row(self::LEADER)->circleSessionTokenHashes);
    }

    public function testVerifyingIntentFollowsAnOfferedPhotographWhilePlacementWaits(): void
    {
        $peer = $this->addParticipant(NodeRole::Master);
        $pipe = $this->connect($peer);
        $generation = $this->enable();
        $this->stop(self::LEADER, self::WITNESS, $peer);
        $held = $this->session(self::LEADER, $peer);
        $hosted = $this->parkPlacementTurn(self::LEADER, $held, fillPortion: true);
        $before = count($pipe->deliveredFrames(self::LEADER));
        $this->photographCircle();
        self::assertTrue($this->row($peer)->circlePhotographed);
        $this->ask(self::WITNESS, static fn (ClusterProtectedMode $mode) =>
            $mode->requestVerify(new ProtectedModeVerifySignalData(self::AGENT, null, $generation)));
        self::assertSame(ProtectedModeRuntime::PHASE_VERIFYING, $this->row(self::LEADER)->phase);
        self::assertSame(ProtectedModeRuntime::PHASE_VERIFYING, $this->row($peer)->phase);
        self::assertTrue($hosted->holdsAgent(PeerLink::orderAgentId('document', '1')));
        $numbered = $this->numberedFrames(array_slice($pipe->deliveredFrames(self::LEADER), $before));
        $verify = self::intentFrame(ProtectedModeRuntime::PHASE_VERIFYING, true);
        $ordered = array_column($numbered, 1);
        $photoPosition = array_find_key($ordered, static fn (PeerDTO $frame): bool =>
            self::photographedTarget($frame)?->phase === ProtectedModeRuntime::PHASE_ACTIVE);
        $verifyPosition = array_find_key($ordered, $verify);
        self::assertIsInt($photoPosition);
        self::assertIsInt($verifyPosition);
        self::assertLessThan($verifyPosition, $photoPosition);
        self::assertSame($generation, self::photographedTarget($ordered[$photoPosition])->descriptor->freezeId);
        $this->resume(self::LEADER, self::WITNESS, $peer);
        self::assertSame([self::CIRCLE_HASH], $this->row($peer)->circleSessionTokenHashes);
    }

    public function testVerifyIsWithheldWhenItsPhotographCannotTakeAPosition(): void
    {
        $generation = $this->enable();
        $this->stop(self::LEADER, self::WITNESS);
        $held = $this->session(self::WITNESS, self::LEADER);
        $before = count($this->votingPipe->deliveredFrames(self::WITNESS));
        $this->votingPipe->hold(self::WITNESS);
        $this->photographCircle();
        $this->ask(self::WITNESS, static fn (ClusterProtectedMode $mode) =>
            $mode->requestVerify(new ProtectedModeVerifySignalData(self::AGENT, null, $generation)));
        $this->votingPipe->cut();
        $this->network->run();
        self::assertSame($held, $this->session(self::WITNESS, self::LEADER));
        $frames = $this->numberedFrames(array_slice($this->votingPipe->deliveredFrames(self::WITNESS), $before));
        self::assertSame([], array_filter(array_map(self::windowInputInFrame(...), array_column($frames, 1))));
        self::assertSame(ProtectedModeRuntime::PHASE_ACTIVE, $this->row(self::LEADER)->phase);
        self::assertFalse($this->row(self::LEADER)->circlePhotographed);
    }

    /**
     * @param string $from Publisher of the hosted snapshot owed before a placement turn
     * @param PeerNodeSession $held Live recipient of both the fact and the placement turn
     * @param bool $fillPortion Whether the placement turn should be the last turn of a portion
     */
    private function parkPlacementTurn(string $from, PeerNodeSession $held, bool $fillPortion = false): PeerPlacementTopicSession
    {
        $server = $this->network->server($from);
        $picture = new HostedAgentsPicture([new PeerPlacedAgentEntry('document', '1')], null);
        $this->network->within($from, static function () use ($server, $held, $picture): void {
            $server->registerPlacementTopic(PeerTopicName::HostedAgents, $picture, static function (): void {}, snapshotKeys:
                static fn (): array => $picture->entriesByOrderKey());
            $server->startPlacementTopic($held, PeerTopicName::HostedAgents);
        });
        $this->network->run();
        $hosted = $held->placementTopic(PeerTopicName::HostedAgents);
        self::assertNotNull($hosted);
        $key = PeerLink::orderAgentId('document', '1');
        $portion = $fillPortion ? Closure::bind(
            static fn (): int => PeerPlacementTopicSession::DEPENDENT_TURNS_PER_PASS, null, PeerPlacementTopicSession::class,
        )() : 1;
        $this->network->within($from, static function () use ($hosted, $key, $portion): void {
            $hosted->requestSnapshot();
            self::assertTrue($hosted->holdsAgent($key));
            for ($left = $portion; $left > 0; --$left) {
                $hosted->writeAfterPublication(
                    [$key], $hosted->requiredPositionFor([$key]), static function (): void {},
                    placement: $left === 1,
                );
            }
        });
        self::assertTrue($hosted->holdsAgent(PeerLink::orderAgentId('document', '1')));
        return $hosted;
    }

    public function testVerifyFollowsTheFullPhotographWhileRtWritesAreOpen(): void
    {
        $generation = $this->enable();
        $this->stop(self::LEADER, self::WITNESS);
        $held = $this->session(self::WITNESS, self::LEADER);
        $stream = $held->rtSyncStream();
        $before = count($this->votingPipe->deliveredFrames(self::WITNESS));
        $this->votingPipe->hold(self::LEADER);
        $this->network->within(self::WITNESS, function () use ($stream, $generation): void {
            $stream->send(new RtSyncCreatedSignalData('test_collection', 'row',
                ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]), self::WITNESS);
            $mode = $this->modes[self::WITNESS];
            $mode->requestCircle(new ProtectedModeCircleSignalData(self::AGENT, null, 1, [self::CIRCLE_HASH], $generation));
            $mode->requestVerify(new ProtectedModeVerifySignalData(self::AGENT, null, $generation));
        });
        $this->settle();
        self::assertTrue($stream->isWriting());
        $this->votingPipe->release(self::LEADER);
        $this->settle();

        $frames = $this->numberedFrames(array_slice($this->votingPipe->deliveredFrames(self::WITNESS), $before));
        $window = array_values(array_filter(array_map(self::windowInputInFrame(...), array_column($frames, 1))));
        self::assertCount(2, $window);
        self::assertSame($generation, $window[0]->freezeId);
        self::assertSame([self::CIRCLE_HASH], $window[0]->initiator->circle->sessionTokenHashes);
        self::assertFalse($window[0]->initiator->verify);
        self::assertTrue($window[1]->initiator->verify);
        self::assertEquals($window[0]->initiator->circle, $window[1]->initiator->circle);
        self::assertSame(ProtectedModeRuntime::PHASE_VERIFYING, $this->row(self::LEADER)->phase);
        $this->resume(self::LEADER, self::WITNESS);
        self::assertSame([self::CIRCLE_HASH], $this->row(self::LEADER)->circleSessionTokenHashes);
    }

    /** A missed release must replay before local DB catch-up and roster resume can lift a full freeze. */
    public function testReleaseReplaysBeforeTheFollowerCanReopen(): void
    {
        $peer = $this->addParticipant(NodeRole::Master);
        $pipe = $this->connect($peer);
        $held = $this->session(self::LEADER, $peer);
        $generation = $this->enable();
        $this->stop(self::LEADER, self::WITNESS, $peer);
        $this->executors[$peer]->delayDatabase = true;

        $pipe->hold(self::LEADER);
        $this->disable();
        $lost = $this->cutBefore($pipe, self::LEADER, self::releaseFrame($generation));
        self::assertTrue($this->row($peer)->locksOut(null, null));
        $this->assertEffect($peer, 'catchUpLocalDatabase', 0);

        $resumed = $this->connect($peer);
        $this->assertReplay($held, $peer, $resumed, self::LEADER, $lost);
        $this->assertEffect($peer, 'catchUpLocalDatabase', 1);
        $this->assertEffect($peer, 'enterInactive', 0);
        self::assertSame($generation, $this->row($peer)->freezeId);
        self::assertTrue($this->row($peer)->locksOut(null, null));

        $this->completeDatabase($peer);
        self::assertSame(ProtectedModeRuntime::PHASE_INACTIVE, $this->row($peer)->phase);
        $this->assertEffect($peer, 'finishLift', 0);
        $this->assertApplied($peer, $generation, ProtectedModeRuntime::PHASE_ACTIVE, true);
        $this->resume($peer);
        $this->assertApplied($peer, $generation, ProtectedModeRuntime::PHASE_INACTIVE, false);
        self::assertFalse($this->row($peer)->locksOut(null, null));
        $this->assertEffect($peer, 'catchUpLocalDatabase', 1);
        $this->assertEffect($peer, 'finishLift', 1);
    }

    public function testAppliedRefreezeSettlesTheReleasedPredecessorWithoutAnInactiveFrame(): void
    {
        $peer = $this->addParticipant(NodeRole::Slave);
        $pipe = $this->connect($peer);
        $held = $this->session(self::LEADER, $peer);
        $first = $this->enable();
        $this->stop(self::LEADER, self::WITNESS, $peer);
        $this->ask($this->initiator, fn (ClusterProtectedMode $mode) =>
            $mode->requestVerify(new ProtectedModeVerifySignalData(self::AGENT, null, $this->row($this->initiator)->freezeId)));
        $this->resume(self::LEADER, self::WITNESS, $peer);
        $this->assertApplied($peer, $first, ProtectedModeRuntime::PHASE_VERIFYING, false);

        $before = count($pipe->deliveredFrames($peer));
        $this->ask($this->initiator, fn (ClusterProtectedMode $mode) =>
            $mode->requestRefreeze(new ProtectedModeRefreezeSignalData(self::AGENT, null, $this->row($this->initiator)->freezeId)));
        $intent = $this->picture($peer, self::LEADER)->intent;
        $next = $intent->target->descriptor->freezeId;
        self::assertNotSame($first, $next);
        self::assertTrue($intent->allowsRelease($first));
        $leader = $this->modes[self::LEADER];
        self::assertArrayHasKey($first, $this->catchUpRequests($leader)[$peer]);
        $this->stop(self::LEADER, self::WITNESS, $peer);

        self::assertSame($held, $this->session(self::LEADER, $peer));
        $this->assertApplied($peer, $next, ProtectedModeRuntime::PHASE_ACTIVE, true);
        $this->assertEffect($peer, 'enterInactive', 0);
        $frames = $this->numberedFrames(array_slice($pipe->deliveredFrames($peer), $before));
        self::assertFalse(array_any($frames, static fn (array $entry): bool =>
            (self::appliedFrame($first, ProtectedModeRuntime::PHASE_INACTIVE, false))($entry[1])));
        self::assertArrayNotHasKey($peer, $this->catchUpRequests($leader));
    }

    #[TestWith([false], 'release before the diagnostic visit')]
    #[TestWith([true], 'session ends before the diagnostic visit')]
    public function testAcceptedReplacementSettlesThePredecessorAfterTheSuccessorIsReleased(bool $endSession): void
    {
        $peer = $this->addParticipant(NodeRole::Slave);
        $pipe = $this->connect($peer);
        $previous = $this->enable();
        $this->stop(self::LEADER, self::WITNESS, $peer);
        $pipe->cut();
        $this->network->run();
        $this->expire($peer);

        $this->ask($this->initiator, fn (ClusterProtectedMode $mode) =>
            $mode->requestVerify(new ProtectedModeVerifySignalData(self::AGENT, null, $this->row($this->initiator)->freezeId)));
        $this->resume(self::LEADER, self::WITNESS);
        $this->ask($this->initiator, fn (ClusterProtectedMode $mode) =>
            $mode->requestRefreeze(new ProtectedModeRefreezeSignalData(self::AGENT, null, $this->row($this->initiator)->freezeId)));
        $this->stop(self::LEADER, self::WITNESS);

        $pipe = $this->network->link($peer, self::LEADER);
        $this->network->run();
        $held = $this->session(self::LEADER, $peer);
        $intent = $this->picture($peer, self::LEADER)->intent;
        $successor = $intent->target->descriptor->freezeId;
        self::assertTrue($intent->target->barrierClosed);
        self::assertNotContains($peer, $intent->target->barrierNodeIds);
        self::assertTrue($intent->allowsRelease($previous));
        $leader = $this->modes[self::LEADER];
        self::assertArrayHasKey($previous, $this->catchUpRequests($leader)[$peer] ?? []);

        $this->tickFreeze($peer);
        $this->network->run();
        self::assertSame($held, $this->session(self::LEADER, $peer));
        $this->assertApplied($peer, $successor, ProtectedModeRuntime::PHASE_ACTIVE, true);

        if ($endSession) {
            $pipe->cut();
            $this->network->run();
            $this->network->outlast(self::LEADER, $peer);
            self::assertSame(PeerSessionEndReason::Silence, $held->session->endReason());
        }
        $this->network->within($this->initiator, fn () =>
            $this->modes[$this->initiator]->requestDisable(new ProtectedModeDisableSignalData(self::AGENT, null)));
        $this->network->run();
        self::assertNull($this->row(self::LEADER)->freezeId);
        $this->tickFreeze(self::LEADER);
        self::assertArrayNotHasKey($previous, $this->catchUpRequests($leader)[$peer] ?? []);
    }

    /**
     * @param bool $snapshot Whether the only terminal report reaches the leader in a fresh snapshot
     */
    #[TestWith([false], 'numbered change on the same session')]
    #[TestWith([true], 'snapshot on a fresh session')]
    public function testAcceptedInactiveSurvivesTheNextAppliedClearBeforeTheLeaderVisits(bool $snapshot): void
    {
        $peer = $this->addParticipant(NodeRole::Slave);
        $pipe = $this->connect($peer);
        $held = $this->session(self::LEADER, $peer);
        $first = $this->enable(direct: true);
        $pipe->hold($peer);
        $this->disable();
        $this->assertEffect($peer, 'finishLift', 1);
        $leader = $this->modes[self::LEADER];
        self::assertArrayHasKey($first, $this->catchUpRequests($leader)[$peer]);
        if ($snapshot) {
            $pipe->cut();
            $this->network->run();
            $this->expire($peer);
            $pipe = $this->network->link($peer, self::LEADER);
            $this->network->run();
            self::assertNotSame($held, $this->session(self::LEADER, $peer));
            $bootstrap = array_find($this->numberedFrames($pipe->deliveredFrames($peer)), static fn (array $entry): bool =>
                $entry[1] instanceof PeerTopicSnapshotDTO && $entry[1]->topic === PeerTopicName::Freeze);
            self::assertNotNull($bootstrap);
            self::assertEquals(new FreezeApplied($first, ProtectedModeRuntime::PHASE_INACTIVE, false), $bootstrap[1]->picture->applied);
        }

        $before = count($pipe->deliveredFrames($peer));
        $next = $this->enable(beforeClosure: true);
        $pipe->release($peer);
        $this->network->run();
        if (!$snapshot) {
            self::assertSame($held, $this->session(self::LEADER, $peer));
        }
        $frames = $this->numberedFrames(array_slice($pipe->deliveredFrames($peer), $before));
        $applied = array_filter($frames, static fn (array $entry): bool => $entry[1] instanceof PeerTopicChangeDTO
            && $entry[1]->change instanceof FreezeChange && $entry[1]->change->kind === FreezeChange::KIND_APPLIED);
        self::assertEquals($snapshot ? [null] : [new FreezeApplied($first, ProtectedModeRuntime::PHASE_INACTIVE, false), null],
            array_values(array_map(static fn (array $entry): ?FreezeApplied => $entry[1]->change->value, $applied)));
        self::assertNull($this->picture(self::LEADER, $peer)->applied);
        $this->tickFreeze(self::LEADER);
        self::assertSame([$next], array_keys($this->catchUpRequests($leader)[$peer]));
        self::assertContains($peer, $leader->pendingNodeIds());
    }

    /** A live slave keeps its old generation until it sees explicit release, even across several later rounds. */
    public function testFreshPictureReleasesAnOldGenerationAndReplaysItsLostLiftFact(): void
    {
        $peer = $this->addParticipant(NodeRole::Slave);
        $pipe = $this->connect($peer);
        $generation = $this->enable();
        $this->stop(self::LEADER, self::WITNESS, $peer);
        $pipe->cut();
        $this->settle();
        self::assertSame($generation, $this->row($peer)->freezeId);

        $this->network->within(self::LEADER, fn () => $this->network->server(self::LEADER)->publishFreezeIntent(null));
        $empty = $this->connect($peer);
        self::assertNull($this->picture($peer, self::LEADER)?->intent);
        self::assertTrue($this->row($peer)->locksOut(null, null));
        $this->assertEffect($peer, 'catchUpLocalDatabase', 0);
        $old = $this->session(self::LEADER, $peer);
        $empty->cut();
        $this->settle();
        $this->expire($peer);

        $this->disable();
        $this->resume(self::LEADER, self::WITNESS);
        $before = $this->catchUpRequests($this->modes[self::LEADER]);
        $second = $this->enable(direct: true);
        $during = $this->catchUpRequests($this->modes[self::LEADER]);
        $this->disable();
        $third = $this->enable(direct: true);
        $this->disable();
        self::assertNotSame($generation, $second);
        self::assertNotSame($second, $third);
        self::assertSame(ProtectedModeRuntime::PHASE_INACTIVE, $this->row(self::LEADER)->phase);
        self::assertSame($generation, $this->row($peer)->freezeId);

        $this->executors[$peer]->delayDatabase = true;
        $this->renameReturningSlave($peer);
        $fresh = $this->connect($peer);
        $held = $this->session(self::LEADER, $peer);
        self::assertNotSame($old->id, $held->id);
        $snapshot = $this->assertFreshBootstrap($fresh, self::LEADER);
        self::assertNull($snapshot->picture->intent?->target);
        self::assertTrue($snapshot->picture->intent?->allowsRelease($generation));
        self::assertTrue($snapshot->picture->intent?->allowsRelease($third));
        $this->assertEffect($peer, 'catchUpLocalDatabase', 1);
        $this->assertEffect($peer, 'enterInactive', 0);

        $this->completeDatabase($peer);
        $fresh->hold($peer);
        $this->resume($peer);
        $lost = $this->cutBefore($fresh, $peer, self::appliedFrame($generation, ProtectedModeRuntime::PHASE_INACTIVE, false));
        self::assertEquals(new FreezeApplied($generation, ProtectedModeRuntime::PHASE_ACTIVE, true),
            $this->picture(self::LEADER, $peer)?->applied);
        self::assertFalse($this->row($peer)->locksOut(null, null));

        $resumed = $this->connect($peer);
        $this->assertReplay($held, $peer, $resumed, $peer, $lost);
        $this->assertApplied($peer, $generation, ProtectedModeRuntime::PHASE_INACTIVE, false);
        $this->assertEffect($peer, 'catchUpLocalDatabase', 1);
        $this->assertEffect($peer, 'finishLift', 1);
        $this->assertEffect($peer, 'notifyInitiatorReady', 0);
        $this->assertEffect(self::WITNESS, 'notifyInitiatorReady', 3);
        self::assertSame([], $this->catchUpRequests($this->modes[self::LEADER]));
        self::assertSame([$generation], array_keys($before[$peer] ?? []));
        self::assertSame($before[$peer], $during[$peer]);
    }

    /** Ready is numbered after the closed target and waits for that target on the initiator. */
    public function testReadyFollowsTheLastPartOfTheClosedTargetAfterResume(): void
    {
        $peer = $this->addParticipant(NodeRole::Slave);
        $this->initiator = $peer;
        $pipe = $this->connect($peer);
        $held = $this->session(self::LEADER, $peer);
        $operation = str_repeat('проверка ', 600);
        $generation = $this->enable(direct: true, beforeClosure: true, operation: $operation);
        $opened = $this->picture($peer, self::LEADER)->intent;
        self::assertFalse($opened->target->barrierClosed);
        $before = count($pipe->deliveredFrames(self::LEADER));
        $pipe->cutAfterFirst(self::LEADER, PeerFreezePartDTO::MESSAGE_TYPE);
        $this->tickFreeze(self::LEADER);
        $this->network->run();
        self::assertTrue($pipe->isCut());
        self::assertSame($opened, $this->picture($peer, self::LEADER)->intent);
        $this->assertEffect($peer, 'notifyInitiatorReady', 0);

        $resumed = $this->connect($peer);
        self::assertSame($held, $this->session(self::LEADER, $peer));
        $closed = $this->picture($peer, self::LEADER)->intent;
        self::assertTrue($closed->target->barrierClosed);
        self::assertSame($generation, $closed->target->descriptor->freezeId);
        self::assertSame($operation, $closed->target->descriptor->operation);
        $this->assertEffect($peer, 'notifyInitiatorReady', 1);

        $wire = [...array_slice($pipe->deliveredFrames(self::LEADER), $before), ...$resumed->deliveredFrames(self::LEADER)];
        $frames = $this->numberedFrames($wire);
        $target = array_find($frames, static fn (array $entry): bool => self::intentFrame(ProtectedModeRuntime::PHASE_VERIFYING, true)($entry[1]));
        $ready = array_find($frames, static fn (array $entry): bool =>
            $entry[1] instanceof PeerRequestOutcomeDTO && $entry[1]->reply instanceof PeerProtectedModeReadyDTO);
        self::assertNotNull($target);
        self::assertNotNull($ready);
        self::assertGreaterThan($target[0], $ready[0]);
    }

    /** @param bool $resume Whether to keep the reader's partially assembled logical session */
    #[TestWith([true], 'resume the partial snapshot')]
    #[TestWith([false], 'replace the partial snapshot with a fresh session')]
    public function testLargeFreezeSnapshotIsFreshOnlyAfterLastPart(bool $resume): void
    {
        $publisher = 'window-owner';
        $reader = 'window-reader';
        $window = 8192;
        $this->network->addNode($publisher, NodeRole::Master, resendWindowBytes: $window);
        $this->network->addNode($reader, NodeRole::Slave);
        $input = self::largeWindowInput('snapshot');
        self::assertGreaterThan($window, strlen($input->toJson()));
        $server = $this->network->server($publisher);
        $this->network->within($publisher, static fn () => $server->retainLocalFreezeWindowInput($input));

        $pipe = $this->network->link($reader, $publisher);
        $pipe->cutAfterFirst($publisher, PeerFreezePartDTO::MESSAGE_TYPE);
        $this->network->run();
        $readerSession = $this->session($reader, $publisher);
        $sent = $this->freezeParts($pipe, $publisher);
        self::assertCount(1, $sent);
        self::assertSame(0, $sent[0]->part);
        self::assertFalse($sent[0]->last);
        self::assertNull($this->picture($reader, $publisher));
        if (!$resume) {
            $this->network->within($reader, static fn () => $readerSession->session->end(PeerSessionEndReason::PeerEnded));
        }

        $replacement = $this->network->link($reader, $publisher);
        $this->network->run();
        $newReaderSession = $this->session($reader, $publisher);
        self::assertSame($resume, $readerSession === $newReaderSession);
        $parts = $this->freezeParts($replacement, $publisher);
        self::assertGreaterThan(1, count($parts));
        self::assertSame($resume ? 1 : 0, $parts[0]->part);
        self::assertTrue(end($parts)->last);
        self::assertEquals($input, $this->picture($reader, $publisher)->windowInput);
    }

    /** A bootstrap Membership delta keeps its position while the native RT continuation is queued. */
    public function testNativeBootstrapKeepsMembershipOrderAfterTheFinalFreezePosition(): void
    {
        $peer = $this->addParticipant(NodeRole::Slave);
        $server = $this->network->server(self::LEADER);
        $topic = new ReflectionProperty(PeerServer::class, 'freezeTopic')->getValue($server);
        $membership = new ReflectionProperty(PeerServer::class, 'membershipTopic');
        $loop = new EventLoop();
        $master = $this->bindNativeFreezeWriter($server, $topic, $loop);
        $earlierEffectRan = false;
        try {
            $input = self::largeWindowInput('bootstrap-order');
            $this->network->within(self::LEADER, static fn () => $server->retainLocalFreezeWindowInput($input));
            $pipe = $this->network->link($peer, self::LEADER);
            $this->network->run();
            $held = $this->session(self::LEADER, $peer);
            $source = $this->session($peer, self::LEADER);
            self::assertNull($server->workingFreezeSession($peer));
            self::assertTrue($topic->hasDelivery());
            self::assertNull($this->picture($peer, self::LEADER));
            $copy = $membership->getValue($this->network->server($peer))->copyFor($source);
            self::assertTrue($copy->isFreshFor($source));
            $snapshotVersion = $copy->version;
            $version = $membership->getValue($server)->publisher->snapshot()->version;
            self::assertSame($snapshotVersion + 1, $version, 'The joiner has already reported its own Membership entry');

            $seen = [];
            $observer = $this->createStub(MembershipObserver::class);
            $observer->method('onNodeJoined')->willReturnCallback(static function (ClusterNode $node) use (&$seen, $copy, $source): void {
                if ($node->nodeId === self::LEADER) {
                    $seen[] = [$node->name, $copy->version, $copy->isFreshFor($source)];
                }
            });
            $this->network->within($peer, static fn () => Hilos::$cluster->registerMembershipObserver($observer));
            $activation = $this->createStub(MembershipObserver::class);
            $activation->method('onNodeJoined')->willReturnCallback(function (ClusterNode $node) use ($peer): void {
                if ($node->nodeId === $peer) {
                    $this->renameFreezePublisher('Activation name');
                }
            });
            $this->network->within(self::LEADER, static fn () => Hilos::$cluster->registerMembershipObserver($activation));

            $this->parkNativeFreezeContinuation($master, $earlierEffectRan);
            $before = $held->session->admittedThrough();
            $this->renameFreezePublisher('First name');
            self::assertSame($version + 1, $membership->getValue($server)->publisher->snapshot()->version);
            self::assertSame($before, $held->session->admittedThrough());

            $this->drainFreezeBudget(self::LEADER, $topic, $loop);
            $last = $held->session->admittedThrough();
            self::assertGreaterThan($before + 1, $last);
            self::assertSame($last, $held->session->writtenThrough());
            $numbered = $this->numberedFrames($pipe->deliveredFrames(self::LEADER));
            [$lastOnWire, $snapshot] = end($numbered);
            self::assertSame($last, $lastOnWire);
            self::assertInstanceOf(PeerTopicSnapshotDTO::class, $snapshot);
            self::assertSame(PeerTopicName::Freeze, $snapshot->topic);
            self::assertEquals($input, $this->picture($peer, self::LEADER)->windowInput);
            self::assertFalse($earlierEffectRan);
            self::assertTrue($this->nativeFreezeWorkPending($master));
            self::assertSame($snapshotVersion, $copy->version);

            $this->renameFreezePublisher('Second name');
            self::assertSame($version + 2, $membership->getValue($server)->publisher->snapshot()->version);
            self::assertSame($last, $held->session->admittedThrough(), 'The second delta waits for the earlier accepted delta');
            self::assertNull($server->workingFreezeSession($peer));
            $this->drainNativeFreezeContinuations($master);
            self::assertTrue($earlierEffectRan);
            self::assertSame($held, $server->workingFreezeSession($peer));

            $numbered = $this->numberedFrames($pipe->deliveredFrames(self::LEADER));
            $deltas = array_values(array_filter($numbered, static fn (array $entry): bool =>
                $entry[1] instanceof PeerTopicChangeDTO && $entry[1]->topic === PeerTopicName::Membership));
            self::assertSame([$last + 1, $last + 2], array_column(array_slice($deltas, 0, 2), 0));
            self::assertGreaterThan($last + 2, $deltas[2][0]);
            self::assertSame($deltas[2][0] + 1, $deltas[3][0]);
            self::assertSame([$version, $version + 1, $version + 2, $version + 3],
                array_map(static fn (array $entry): int => $entry[1]->version, $deltas));
            self::assertSame([
                ['First name', $version + 1, true], ['Second name', $version + 2, true], ['Activation name', $version + 3, true],
            ], $seen);
            self::assertTrue($copy->isFreshFor($source));
            self::assertSame('Activation name', array_column($copy->picture->nodes, 'name', 'nodeId')[self::LEADER]);
        } finally {
            $this->unbindNativeFreezeWriter($server, $topic, $loop, $master);
        }
    }

    #[TestWith([false, false, false], 'synchronous hand-over')]
    #[TestWith([true, false, false], 'native hand-over with no earlier delta')]
    #[TestWith([true, false, true], 'native hand-over on the returning writer')]
    #[TestWith([true, true, false], 'later freeze waits for RT credit')]
    public function testWorkingActivationKeepsItsOwnMembershipBoundary(bool $native, bool $laterFreeze, bool $resume): void
    {
        $peer = $this->addParticipant(NodeRole::Slave);
        $server = $this->network->server(self::LEADER);
        $topic = new ReflectionProperty(PeerServer::class, 'freezeTopic')->getValue($server);
        $membership = new ReflectionProperty(PeerServer::class, 'membershipTopic');
        $loop = $native ? new EventLoop() : null;
        $master = $loop === null ? null : $this->bindNativeFreezeWriter($server, $topic, $loop);
        $seen = [];
        $observer = $this->createStub(MembershipObserver::class);
        $observer->method('onNodeJoined')->willReturnCallback(function (ClusterNode $node) use ($peer, $server, &$seen): void {
            if ($node->nodeId === $peer) {
                $held = $server->workingFreezeSession($peer);
                self::assertNotNull($held);
                $next = $held->session->nextPosition();
                $this->renameFreezePublisher('During activation');
                self::assertSame($next, $held->session->nextPosition());
                $seen[] = $held->writer();
            }
        });
        try {
            $this->network->within(self::LEADER, static fn () => Hilos::$cluster->registerMembershipObserver($observer));
            $input = self::largeWindowInput('first-snapshot');
            $this->network->within(self::LEADER, static fn () => $server->retainLocalFreezeWindowInput($input));
            $pipe = $this->network->link($peer, self::LEADER);
            $this->network->run();
            $held = $this->session(self::LEADER, $peer);
            $source = $this->session($peer, self::LEADER);
            $stop = new PeerStopAgentDTO(self::AGENT, null, $this->masters[self::LEADER]->term(), 'after-second-freeze');

            if ($loop !== null) {
                self::assertSame([], $seen);
                $earlierEffectRan = false;
                $this->parkNativeFreezeContinuation($master, $earlierEffectRan);
                if ($laterFreeze) {
                    $this->renameFreezePublisher('Before activation');
                    $nextInput = self::largeWindowInput('second-publication');
                    $this->network->within(self::LEADER, static function () use ($held, $server, $nextInput): void {
                        $held->rtSyncStream()->send(new RtSyncCreatedSignalData(
                            'orders', 'row', ['body' => str_repeat('r', RtSyncStreamFrame::MAX_PART_BYTES)],
                        ), self::LEADER);
                        $server->retainLocalFreezeWindowInput($nextInput);
                    });
                }
                $this->drainFreezeBudget(self::LEADER, $topic, $loop);
                self::assertEquals($input, $this->picture($peer, self::LEADER)->windowInput);
                self::assertTrue($server->workingFreezeSession($peer) === null);
                if ($resume) {
                    $old = $held->writer();
                    $pipe->cut();
                    $pipe = $this->network->link($peer, self::LEADER);
                    $this->network->run();
                    self::assertSame($held, $this->session(self::LEADER, $peer));
                    self::assertNotSame($old, $held->writer());
                }
                if ($laterFreeze) {
                    $pipe->hold($peer);
                    $next = $held->session->nextPosition();
                    $this->network->within(self::LEADER, static fn () => $server->request($peer, $stop, static fn () => null));
                    self::assertSame($next, $held->session->nextPosition());
                }
                $this->drainNativeFreezeContinuations($master);
                self::assertTrue($earlierEffectRan);
            }

            self::assertSame($held, $server->workingFreezeSession($peer));
            self::assertSame([$held->writer()], $seen);
            $copy = $membership->getValue($this->network->server($peer))->copyFor($source);
            self::assertSame('During activation', array_column($copy->picture->nodes, 'name', 'nodeId')[self::LEADER]);
            if ($laterFreeze) {
                self::assertTrue($held->rtSyncStream()->isWriting());
                self::assertEquals($input, $this->picture($peer, self::LEADER)->windowInput);
                self::assertSame([], array_filter(array_map(PeerDTO::fromWire(...), $pipe->deliveredFrames(self::LEADER)),
                    static fn (PeerDTO $frame): bool => $frame instanceof PeerStopAgentDTO));

                $this->renameFreezePublisher('While RT waits');
                $this->network->within(self::LEADER, static fn () => $server->publishLeadership($stop->authorityTerm, false));
                $this->network->run();
                self::assertSame('While RT waits', array_column($copy->picture->nodes, 'name', 'nodeId')[self::LEADER]);
                self::assertEquals(new MembershipLeadershipClaim($stop->authorityTerm, false), $copy->picture->leadership);
                self::assertTrue($held->rtSyncStream()->isWriting());

                $pipe->release($peer);
                $this->network->run();
                $this->drainNativeFreezeContinuations($master);
                $this->drainFreezeBudget(self::LEADER, $topic, $loop);
                $this->drainNativeFreezeContinuations($master);
                $numbered = $this->numberedFrames($pipe->deliveredFrames(self::LEADER));
                $tail = array_values(array_filter($numbered, static fn (array $entry): bool => $entry[1] instanceof PeerStopAgentDTO
                    || ($entry[1] instanceof PeerTopicChangeDTO && $entry[1]->topic === PeerTopicName::Freeze)));
                self::assertEquals($nextInput, $this->picture($peer, self::LEADER)->windowInput);
                self::assertCount(2, $tail);
                self::assertSame($tail[0][0] + 1, $tail[1][0]);
                self::assertEquals($stop, $tail[1][1]);
            }
        } finally {
            if ($loop !== null) {
                $this->unbindNativeFreezeWriter($server, $topic, $loop, $master);
            }
        }
    }

    public function testInstalledTextComparisonWaitsForItsOwnByteGrant(): void
    {
        $expected = 'freeze-window';
        $width = strlen($expected);
        $installed = RtRowValues::fromNative($expected);
        $comparison = FreezeScannedText::matchesRow($installed->reader(), $expected);
        foreach ([$width, $width] as $bytes) {
            $budget = new RtWorkBudget(1, $bytes);
            $comparison->send($budget->take($comparison->current()->bytes));
            self::assertSame($bytes, $budget->usedBytes());
        }

        self::assertSame($width, $comparison->current()->bytes);
        foreach ([1, $width - 1] as $bytes) {
            $budget = new RtWorkBudget(1, $bytes);
            $comparison->send($budget->take($comparison->current()->bytes));
            self::assertSame($bytes, $budget->usedBytes());
        }
        self::assertTrue(RtRowValues::completed($comparison));
    }

    #[TestWith([false], 'last part completes the version')]
    #[TestWith([true], 'session ends with an attached descriptor')]
    public function testLongFreezeValuesUsePaidStepsThroughAcceptanceAndRetirement(bool $cancel): void
    {
        $operation = str_repeat(' ', FreezeDispatchBudget::BYTES) . 'réindexation';
        $session = str_repeat('session-', PeerFreezePartDTO::MAX_PART_BYTES) . 'end';
        $issuer = str_repeat('répertoire', PeerFreezePartDTO::MAX_PART_BYTES);
        $descriptor = new ProtectedModeQuiesceData($operation, self::AGENT, null, self::LEADER, self::INITIATOR_HASH, 'current-round');
        $window = new FreezeWindow([self::PASS_HASH], [$session], null);
        $target = new FreezeTarget(
            ProtectedModeRuntime::PHASE_VERIFYING, ProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW,
            true, [self::LEADER], $descriptor, $window,
        );
        $picture = new FreezePicture(new FreezeIntent(1, $target, [self::LEADER => 2, $issuer => 3]), null, null);
        $writer = new FreezeJsonWriter($picture, PeerFreezePartDTO::MAX_PART_BYTES);
        $loop = new EventLoop();
        $shared = new FreezeDispatchBudget();
        $retirement = new SplQueue();
        $input = new FreezePeerInput(static fn (Generator $work) => $retirement->enqueue($work));

        try {
            $parts = [];
            do {
                $loop->tick();
                $budget = $shared->peer($loop);
                $raw = $writer->advance($budget);
                self::assertLessThanOrEqual(FreezeDispatchBudget::STEPS, $budget->usedSteps());
                self::assertLessThanOrEqual(FreezeDispatchBudget::BYTES, $budget->usedBytes());
                if ($raw !== null) {
                    $parts[] = $raw;
                }
            } while (!$writer->isFinished());
            $tail = array_pop($parts);
            self::assertStringEndsWith('}', $tail);
            if (strlen($tail) > 1) {
                $parts[] = substr($tail, 0, -1);
            }
            if (!$cancel) {
                $parts[] = '}';
            }

            $accepted = null;
            $receivedBytes = 0;
            foreach ($parts as $number => $raw) {
                $last = !$cancel && $number === array_key_last($parts);
                $input->enqueue(new PeerFreezePartDTO(1, PeerFreezePartDTO::SNAPSHOT, $number, $last, base64_encode($raw)));
                for ($turn = 0; $turn < 24 && $input->hasPendingPart(); ++$turn) {
                    $loop->tick();
                    $budget = $shared->peer($loop);
                    while ($input->hasPendingPart() && $budget->availableSteps() > 0) {
                        $before = $budget->usedSteps();
                        $accepted = $input->advance($budget);
                        if ($budget->usedSteps() === $before) {
                            break;
                        }
                    }
                    $receivedBytes += $budget->usedBytes();
                    self::assertLessThanOrEqual(FreezeDispatchBudget::STEPS, $budget->usedSteps());
                    self::assertLessThanOrEqual(FreezeDispatchBudget::BYTES, $budget->usedBytes());
                }
                self::assertFalse($input->hasPendingPart());
                if (!$last) {
                    self::assertNull($input->acceptedVersion());
                    self::assertNull($accepted);
                }
            }
            self::assertGreaterThanOrEqual(2 * (strlen($operation) + strlen($session) + strlen($issuer)) + strlen($session), $receivedBytes);
            if (!$cancel) {
                self::assertSame(1, $input->acceptedVersion());
                self::assertSame($picture->toJson(), $accepted->toJson());
                self::assertTrue($accepted->intent->target->window->admits($session));
                $proof = $accepted->intent->releases->provesRelease("f1:{$issuer}:3");
                foreach ($proof as $bytes) {
                    self::assertLessThanOrEqual(PeerFreezePartDTO::MAX_PART_BYTES, $bytes);
                }
                self::assertTrue($proof->getReturn());
                unset($accepted);
            }
            $retirement->enqueue($input->retire());
            $retiredBytes = 0;
            for ($turn = 0; $turn < 24 && !$retirement->isEmpty(); ++$turn) {
                $loop->tick();
                $budget = $shared->peer($loop);
                while (!$retirement->isEmpty()) {
                    $work = $retirement->bottom();
                    if (!$work->valid()) {
                        $retirement->dequeue();
                    } elseif ($budget->takeExact($work->current()) !== null) {
                        $work->next();
                    } else {
                        break;
                    }
                }
                $retiredBytes += $budget->usedBytes();
                self::assertLessThanOrEqual(FreezeDispatchBudget::STEPS, $budget->usedSteps());
                self::assertLessThanOrEqual(FreezeDispatchBudget::BYTES, $budget->usedBytes());
            }
            self::assertTrue($retirement->isEmpty());
            self::assertGreaterThanOrEqual(strlen($operation) + 2 * strlen($session) + 2 * strlen($issuer), $retiredBytes);
        } finally {
            $loop->close();
        }
    }

    /** A publisher that skipped a logical version needs a new session and its complete picture. */
    public function testSkippedFreezeVersionNeedsAFreshSnapshot(): void
    {
        $publisher = 'window-owner';
        $reader = 'window-reader';
        $this->network->addNode($publisher, NodeRole::Master);
        $this->network->addNode($reader, NodeRole::Slave);
        $server = $this->network->server($publisher);
        $input = new FreezeWindowInput('current-window', null, []);
        $this->network->within($publisher, static fn () => $server->retainLocalFreezeWindowInput($input));

        $pipe = $this->network->link($reader, $publisher);
        $this->network->run();
        $held = $this->session($reader, $publisher);
        $parts = $this->freezeParts($pipe, $publisher);
        $version = $parts[0]->version;
        self::assertEquals($input, $this->picture($reader, $publisher)->windowInput);

        $change = new FreezeChange(FreezeChange::KIND_WINDOW_INPUT, new FreezeWindowInput('following-window', null, []));
        $this->network->within($publisher, static fn () => $server->sendToNode(
            $reader,
            new PeerFreezePartDTO($version + 2, PeerFreezePartDTO::CHANGE, 0, true, base64_encode($change->toJson())),
        ));
        $this->network->run();
        self::assertSame(PeerSessionEndReason::TopicAdmissionRefused, $held->session->endReason());
        self::assertNull($this->network->server($reader)->freezePicture($held));

        $replacement = $this->network->link($reader, $publisher);
        $this->network->run();
        self::assertNotSame($held, $this->session($reader, $publisher));
        self::assertSame($version, $this->freezeParts($replacement, $publisher)[0]->version);
        self::assertEquals($input, $this->picture($reader, $publisher)->windowInput);
    }

    /** The acknowledged prefix admits more parts of a large change without occupying a waiting tail. */
    public function testLargeFreezeChangeContinuesOnAckWhileAnotherReaderConverges(): void
    {
        $publisher = 'window-owner';
        $reader = 'window-reader';
        $other = 'other-reader';
        $window = 8192;
        $this->network->addNode($publisher, NodeRole::Master, resendWindowBytes: $window);
        $this->network->addNode($reader, NodeRole::Slave);
        $this->network->addNode($other, NodeRole::Slave);
        $pipe = $this->network->link($reader, $publisher);
        $otherPipe = $this->network->link($other, $publisher);
        $this->network->run();

        $held = $this->session($publisher, $reader);
        $readerCopy = $this->picture($reader, $publisher);
        $baseline = $held->session->counters();
        $input = self::largeWindowInput('replacement');
        $server = $this->network->server($publisher);
        $topic = new ReflectionProperty(PeerServer::class, 'freezeTopic')->getValue($server);
        $loop = new EventLoop();
        $topic->bindDeliveryLoop($loop);
        try {
            $pipe->hold($reader);
            $this->network->within($publisher, static fn () => $server->retainLocalFreezeWindowInput($input));
            $this->drainFreezeBudget($publisher, $topic, $loop);
            $parked = $held->session->counters();
            self::assertGreaterThan($baseline->sent, $parked->sent);
            self::assertSame($baseline->acknowledged, $parked->acknowledged);
            self::assertSame($parked->sent, $held->session->admittedThrough());
            self::assertSame($readerCopy, $this->picture($reader, $publisher));
            self::assertEquals($input, $this->picture($other, $publisher)->windowInput);
            $otherParts = $this->freezeParts($otherPipe, $publisher);
            self::assertTrue(end($otherParts)->last);

            $this->network->within($publisher, $loop->tick(...));
            self::assertFalse($topic->hasDelivery());
            $this->network->run();
            self::assertEquals($parked, $held->session->counters());
            $pipe->release($reader);
            $this->network->run();
            self::assertTrue($topic->hasDelivery());
            $this->drainFreezeBudget($publisher, $topic, $loop);
            self::assertSame($held, $this->session($publisher, $reader));
            self::assertGreaterThan($parked->sent, $held->session->counters()->sent);
            self::assertSame($held->session->counters()->sent, $held->session->counters()->acknowledged);
            self::assertEquals($input, $this->picture($reader, $publisher)->windowInput);
        } finally {
            $topic->bindDeliveryLoop(null);
            $loop->close();
        }
    }

    /**
     * A busy physical writer holds one prepared part even with room in the resend window.
     *
     * @param int $limit Configured physical write-buffer ceiling
     * @param bool $fillBuffer Whether to occupy every byte of the configured buffer
     */
    #[TestWith([8192, false], 'small writer with insufficient remaining room')]
    #[TestWith([SocketConstants::MAX_AGENT_SIGNAL_BYTES, true], 'startup-valid writer with zero remaining room')]
    public function testFreezeChangeWaitsForRoomOnTheSameWriter(int $limit, bool $fillBuffer): void
    {
        $publisher = 'window-owner';
        $reader = 'window-reader';
        $other = 'other-reader';
        putenv(EnvConstants::CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES->name . '=' . $limit);
        putenv(EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES->name . '=' . (PeerSession::RESEND_LIMIT_BYTES + $limit));
        $this->network->addNode($publisher, NodeRole::Master);
        $this->network->addNode($reader, NodeRole::Slave);
        $this->network->addNode($other, NodeRole::Slave);
        $pipeCapacity = $fillBuffer ? ScriptedPeerPipe::DEFAULT_CAPACITY_BYTES : 4096;
        $pipe = $this->network->link($reader, $publisher, capacityBytes: $pipeCapacity);
        $this->network->link($other, $publisher);
        $this->network->run();
        $held = $this->session($publisher, $reader);
        $writer = $held->writer();
        $server = $this->network->server($publisher);
        $before = $held->session->counters();
        $input = self::largeWindowInput('replacement');
        $pipe->hold($publisher);
        $pingOverhead = strlen(new PeerPingDTO('')->toJson()) + 1;
        if ($fillBuffer) {
            $prefix = new PeerPingDTO(str_repeat('p', $pipeCapacity - $pingOverhead));
            $this->network->within($publisher, static fn () => $writer->sendFrame($prefix));
            $this->network->run();
        }
        $this->network->within($publisher, static function () use ($writer, $limit, $fillBuffer, $pingOverhead): void {
            $ordinary = new PeerPingDTO(str_repeat('p', 1024));
            $pings = 7;
            for ($line = 0; $line < $pings; ++$line) {
                $writer->sendFrame($ordinary);
            }
            if ($fillBuffer) {
                $padding = $limit - $pings * (strlen($ordinary->toJson()) + 1) - $pingOverhead;
                $writer->sendFrame(new PeerPingDTO(str_repeat('p', $padding)));
                self::assertFalse($writer->hasPlacementTopicWriteSpace());
            }
        });
        $this->network->run();
        self::assertTrue($writer->hasPendingWrite());

        $this->network->within($publisher, static fn () => $server->retainLocalFreezeWindowInput($input));
        $this->network->run();
        self::assertSame($writer, $held->writer());
        self::assertEquals($before, $held->session->counters());
        self::assertEquals($input, $this->picture($other, $publisher)->windowInput);

        $pipe->release($publisher);
        $this->network->run();
        self::assertSame($writer, $held->writer());
        self::assertEquals($input, $this->picture($reader, $publisher)->windowInput);
    }

    /**
     * A Stop submitted on either writer waits for the last part of the same publication.
     *
     * @param bool $firstPartSent Whether to submit the first Stop after a part has taken a position
     */
    #[TestWith([true], 'open turn with a numbered part')]
    #[TestWith([false], 'queued change with no remaining steps')]
    public function testPlacementStopFollowsTheOpenFreezeTurnAcrossWriters(bool $firstPartSent): void
    {
        $peer = $this->addParticipant(NodeRole::Slave);
        $pipe = $this->connect($peer);
        $server = $this->network->server(self::LEADER);
        $held = $this->session(self::LEADER, $peer);
        $old = $held->writer();
        $topic = new ReflectionProperty(PeerServer::class, 'freezeTopic')->getValue($server);
        $loop = new EventLoop();
        $topic->bindDeliveryLoop($loop);
        try {
            if ($firstPartSent) {
                $this->startLargeChange(self::LEADER, $pipe, $topic, $loop, 'ordering');
            } else {
                $budget = $topic->transportBudget();
                while ($budget->takeExact() !== null) {
                }
                $before = $held->session->nextPosition();
                $change = new PeerTopicChangeDTO(
                    PeerTopicName::Freeze,
                    $topic->publisher->snapshot()->version + 1,
                    new FreezeChange(FreezeChange::KIND_WINDOW_INPUT, self::largeWindowInput('ordering')),
                );
                $this->network->within(self::LEADER, static fn () => $topic->queuePublication($held, $change));
                self::assertSame($before, $held->session->nextPosition());
            }
            $parked = $held->session->nextPosition();
            $term = $this->masters[self::LEADER]->term();
            $this->network->within(self::LEADER, static fn () => $old->sendFrame(new PeerStopAgentDTO(self::AGENT, null, $term, 'old')));
            self::assertSame($parked, $held->session->nextPosition());

            $pipe->cut();
            $replacement = $this->network->link($peer, self::LEADER);
            $this->network->run();
            self::assertSame($held, $this->session(self::LEADER, $peer));
            $writer = $held->writer();
            self::assertNotSame($old, $writer);
            $parked = $held->session->nextPosition();
            $this->network->within(self::LEADER, static fn () => $writer->sendFrame(new PeerStopAgentDTO(self::AGENT, null, $term, 'new')));
            self::assertSame($parked, $held->session->nextPosition());

            $this->drainFreezeBudget(self::LEADER, $topic, $loop);
            $tail = [];
            foreach ($replacement->deliveredFrames(self::LEADER) as $line) {
                $frame = PeerDTO::fromWire($line);
                if ($frame instanceof PeerFreezePartDTO && $frame->last) {
                    $tail[] = 'last';
                } elseif ($frame instanceof PeerStopAgentDTO) {
                    $tail[] = $frame->stopId;
                }
            }
            self::assertSame(['last', 'old', 'new'], $tail);
        } finally {
            $topic->bindDeliveryLoop(null);
            $loop->close();
        }
    }

    /**
     * @param bool $end Whether the exact session ends with both requests still awaiting their turn
     * @param bool $refuseOld Whether the older Stop loses its local permission before admission
     */
    #[TestWith([false, false], 'release on the replacement writer')]
    #[TestWith([false, true], 'refuse the earlier admission')]
    #[TestWith([true, false], 'end before release')]
    public function testPlacementStopFollowsTheAcceptedStopAfterTheFinalFreezePosition(bool $end, bool $refuseOld): void
    {
        $this->requestClock = 1000;
        $executor = new FakePlacementExecutor();
        $peer = self::SLAVE;
        $this->addNode($peer, NodeRole::Slave, placementExecutor: $executor);
        $sink = $this->createStub(RtSyncSink::class);
        $sink->method('captureRtSyncReceipt')->willReturnCallback(static fn (string $node) =>
            new RtReplicaOriginMap()->captureConfirmation($node, new RtNodeSourceMap()));
        $settleRt = null;
        $sink->method('applyRemoteRtSync')->willReturnCallback(static function (
            string $node, string $type, SignalDTO $signal,
        ) use (&$settleRt): void {
            $settleRt = static fn () => RtSyncStreamSettle::settle($signal->data, true);
        });
        $this->network->within($peer, static fn () => Hilos::$cluster->registerRtSyncSink($sink));
        $server = $this->network->server(self::LEADER);
        $requests = new ReflectionProperty(PeerServer::class, 'requests')->getValue($server);
        $lastRequestId = new ReflectionProperty(PeerRequests::class, 'lastId');
        $topic = new ReflectionProperty(PeerServer::class, 'freezeTopic')->getValue($server);
        $loop = new EventLoop();
        $master = $this->bindNativeFreezeWriter($server, $topic, $loop);
        $earlierEffectRan = false;
        try {
            $pipe = $this->connect($peer);
            $this->drainFreezeBudget(self::LEADER, $topic, $loop);
            $this->drainNativeFreezeContinuations($master);
            $held = $this->session(self::LEADER, $peer);
            self::assertSame($held, $server->workingFreezeSession($peer));
            $writer = $held->writer();
            $term = $this->masters[self::LEADER]->term();
            $first = new PeerPlaceAgentDTO('render', '9', new PlacementId(self::LEADER, $term, 1));
            $second = new PeerPlaceAgentDTO('render', '10', new PlacementId(self::LEADER, $term, 2));
            $this->network->within(self::LEADER, static function () use ($server, $peer, $first, $second): void {
                foreach ([$first, $second] as $place) {
                    $server->request($peer, $place, static fn (PeerRequestOutcome $outcome) =>
                        self::assertSame(DeliveryOutcome::Done, $outcome->outcome));
                }
            });
            $this->network->run();
            self::assertSame([['render', '9'], ['render', '10']], $executor->executed);

            $this->startLargeChange(self::LEADER, $pipe, $topic, $loop, 'stop-order');
            $this->parkNativeFreezeContinuation($master, $earlierEffectRan);
            $parked = $held->session->admittedThrough();
            self::assertSame(0, $held->outgoingRtRevision());
            $old = new PeerStopAgentDTO($first->agentType, $first->agentIndex, $term, 'old', $first->placementId);
            $new = new PeerStopAgentDTO($second->agentType, $second->agentIndex, $term, 'new', $second->placementId);
            $outcomes = [];
            $ask = function (PeerStopAgentDTO $stop, ?Closure $mayAdmit = null) use ($server, $peer, &$outcomes): void {
                $this->network->within(self::LEADER, static function () use ($server, $peer, $stop, $mayAdmit, &$outcomes): void {
                    $server->request($peer, $stop, static function (PeerRequestOutcome $outcome) use ($stop, &$outcomes): void {
                        $outcomes[$stop->stopId][] = $outcome;
                    }, $mayAdmit);
                });
            };
            $ask($old, static fn (): bool => !$refuseOld);
            $oldId = $lastRequestId->getValue($requests);
            self::assertSame($parked, $held->session->admittedThrough());

            $this->drainFreezeBudget(self::LEADER, $topic, $loop);
            $last = $held->session->admittedThrough();
            self::assertSame($last, $held->session->writtenThrough());
            $numbered = $this->numberedFrames($pipe->deliveredFrames(self::LEADER));
            self::assertSame($last, end($numbered)[0]);
            self::assertSame(PeerTopicName::Freeze, end($numbered)[1]->topic);
            self::assertFalse($earlierEffectRan);
            self::assertTrue($this->nativeFreezeWorkPending($master));
            self::assertSame([], $outcomes);
            self::assertSame([], $executor->revoked);
            $incoming = $this->session($peer, self::LEADER);
            self::assertNotNull($this->picture($peer, self::LEADER));

            $pipe->cut();
            $this->network->run();
            self::assertTrue($held->writer() === null);
            $stream = $held->rtSyncStream();
            $this->network->within(self::LEADER, static fn () => $stream->send(
                new RtSyncCreatedSignalData('orders', 'row', ['body' => str_repeat('r', RtSyncStreamFrame::MAX_PART_BYTES)]), self::LEADER,
            ));
            $this->requestClock = 1100;
            $ask($new);
            $newId = $lastRequestId->getValue($requests);
            self::assertGreaterThan($oldId, $newId);
            self::assertSame($last, $held->session->admittedThrough(), 'The second Stop waits for the earlier accepted Stop');
            self::assertTrue($held->hasUnsentTurns());
            self::assertSame(1, $held->outgoingRtRevision());
            $this->requestClock = 1200;

            $replacement = $this->network->link($peer, self::LEADER);
            $this->network->run();
            self::assertSame($held, $server->workingFreezeSession($peer));
            self::assertNotSame($writer, $held->writer());
            self::assertSame($last, $held->session->admittedThrough());
            self::assertFalse($earlierEffectRan);

            $probe = new PeerPingDTO('while-stop-waits');
            $this->network->within($peer, fn () => $this->session($peer, self::LEADER)->writer()->sendFrame($probe));
            $this->network->run();
            self::assertEquals([new PeerPongDTO($probe->nonce)], array_values(array_filter(
                array_map(PeerDTO::fromWire(...), $replacement->deliveredFrames(self::LEADER)),
                static fn (PeerDTO $frame): bool => $frame instanceof PeerPongDTO && $frame->nonce === $probe->nonce,
            )));
            self::assertSame($last, $held->session->admittedThrough());
            self::assertSame($last, $held->session->counters()->acknowledged);

            if ($end) {
                $this->network->within(self::LEADER, static fn () => $held->session->end(PeerSessionEndReason::PeerEnded));
            } elseif (!$refuseOld) {
                $zero = new RtWorkBudget(0);
                self::assertTrue($this->network->within(self::LEADER, static fn () => $stream->pump($zero)));
                self::assertSame(0, $zero->usedSteps());
                self::assertSame($last, $held->session->admittedThrough());
                self::assertTrue($stream->hasPeerFreezeFollowers());

                $one = new RtWorkBudget(1);
                self::assertTrue($this->network->within(self::LEADER, static fn () => $stream->pump($one)));
                self::assertSame(1, $one->usedSteps());
                self::assertSame($last + 1, $held->session->admittedThrough());
                $this->network->run();
                self::assertSame([['render', '9']], $executor->revoked);
            }
            if (!$end) {
                $replacement->hold($peer);
            }
            $this->drainNativeFreezeContinuations($master);
            self::assertTrue($earlierEffectRan);
            self::assertFalse($stream->hasPeerFreezeFollowers());
            if ($end) {
                self::assertSame($last, $held->session->admittedThrough());
                self::assertSame([], $executor->revoked);
                self::assertEquals([
                    'old' => [new PeerRequestOutcome(DeliveryOutcome::NotDelivered)],
                    'new' => [new PeerRequestOutcome(DeliveryOutcome::NotDelivered)],
                ], $outcomes);
                return;
            }

            self::assertTrue($stream->isWriting());
            self::assertNull($settleRt);
            self::assertSame(0, $incoming->rtSyncStream()->incomingCompletedThrough());
            self::assertSame($refuseOld ? [] : [['render', '9']], $executor->revoked);
            $stops = [];
            foreach ($replacement->deliveredFrames(self::LEADER) as $line) {
                $frame = PeerDTO::fromWire($line);
                if ($frame instanceof PeerStopAgentDTO) {
                    $wire = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                    $stops[] = [$frame->stopId, $wire[PeerSessionWire::FIELD_SEQUENCE], $wire[PeerSessionWire::FIELD_AFTER],
                        $wire[PeerRequestWire::FIELD_REQUEST_ID], $wire[PeerRequestWire::FIELD_DEADLINE_AT_MS]];
                }
            }
            $deadline = PeerFrameDelivery::DEFAULT_REQUEST_DEADLINE_MS;
            self::assertSame($refuseOld ? [['new', $last + 1, 1, $newId, 1100 + $deadline]]
                : [['old', $last + 1, 0, $oldId, 1000 + $deadline], ['new', $last + 2, 1, $newId, 1100 + $deadline]], $stops);
            $received = end($stops)[1];
            self::assertGreaterThanOrEqual($received, $incoming->session->receivedThrough());
            self::assertGreaterThanOrEqual($received, $held->session->writtenThrough());

            $replacement->release($peer);
            $this->network->run();
            $this->drainNativeFreezeContinuations($master);
            self::assertTrue($held->session->hasReceipt($received));
            self::assertNotNull($settleRt);
            self::assertSame(0, $incoming->rtSyncStream()->incomingCompletedThrough());
            $this->network->within($peer, $settleRt);
            $this->network->run();
            $this->drainNativeFreezeContinuations($master);
            self::assertSame(1, $incoming->rtSyncStream()->incomingCompletedThrough());
            self::assertFalse($held->hasUnsentTurns());
            self::assertSame($refuseOld ? [['render', '10']] : [['render', '9'], ['render', '10']], $executor->revoked);
            self::assertEquals([
                'old' => [$refuseOld ? new PeerRequestOutcome(DeliveryOutcome::NotDelivered)
                    : new PeerRequestOutcome(DeliveryOutcome::Done, reply: $old->stoppedStatus())],
                'new' => [new PeerRequestOutcome(DeliveryOutcome::Done, reply: $new->stoppedStatus())],
            ], $outcomes);
        } finally {
            $this->unbindNativeFreezeWriter($server, $topic, $loop, $master);
        }
    }

    #[TestWith([false], 'same writer preserves both signal deliveries')]
    #[TestWith([true], 'cut retires the unconfirmed offer')]
    public function testAddressedSignalsFollowAnAcceptedFreezeStop(bool $cut): void
    {
        $executor = new FakePlacementExecutor();
        $peer = self::SLAVE;
        $this->addNode($peer, NodeRole::Slave, placementExecutor: $executor);
        $server = $this->network->server(self::LEADER);
        $topic = new ReflectionProperty(PeerServer::class, 'freezeTopic')->getValue($server);
        $loop = new EventLoop();
        $master = $this->bindNativeFreezeWriter($server, $topic, $loop);
        $seen = [];
        $sink = $this->createStub(AgentSignalSink::class);
        $sink->method('deliverSignalToAgent')->willReturnCallback(static function (
            string $agentType, ?string $agentIndex, SignalDTO $signal, bool $relayed, bool $linked, ?PeerRequestReply $reply,
        ) use ($executor, &$seen): void {
            $seen[] = [$signal->signalName->getName(), $executor->revoked];
            $reply?->done();
        });
        $this->network->within($peer, static fn () => Hilos::$cluster->registerAgentSignalSink($sink));
        try {
            $pipe = $this->connect($peer);
            $this->drainFreezeBudget(self::LEADER, $topic, $loop);
            $this->drainNativeFreezeContinuations($master);
            $held = $this->session(self::LEADER, $peer);
            $term = $this->masters[self::LEADER]->term();
            $place = new PeerPlaceAgentDTO('render', '9', new PlacementId(self::LEADER, $term, 1));
            $this->network->within(self::LEADER, static fn () => $server->request($peer, $place, static fn () => null));
            $this->network->run();
            self::assertSame([['render', '9']], $executor->executed);

            $this->startLargeChange(self::LEADER, $pipe, $topic, $loop, 'stop-before-signals');
            $earlierEffectRan = false;
            $this->parkNativeFreezeContinuation($master, $earlierEffectRan);
            $stop = new PeerStopAgentDTO($place->agentType, $place->agentIndex, $term, 'before-addressed-signals', $place->placementId);
            $stopOutcomes = $signalOutcomes = [];
            $signal = static fn (string $name, SignalDelivery $delivery): SignalDTO => new SignalDTO(
                new SignalSource(SignalSource::AGENT, 'sender'), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                new SignalName($name), new SignalData(), [SignalDelivery::META_KEY => $delivery->value],
            );
            $before = $held->session->nextPosition();
            $this->network->within(self::LEADER, static function () use (
                $server, $peer, $stop, $signal, &$stopOutcomes, &$signalOutcomes,
            ): void {
                $server->request($peer, $stop, static function (PeerRequestOutcome $outcome) use (&$stopOutcomes): void {
                    $stopOutcomes[] = $outcome->outcome;
                });
                self::assertTrue($server->sendSignalToNode($peer, 'render', '9', $signal('unconfirmed A', SignalDelivery::Unconfirmed)));
                self::assertTrue($server->sendSignalToNode($peer, 'render', '9', $signal('confirmed A', SignalDelivery::Confirmed),
                    onOutcome: static function (PeerRequestOutcome $outcome) use (&$signalOutcomes): void {
                        $signalOutcomes[] = $outcome->outcome;
                    }));
                self::assertTrue($server->sendSignalToNode($peer, 'render', '10', $signal('independent B', SignalDelivery::Unconfirmed)));
            });
            $this->network->run();
            self::assertSame($before, $held->session->nextPosition());
            self::assertSame([['independent B', []]], $seen);

            if ($cut) {
                $pipe->cut();
                $pipe = $this->network->link($peer, self::LEADER);
                $this->network->run();
                self::assertSame($held, $this->session(self::LEADER, $peer));
            }
            $this->drainFreezeBudget(self::LEADER, $topic, $loop);
            $last = $held->session->admittedThrough();
            $this->drainNativeFreezeContinuations($master);
            self::assertTrue($earlierEffectRan);
            $numbered = $this->numberedFrames($pipe->deliveredFrames(self::LEADER));
            $orders = array_values(array_filter($numbered, static fn (array $entry): bool =>
                $entry[1] instanceof PeerStopAgentDTO || $entry[1] instanceof PeerSignalDTO));
            self::assertSame([$last + 1, $last + 2], array_column($orders, 0));
            self::assertEquals($stop, $orders[0][1]);
            self::assertSame('confirmed A', $orders[1][1]->signal->signalName->getName());
            $expected = [['independent B', []]];
            if (!$cut) {
                $expected[] = ['unconfirmed A', [['render', '9']]];
            }
            $expected[] = ['confirmed A', [['render', '9']]];
            self::assertSame($expected, $seen);
            self::assertSame([DeliveryOutcome::Done], $stopOutcomes);
            self::assertSame([DeliveryOutcome::Done], $signalOutcomes);
        } finally {
            $this->unbindNativeFreezeWriter($server, $topic, $loop, $master);
        }
    }

    /** @param string $stage Owner of the action when the destination session ends */
    #[TestWith(['freeze'])]
    #[TestWith(['ready'])]
    #[TestWith(['hosted'])]
    #[TestWith(['offered'])]
    #[TestWith(['reentrant end'])]
    #[TestWith(['without permission'])]
    #[TestWith(['multiple destinations'])]
    #[TestWith(['terminal master'])]
    public function testAddressedBrowserActionRefusesOnlyBeforeItsWriterTakesIt(string $stage): void
    {
        $peer = self::SLAVE;
        $executor = new FakePlacementExecutor();
        $this->addNode($peer, NodeRole::Slave, placementExecutor: $executor);
        $server = $this->network->server(self::LEADER);
        $topic = new ReflectionProperty(PeerServer::class, 'freezeTopic')->getValue($server);
        $cleanup = new ReflectionProperty(PeerServer::class, 'peerCleanup')->getValue($server);
        $loop = new EventLoop();
        $master = $this->bindNativeFreezeWriter($server, $topic, $loop);
        $this->network->registerMaster(self::LEADER, $master);
        $author = $server->registerPlacementTopic(PeerTopicName::HostedAgents, new HostedAgentsPicture([], null), static function (): void {});
        $acceptKey = ClusterAcceptKey::compose(self::WITNESS, str_repeat('a', ClusterAcceptKey::RANDOM_LENGTH));
        $origin = $this->session(self::LEADER, self::WITNESS);
        $actionRefusals = new ReflectionProperty(PeerNodeSession::class, 'actionRefusals')->getValue($origin);
        $answers = $seen = [];
        $browser = $this->createStub(ClientSignalSink::class);
        $browser->method('deliverSignalToClient')->willReturnCallback(static function (string $key, SignalDTO $signal) use (&$answers): void {
            $answers[] = [$key, $signal->signalName->getName(), $signal->data->data->action, $signal->data->data->requestId];
        });
        $sink = $this->createStub(AgentSignalSink::class);
        $sink->method('deliverSignalToAgent')->willReturnCallback(static function (
            string $type, ?string $index, SignalDTO $signal,
        ) use (&$seen): void {
            $seen[] = [$type, $index, $signal->data->requestId];
        });
        $this->network->within(self::WITNESS, static fn () => Hilos::$cluster->registerClientSignalSink($browser));
        $this->network->within($peer, static fn () => Hilos::$cluster->registerAgentSignalSink($sink));
        try {
            $pipe = $this->connect($peer);
            $this->drainFreezeBudget(self::LEADER, $topic, $loop);
            $this->drainNativeFreezeContinuations($master);
            $held = $this->session(self::LEADER, $peer);
            $term = $this->masters[self::LEADER]->term();
            $place = new PeerPlaceAgentDTO('render', '9', new PlacementId(self::LEADER, $term, 1));
            $this->network->within(self::LEADER, static fn () => $server->request($peer, $place, static fn () => null));
            $this->network->run();
            self::assertSame([['render', '9']], $executor->executed);

            $entry = new PeerPlacedAgentEntry($place->agentType, $place->agentIndex);
            $key = PeerLink::orderAgentId($entry->agentType, $entry->agentIndex);
            $publication = $stage === 'hosted' ? $this->network->within(self::LEADER, static fn () => $server->captureBroadcastDelivery(
                static fn () => $author->publish(new HostedAgentsChange($entry), [$key]),
            )) : null;
            $this->startLargeChange(self::LEADER, $pipe, $topic, $loop, 'stop-before-action');
            $earlierEffectRan = false;
            $this->parkNativeFreezeContinuation($master, $earlierEffectRan);
            $last = $held->session->admittedThrough();
            $stop = new PeerStopAgentDTO($place->agentType, $place->agentIndex, $term, 'before-action', $place->placementId);
            $this->network->within(self::LEADER, static fn () => $server->request($peer, $stop, static fn () => null));
            if ($stage === 'freeze') {
                for ($i = 0; $i <= PeerCleanup::STEPS_PER_TURN; ++$i) {
                    $held->writeAfterFreezePublication(static function (): void {}, [$key], false);
                }
            }
            $forwarded = [];
            $relay = $this->createStub(AgentSignalSink::class);
            $relay->method('deliverSignalToAgent')->willReturnCallback(static function (
                string $type, ?string $index, SignalDTO $signal,
            ) use ($server, $held, $peer, $stage, &$forwarded): void {
                if ($index !== '9') {
                    $forwarded[] = [$index, $signal->data->requestId];
                    return;
                }
                $source = $signal->signalSource;
                $forwarded[] = [$index, $source instanceof PeerActionRequestSource ? $source->origin : null];
                $mayAdmit = $stage === 'reentrant end' ? static function () use ($held): bool {
                    $held->session->end(PeerSessionEndReason::Left);
                    return true;
                } : null;
                $forwarded[] = $server->sendSignalToNode($peer, $type, $index, $signal, placementRecoveryRelay: true, mayAdmit: $mayAdmit);
            });
            $this->network->within(self::LEADER, static fn () => Hilos::$cluster->registerAgentSignalSink($relay));
            $requests = new ReflectionProperty(PeerServer::class, 'requests')->getValue($server);
            $lastRequestId = new ReflectionProperty(PeerRequests::class, 'lastId');
            $stopRequestId = $lastRequestId->getValue($requests);
            $source = new ActionRequestSource(new SignalSource(SignalSource::WEBSOCKET));
            $allowed = !in_array($stage, ['without permission', 'multiple destinations'], true);
            if ($allowed) {
                $source->allowRefusal();
            }
            $action = new WebSocketActionSignalDTO($acceptKey, 'refresh', requestId: 'original-action');
            $signal = new SignalDTO($source, new SignalType(SignalTypeConstants::ACTION), new SignalName($action->action), $action);
            $browserServer = $this->network->server(self::WITNESS);
            $this->network->within(self::WITNESS, static function () use ($browserServer, $place, $signal, $stage): void {
                self::assertTrue($browserServer->sendSignalToNode(self::LEADER, $place->agentType, $place->agentIndex, $signal));
                if ($stage === 'multiple destinations') {
                    self::assertTrue($browserServer->sendSignalToNode(self::LEADER, $place->agentType, '10', $signal));
                }
            });
            $this->network->run();
            $expected = [['9', $allowed ? $origin : null], true];
            if ($stage === 'multiple destinations') {
                $expected[] = ['10', $action->requestId];
            }
            self::assertSame($expected, $forwarded);
            self::assertSame($stopRequestId, $lastRequestId->getValue($requests));
            self::assertSame($last, $held->session->admittedThrough());
            self::assertTrue($held->rtSyncStream()->hasPeerFreezeFollowers());
            self::assertSame([], $answers);

            if ($stage === 'ready') {
                $this->drainFreezeBudget(self::LEADER, $topic, $loop);
                $last = $held->session->admittedThrough() + 1;
                $stream = $held->rtSyncStream();
                $this->network->within(self::LEADER, static fn () => $stream->pump(new RtWorkBudget(1)));
                $ready = new ReflectionProperty(RtSyncStreamChannel::class, 'readyPeerFollowers');
                self::assertCount(1, $ready->getValue($stream)->bottom());
            }
            if (in_array($stage, ['hosted', 'offered', 'reentrant end'], true)) {
                $this->drainFreezeBudget(self::LEADER, $topic, $loop);
                $last = $held->session->admittedThrough();
                $this->drainNativeFreezeContinuations($master);
                self::assertTrue($earlierEffectRan);
                self::assertFalse($held->rtSyncStream()->hasPeerFreezeFollowers());
                if ($stage === 'hosted') {
                    $dependents = new ReflectionProperty(PeerPlacementTopicSession::class, 'dependents');
                    self::assertCount(2, $dependents->getValue($held->placementTopic(PeerTopicName::HostedAgents)));
                } else {
                    $last += $stage === 'offered' ? 2 : 1;
                }
            }
            self::assertSame($last, $held->session->admittedThrough());
            if ($stage === 'terminal master') {
                $this->network->within(self::LEADER, $server->finishPeerCleanup(...));
            } elseif ($held->session->endReason() === null) {
                $this->network->within(self::LEADER, static fn () => $held->session->end(PeerSessionEndReason::Left));
            }
            self::assertFalse($held->hasUnsentTurns());
            if ($stage === 'freeze') {
                self::assertTrue($cleanup->hasPending());
                self::assertNull($this->network->within(self::LEADER, $cleanup->runPortion(...)));
                self::assertTrue($cleanup->hasPending());
                self::assertCount(0, $actionRefusals);
            }
            for ($round = 0; $round < ScriptedPeerNetwork::MAX_ROUNDS && $cleanup->hasPending(); ++$round) {
                self::assertNull($this->network->within(self::LEADER, $cleanup->runPortion(...)));
            }
            self::assertFalse($cleanup->hasPending());
            $this->drainNativeFreezeContinuations($master);
            self::assertCount(0, $actionRefusals);
            if ($publication !== null) {
                $this->network->within(self::LEADER, static function () use ($publication): void {
                    foreach ($publication as $_) {
                    }
                });
            }
            $this->network->run();
            $sent = array_values(array_filter($this->numberedFrames($pipe->deliveredFrames(self::LEADER)),
                static fn (array $frame): bool => $frame[1] instanceof PeerSignalDTO));
            if ($stage === 'offered') {
                self::assertCount(1, $sent);
                self::assertSame($last, $sent[0][0]);
                self::assertEquals($action, $sent[0][1]->signal->data);
                self::assertSame($last, $held->session->writtenThrough());
            } else {
                self::assertSame([], $sent);
            }
            self::assertSame($stage === 'offered' ? [['render', '9', $action->requestId]] : [], $seen);
            $refused = in_array($stage, ['freeze', 'ready', 'hosted', 'reentrant end'], true);
            self::assertSame($refused ? [[$acceptKey, SignalConstants::ACTION_ERROR, $action->action, $action->requestId]] : [], $answers);
        } finally {
            $this->unbindNativeFreezeWriter($server, $topic, $loop, $master);
        }
    }

    /** A repeat enable can use the installed closed target during an unrelated incomplete change. */
    public function testRepeatEnableUsesClosedTargetWhileWindowInputIsIncomplete(): void
    {
        $peer = $this->addParticipant(NodeRole::Slave);
        $this->initiator = $peer;
        $pipe = $this->connect($peer);
        $generation = $this->enable(direct: true);
        $server = $this->network->server(self::LEADER);
        $topic = new ReflectionProperty(PeerServer::class, 'freezeTopic')->getValue($server);
        $loop = new EventLoop();
        $topic->bindDeliveryLoop($loop);
        try {
            $this->startLargeChange(self::LEADER, $pipe, $topic, $loop, $generation);
            $before = $this->picture($peer, self::LEADER);
            self::assertSame($generation, $this->enable(direct: true));
            self::assertSame($before, $this->picture($peer, self::LEADER));
            $this->assertEffect($peer, 'notifyInitiatorReady', 2);
            $this->drainFreezeBudget(self::LEADER, $topic, $loop);
            $this->assertEffect($peer, 'notifyInitiatorReady', 2);
        } finally {
            $topic->bindDeliveryLoop(null);
            $loop->close();
        }
    }

    /** @param bool $replaceSession Whether the request loses its exact authority while comparing */
    #[TestWith([false], 'same authority')]
    #[TestWith([true], 'new authority session')]
    public function testRepeatDirectEnableRelaysReadyAcrossLongProgressVersions(bool $replaceSession): void
    {
        $peer = $this->addParticipant(NodeRole::Slave);
        $this->initiator = $peer;
        $pipe = $this->connect($peer);
        $leader = $this->modes[self::LEADER];
        $follower = $this->modes[$peer];
        $generation = str_repeat('generation-', intdiv(FreezeDispatchBudget::BYTES, 8));
        $operation = 'restore';
        $freeze = new ProtectedModeQuiesceData($operation, self::AGENT, null, $peer, self::INITIATOR_HASH, $generation);
        $this->network->within(self::LEADER, function () use ($leader, $freeze, $peer): void {
            $row = Hilos::$rt->hilosProtectedModeRuntime;
            $row->actions->enterVerificationWindow($freeze, 'accept-key');
            // Seed an already closed direct round carrying an inherited opaque generation.
            new ReflectionProperty($leader, 'activeFreeze')->setValue($leader, $freeze);
            new ReflectionProperty($leader, 'active')->setValue($leader, true);
            $target = new FreezeTarget(ProtectedModeRuntime::PHASE_VERIFYING, ProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW,
                true, [self::LEADER, $peer], $freeze, new FreezeWindow([], [], null));
            $intent = new FreezeIntent($this->network->server(self::LEADER)->freezeTerm(), $target, []);
            new ReflectionMethod($leader, 'publishIntent')->invoke($leader, $intent);
        });
        $this->settle();
        self::assertSame($generation, $this->row($peer)->freezeId);
        $epoch = $this->row($peer)->progressEpoch;
        self::assertNotNull($epoch);

        $loop = new EventLoop();
        $this->heldFreezeNode = $peer;
        $publishProgress = function () use ($peer, $generation, $epoch): void {
            $this->ask($peer, static function (ClusterProtectedMode $mode) use ($generation, $epoch): void {
                $mode->requestProgress(new ProtectedModeProgressSignalData(self::AGENT, null, $generation, $epoch));
            });
        };
        try {
            $initial = $this->picture($peer, self::LEADER)->intent;
            $publishProgress();
            $first = $this->picture($peer, self::LEADER)->intent;
            self::assertNotSame($initial->target->preparedDescriptor, $first->target->preparedDescriptor);
            $before = count($pipe->deliveredFrames(self::LEADER));
            $this->issueEnable(direct: true, operation: $operation);
            $this->settle();
            $frames = array_slice($pipe->deliveredFrames(self::LEADER), $before);
            self::assertCount(1, $this->readyOutcomes($frames));
            self::assertSame($first, $this->picture($peer, self::LEADER)->intent);
            $this->assertEffect($peer, 'notifyInitiatorReady', 0);

            $publishProgress();
            $last = $this->picture($peer, self::LEADER)->intent;
            self::assertNotSame($first->target->preparedDescriptor, $last->target->preparedDescriptor);
            self::assertNotEquals($first->target->progressSeen, $last->target->progressSeen);
            $follower->attachSlaveSyncEventLoop($loop);
            $drive = function () use ($peer, $follower, $loop): int {
                $loop->tick();
                $budget = new RtWorkBudget(5, FreezeDispatchBudget::BYTES);
                $this->network->within($peer, fn () => $follower->dispatchSlaveSyncReady($this->now, $budget));
                self::assertLessThanOrEqual(5, $budget->usedSteps());
                self::assertLessThanOrEqual(FreezeDispatchBudget::BYTES, $budget->usedBytes());

                return $budget->usedSteps();
            };
            $compared = new ReflectionProperty($follower, 'comparedDescriptor');
            for ($turn = 0; $turn < 128 && $compared->getValue($follower) !== $first->target->preparedDescriptor; ++$turn) {
                self::assertGreaterThan(0, $drive());
            }
            self::assertSame($first->target->preparedDescriptor, $compared->getValue($follower));
            $this->assertEffect($peer, 'notifyInitiatorReady', 0);
            if ($replaceSession) {
                $held = $this->session($peer, self::LEADER);
                $pipe->cut();
                $this->network->run();
                $this->expire($peer);
                $this->connect($peer);
                self::assertNotSame($held, $this->session($peer, self::LEADER));
            }
            for ($turn = 0; $turn < 128; ++$turn) {
                $drive();
            }
            $this->network->run();
            $this->assertApplied($peer, $generation, ProtectedModeRuntime::PHASE_VERIFYING, true);
            $this->assertEffect($peer, 'notifyInitiatorReady', $replaceSession ? 0 : 1);
        } finally {
            $this->heldFreezeNode = null;
            $follower->detachSlaveSyncEventLoop();
            $loop->close();
        }
    }

    /** The original freeze snapshot may be inside the unreceived suffix of a resumed session. */
    public function testUnreadFirstFreezeSnapshotReplaysWithAllWindowRights(): void
    {
        $generation = $this->enable(direct: true);
        $this->photographCircle();
        $this->sendWindowRights();
        $this->addNode(self::SLAVE, NodeRole::Slave);
        $pipe = $this->network->link(self::SLAVE, self::LEADER);
        // Welcome and membership snapshot reach the reader. The next frame is the freeze snapshot.
        $pipe->cutAfter(self::LEADER, 2);
        $this->settle();
        self::assertTrue($pipe->isCut());
        $prefix = array_map(PeerDTO::fromWire(...), $pipe->deliveredFrames(self::LEADER));
        self::assertCount(2, $prefix);
        self::assertInstanceOf(PeerWelcomeDTO::class, $prefix[0]);
        self::assertInstanceOf(PeerTopicSnapshotDTO::class, $prefix[1]);
        self::assertSame(PeerTopicName::Membership, $prefix[1]->topic);
        $held = $this->session(self::LEADER, self::SLAVE);
        self::assertNull($this->picture(self::SLAVE, self::LEADER));
        self::assertSame(ProtectedModeRuntime::PHASE_INACTIVE, $this->row(self::SLAVE)->phase);

        $resumed = $this->connect(self::SLAVE);
        self::assertSame($held, $this->session(self::LEADER, self::SLAVE));
        $frames = $this->numberedFrames($resumed->deliveredFrames(self::LEADER));
        self::assertSame(2, $frames[0][0]);
        self::assertInstanceOf(PeerTopicSnapshotDTO::class, $frames[0][1]);
        self::assertSame(PeerTopicName::Freeze, $frames[0][1]->topic);
        self::assertSame($generation, $frames[0][1]->picture->intent?->target?->descriptor->freezeId);
        self::assertInstanceOf(PeerTopicChangeDTO::class, $frames[1][1]);
        self::assertSame(PeerTopicName::Membership, $frames[1][1]->topic);
        self::assertSame([self::CIRCLE_HASH], $frames[0][1]->picture->intent->target->window->circle->sessionTokenHashes);
        self::assertSame(ProtectedModeRuntime::PHASE_VERIFYING, $this->row(self::SLAVE)->phase);
        $this->assertApplied(self::SLAVE, $generation, ProtectedModeRuntime::PHASE_VERIFYING, true);
        $row = $this->row(self::SLAVE);
        self::assertSame([self::PASS_HASH], $row->passHashes);
        self::assertSame([self::ADMITTED_HASH], $row->admittedSessionTokenHashes);
        self::assertSame(1, $row->circleNamedCount);
        self::assertSame([self::CIRCLE_HASH], $row->circleSessionTokenHashes);
        self::assertFalse($row->locksOut(self::VISITOR_KEY, self::INITIATOR_HASH));
        self::assertFalse($row->locksOut(self::VISITOR_KEY, self::ADMITTED_HASH));
        self::assertFalse($row->locksOut(self::VISITOR_KEY, self::CIRCLE_HASH));
        self::assertTrue($row->locksOut(self::VISITOR_KEY, 'unrelated-session'));
        $this->assertEffect(self::SLAVE, 'finishVerifying', 1);
        $this->assertEffect(self::SLAVE, 'catchUpLocalDatabase', 0);
        $this->assertEffect(self::SLAVE, 'notifyInitiatorReady', 0);
    }

    /**
     * @param NodeRole $role Role joining after the direct barrier closed
     * @param bool $empty Whether the worker photographed an empty circle
     * @param bool $beforePhoto Whether the fresh session joins before the leader accepts the photograph
     */
    #[TestWith([NodeRole::Master, false, true], 'master before named circle')]
    #[TestWith([NodeRole::Master, true, true], 'master before empty circle')]
    #[TestWith([NodeRole::Master, false, false], 'master after named circle')]
    #[TestWith([NodeRole::Master, true, false], 'master after empty circle')]
    #[TestWith([NodeRole::Slave, false, true], 'slave before named circle')]
    #[TestWith([NodeRole::Slave, true, true], 'slave before empty circle')]
    #[TestWith([NodeRole::Slave, false, false], 'slave after named circle')]
    #[TestWith([NodeRole::Slave, true, false], 'slave after empty circle')]
    public function testFreshDirectSessionFinishesAfterPhotograph(NodeRole $role, bool $empty, bool $beforePhoto): void
    {
        $generation = $this->enable(direct: true);
        $this->assertEffect(self::WITNESS, 'finishVerifying', 0);
        if (!$beforePhoto) {
            $this->photographCircle($empty);
        }
        $peer = $this->addParticipant($role);
        $pipe = $this->connect($peer);
        $snapshot = $this->assertFreshBootstrap($pipe, self::LEADER);
        $target = $snapshot->picture->intent->target;
        self::assertSame($generation, $target->descriptor->freezeId);
        self::assertTrue($target->barrierClosed);
        $this->assertApplied($peer, $generation, ProtectedModeRuntime::PHASE_VERIFYING, true);
        if ($beforePhoto) {
            $this->assertEffect($peer, 'finishVerifying', 0);
            self::assertSame([], $this->row($peer)->circleSessionTokenHashes);
            $this->photographCircle($empty);
        }

        $expectedHashes = $empty ? [] : [self::CIRCLE_HASH];
        $picture = $this->picture($peer, self::LEADER);
        self::assertEquals($beforePhoto ? null : $picture->intent->target->window->circle, $target->window->circle);
        self::assertSame($expectedHashes, $picture->intent->target->window->circle->sessionTokenHashes);
        self::assertSame($expectedHashes, $this->row($peer)->circleSessionTokenHashes);
        $this->assertEffect($peer, 'finishVerifying', 1);
        $this->assertEffect(self::WITNESS, 'finishVerifying', 1);
        $this->assertEffect($peer, 'notifyInitiatorReady', 0);
    }

    /** @param bool $empty Whether the snapshot carries a photograph of an empty circle */
    #[TestWith([false], 'named circle in the snapshot')]
    #[TestWith([true], 'empty circle in the snapshot')]
    public function testDirectPhotographSurvivesACutAfterTheFreshSlaveSnapshot(bool $empty): void
    {
        $generation = $this->enable(direct: true);
        $this->photographCircle($empty);
        $this->sendWindowRights();
        $this->addNode(self::SLAVE, NodeRole::Slave);
        $fresh = $this->network->link(self::SLAVE, self::LEADER);
        // Keep the handshake and bootstrap frames, then cut before later work.
        $fresh->cutAfter(self::LEADER, 4);
        $this->settle();
        self::assertTrue($fresh->isCut());
        $snapshot = $this->assertFreshBootstrap($fresh, self::LEADER);
        self::assertSame($generation, $snapshot->picture->intent->target->descriptor->freezeId);
        $held = $this->session(self::LEADER, self::SLAVE);
        self::assertSame(ProtectedModeRuntime::PHASE_VERIFYING, $this->row(self::SLAVE)->phase);
        $this->assertEffect(self::SLAVE, 'finishVerifying', 1);

        $resumed = $this->connect(self::SLAVE);
        self::assertSame($held, $this->session(self::LEADER, self::SLAVE));
        self::assertSame($empty ? 0 : 1, $snapshot->picture->intent->target->window->circle->namedCount);
        $this->assertEffect(self::SLAVE, 'finishVerifying', 1);
        $this->assertApplied(self::SLAVE, $generation, ProtectedModeRuntime::PHASE_VERIFYING, true);
        $row = $this->row(self::SLAVE);
        self::assertSame([self::PASS_HASH], $row->passHashes);
        self::assertSame([self::ADMITTED_HASH], $row->admittedSessionTokenHashes);
        self::assertSame($empty ? [] : [self::CIRCLE_HASH], $row->circleSessionTokenHashes);
    }

    #[TestWith([false, true], 'named photograph delivered')]
    #[TestWith([true, true], 'empty photograph delivered')]
    #[TestWith([true, false], 'photograph lost before the successor')]
    public function testTheElectedSuccessorPublishesOnlyAProvenDirectPhotograph(bool $empty, bool $delivered): void
    {
        $participant = $this->addParticipant(NodeRole::Master);
        $this->initiator = $delivered ? $participant : self::LEADER;
        $this->connect(self::FOLLOWER);
        $this->network->link(self::FOLLOWER, self::WITNESS);
        $this->settle();
        $generation = $this->enable(direct: true);
        $old = $this->picture(self::WITNESS, self::LEADER)->intent;
        $pipe = $this->votingPipe;
        if (!$delivered) {
            $pipe->hold(self::LEADER);
        }
        $this->photographCircle($empty);
        $pipe->cut();
        $this->settle();
        $this->expire(self::WITNESS);
        $this->network->within(self::WITNESS, function (): void {
            $this->masters[self::WITNESS]->triggerDesignatedElection();
            $this->masters[self::WITNESS]->tick(++$this->now);
        });
        $this->settle();

        self::assertTrue($this->masters[self::WITNESS]->amLeader());
        $peer = $this->addParticipant(NodeRole::Slave);
        $fresh = $this->network->link($peer, self::WITNESS);
        $this->settle();
        $intent = $this->assertFreshBootstrap($fresh, self::WITNESS)->picture->intent;
        self::assertGreaterThan($old->term, $intent->term);
        self::assertSame($generation, $intent->target->descriptor->freezeId);
        self::assertTrue($intent->target->barrierClosed);
        $hashes = $empty ? [] : [self::CIRCLE_HASH];
        if ($delivered) {
            self::assertSame($hashes, $intent->target->window->circle->sessionTokenHashes);
        } else {
            self::assertNull($intent->target->window->circle);
        }
        self::assertSame($hashes, $this->row($peer)->circleSessionTokenHashes);
        $this->assertEffect($peer, 'finishVerifying', (int)$delivered);
        $this->assertEffect(self::WITNESS, 'finishVerifying', (int)$delivered);
        $this->assertEffect($peer, 'notifyInitiatorReady', 0);
    }

    /** @param bool $restart Whether the initiator starts a new process while its disable waits */
    #[TestWith([false], 'same session with a new writer')]
    #[TestWith([true], 'new process start')]
    public function testStandingDisableFollowsItsInitiatorsSession(bool $restart): void
    {
        $peer = $this->addParticipant(NodeRole::Slave);
        $this->initiator = $peer;
        $pipe = $this->connect($peer);
        $server = $this->network->server(self::LEADER);
        $held = $this->session(self::LEADER, $peer);
        $writer = $held->writer();
        $leader = $this->modes[self::LEADER];
        $generation = str_repeat('restored-generation/', 2000);
        $loop = new EventLoop();
        $this->heldFreezeNode = self::LEADER;
        try {
            $this->network->within(self::LEADER, static function () use ($leader, $loop, $generation, $peer): void {
                Hilos::$rt->hilosProtectedModeRuntime->actions->enterVerificationWindow(
                    new ProtectedModeQuiesceData('restore', self::AGENT, null, $peer, self::INITIATOR_HASH, $generation), 'accept-key',
                );
                $leader->attachSlaveSyncEventLoop($loop);
                $leader->onBecameLeader();
            });
            $term = $this->network->within(self::LEADER, $server->freezeTerm(...));
            $this->network->within($peer, function () use ($peer): void {
                $this->modes[$peer]->requestDisable(new ProtectedModeDisableSignalData(self::AGENT, null));
                $this->session($peer, self::LEADER)->writer()->write();
            });
            $this->network->within(self::LEADER, $writer->read(...));
            self::assertContains(PeerProtectedModeDisableDTO::MESSAGE_TYPE,
                array_map(ScriptedPeerTransport::frameType(...), $pipe->deliveredFrames($peer)));
            $pending = new ReflectionProperty($leader, 'standingDisables')->getValue($leader);
            self::assertCount(1, $pending);
            self::assertSame($generation, $this->row(self::LEADER)->freezeId);

            $drive = function (int $steps) use ($leader, $loop): void {
                $loop->tick();
                $this->network->within(self::LEADER, fn () =>
                    $leader->dispatchSlaveSyncReady($this->now, new RtWorkBudget($steps, FreezeDispatchBudget::BYTES)));
            };
            $walk = new ReflectionProperty($leader, 'standingDisableWalk');
            for ($turn = 0; $turn < 256 && $walk->getValue($leader) === null; ++$turn) {
                $drive(1);
            }
            self::assertCount(1, $pending);
            self::assertNotNull($walk->getValue($leader));
            self::assertNull(new ReflectionProperty($leader, 'leaderRelease')->getValue($leader));
            self::assertSame($generation, $this->row(self::LEADER)->freezeId);

            $pipe->cut();
            $this->network->run();
            if ($restart) {
                $this->network->restart($peer, requestNowMs: fn (): int => $this->requestMs);
                $replacement = $this->network->server($peer);
                $this->network->within($peer, static fn () => new ReflectionMethod($replacement, 'onStart')->invoke($replacement));
            }
            $this->network->link($peer, self::LEADER);
            $this->network->run();
            $current = $this->session(self::LEADER, $peer);
            self::assertNotSame($writer, $current->writer());
            self::assertSame(!$restart, $current === $held);
            self::assertSame($restart ? PeerSessionEndReason::NewStart : null, $held->session->endReason());
            self::assertSame($term, $this->network->within(self::LEADER, $server->freezeTerm(...)));
            for ($turn = 0; $turn < 128; ++$turn) {
                $drive(FreezeDispatchBudget::STEPS);
                $this->network->run();
            }
            if ($restart) {
                self::assertTrue($generation === $this->row(self::LEADER)->freezeId,
                    'The existing freeze must remain installed after its initiator restarts');
                $this->assertEffect(self::LEADER, 'enterInactive', 0);
                $outcomes = [];
                $this->network->within(self::LEADER, fn () => $server->publishLeadership($term, true));
                $this->settle();
                $this->network->within($peer, function () use ($term, $peer, &$outcomes): void {
                    $source = $this->network->server($peer);
                    $destination = $source->workingFreezeSession(self::LEADER);
                    self::assertNotNull($destination);
                    self::assertSame($term, $source->freezeTerm());
                    self::assertSame(self::LEADER, $source->freezeAuthorityId());
                    $source->sendDisable(
                        $destination, $term, new ProtectedModeDisableSignalData(self::AGENT, null),
                        static function (PeerRequestOutcome $outcome) use (&$outcomes): void {
                            $outcomes[] = $outcome;
                        },
                    );
                });
                $this->network->run();
                for ($turn = 0; $turn < 128 && $this->row(self::LEADER)->freezeId !== null; ++$turn) {
                    $drive(FreezeDispatchBudget::STEPS);
                    $this->network->run();
                }
                self::assertSame([DeliveryOutcome::Done], array_column($outcomes, 'outcome'),
                    implode(', ', array_map(
                        static fn (PeerRequestOutcome $result): string => $result->reason?->value ?? $result->outcome->value, $outcomes,
                    )));
            }
            self::assertSame(ProtectedModeRuntime::PHASE_INACTIVE, $this->row(self::LEADER)->phase);
            $this->assertEffect(self::LEADER, 'enterInactive', 1);
        } finally {
            $this->heldFreezeNode = null;
            $leader->detachSlaveSyncEventLoop();
            $loop->close();
        }
    }

    #[TestWith([false, 'resume'], 'installed release survives a new writer')]
    #[TestWith([true, 'resume'], 'standing release survives a new writer')]
    #[TestWith([false, 'end'], 'installed release is withdrawn at session end')]
    #[TestWith([true, 'end'], 'standing release is withdrawn at session end')]
    #[TestWith([false, 'replace'], 'installed release accepts a new request before the next tick')]
    #[TestWith([true, 'replace'], 'standing release accepts a new request before the next tick')]
    #[TestWith([false, 'published'], 'published release keeps its pending local write')]
    public function testDisablePreparationUsesItsOriginalSession(bool $standing, string $change): void
    {
        $peer = $this->addParticipant(NodeRole::Slave);
        $this->initiator = $peer;
        $pipe = $this->connect($peer);
        $held = $this->session(self::LEADER, $peer);
        $writer = $held->writer();
        $leader = $this->modes[self::LEADER];
        $server = $this->network->server(self::LEADER);
        $term = $this->network->within(self::LEADER, $server->freezeTerm(...));
        $intent = new ReflectionProperty($leader, 'leaderIntent');
        $pending = new ReflectionProperty($leader, 'leaderRelease');
        $generation = $standing ? 'restored-generation' : $this->enable(direct: true);
        $loop = new EventLoop();
        $this->heldFreezeNode = self::LEADER;
        $leader->attachSlaveSyncEventLoop($loop);
        $requestDisable = function () use ($peer): void {
            $this->network->within($peer, fn () =>
                $this->modes[$peer]->requestDisable(new ProtectedModeDisableSignalData(self::AGENT, null)));
            $this->deliverFreezeRequestToLeader();
        };
        try {
            if ($standing) {
                $this->network->within(self::LEADER, static function () use ($leader, $generation, $peer): void {
                    Hilos::$rt->hilosProtectedModeRuntime->actions->enterVerificationWindow(
                        new ProtectedModeQuiesceData('restore', self::AGENT, null, $peer, self::INITIATOR_HASH, $generation), 'accept-key',
                    );
                    $leader->onBecameLeader();
                });
            }
            $requestDisable();
            for ($turn = 0; $turn < 64 && $pending->getValue($leader) === null; ++$turn) {
                $this->dispatchLeaderFreeze($loop, 1);
            }
            $preparation = $pending->getValue($leader);
            self::assertNotNull($preparation);
            $this->dispatchLeaderFreeze($loop, 1);
            self::assertSame($preparation, $pending->getValue($leader));
            self::assertGreaterThan(0, $preparation->preparation->current());
            self::assertFalse($intent->getValue($leader)?->allowsRelease($generation) ?? false);
            self::assertSame($generation, $this->row(self::LEADER)->freezeId);
            $this->assertEffect(self::LEADER, 'enterInactive', 0);

            if ($change === 'published') {
                for ($turn = 0; $turn < 64 && $pending->getValue($leader) !== null; ++$turn) {
                    $this->dispatchLeaderFreeze($loop, 1);
                }
                $published = $intent->getValue($leader);
                self::assertNull($published->target);
                self::assertTrue($published->allowsRelease($generation));
                self::assertSame($generation, $this->row(self::LEADER)->freezeId);
                $this->assertEffect(self::LEADER, 'enterInactive', 0);
                $this->assertEffect(self::LEADER, 'finishLift', 0);
            }

            $pipe->cut();
            $this->network->run();
            if ($change !== 'resume') {
                $stored = ProtectedModeRuntime::fromRow($this->row($peer)->toArray());
                $this->addNode($peer, NodeRole::Slave, $stored);
            }
            $this->connect($peer);
            $current = $this->session(self::LEADER, $peer);
            self::assertNotSame($writer, $current->writer());
            self::assertSame($change === 'resume', $held === $current);
            self::assertSame($change === 'resume' ? null : PeerSessionEndReason::NewStart, $held->session->endReason());
            self::assertSame($term, $this->network->within(self::LEADER, $server->freezeTerm(...)));
            if ($change === 'published') {
                self::assertSame($published, $intent->getValue($leader));
                self::assertSame($generation, $this->row(self::LEADER)->freezeId);
                $this->assertEffect(self::LEADER, 'enterInactive', 0);
            } elseif ($change === 'resume') {
                self::assertSame($preparation, $pending->getValue($leader));
            } else {
                if ($change === 'end') {
                    for ($turn = 0; $turn < 8; ++$turn) {
                        $this->dispatchLeaderFreeze($loop);
                        $this->settle();
                    }
                }
                self::assertSame($generation, $this->row(self::LEADER)->freezeId);
                self::assertSame(ProtectedModeRuntime::PHASE_VERIFYING, $this->row(self::LEADER)->phase);
                self::assertFalse($intent->getValue($leader)?->allowsRelease($generation) ?? false);
                $this->assertEffect(self::LEADER, 'enterInactive', 0);
                $this->assertEffect(self::LEADER, 'finishLift', 0);
                $requestDisable();
                self::assertNotNull($pending->getValue($leader));
                self::assertNotSame($preparation, $pending->getValue($leader));
            }
            for ($turn = 0; $turn < 64 && $this->row(self::LEADER)->freezeId !== null; ++$turn) {
                $this->dispatchLeaderFreeze($loop);
                $this->settle();
            }
            $this->dispatchLeaderFreeze($loop);
            $this->settle();
            $release = $this->picture(self::WITNESS, self::LEADER)->intent;
            self::assertNull($release->target);
            self::assertTrue($release->allowsRelease($generation));
            $releaseFrame = self::releaseFrame($generation);
            $frames = $this->numberedFrames($this->votingPipe->deliveredFrames(self::LEADER));
            self::assertCount(1, array_filter($frames, static fn (array $entry): bool => $releaseFrame($entry[1])));
            self::assertSame(ProtectedModeRuntime::PHASE_INACTIVE, $this->row(self::LEADER)->phase);
            $this->assertEffect(self::LEADER, 'enterInactive', 1);
            $this->assertEffect(self::LEADER, 'finishLift', 1);
        } finally {
            $this->heldFreezeNode = null;
            $leader->detachSlaveSyncEventLoop();
            $loop->close();
        }
    }

    #[TestWith(['direct', false], 'direct preparation follows a resumed session')]
    #[TestWith(['full', false], 'full preparation follows a resumed session')]
    #[TestWith(['repeat', false], 'repeat preparation follows a resumed session')]
    #[TestWith(['direct', true], 'direct preparation ends with the original session')]
    #[TestWith(['full', true], 'full preparation ends with the original session')]
    #[TestWith(['repeat', true], 'repeat preparation ends with the original session')]
    #[TestWith(['direct', true, true], 'direct preparation withdraws its capacity wait when the original session ends')]
    public function testEnablePreparationUsesItsOriginalSession(string $mode, bool $restart, bool $capacity = false): void
    {
        $peer = $this->addParticipant(NodeRole::Slave);
        $this->initiator = $peer;
        $pipe = $this->connect($peer);
        $held = $this->session(self::LEADER, $peer);
        $writer = $held->writer();
        $direct = $mode === 'direct';
        $repeat = $mode === 'repeat';
        if ($repeat) {
            $previous = $this->enable();
            $this->stop(self::LEADER, self::WITNESS, $peer);
            $this->ask($peer, fn (ClusterProtectedMode $mode) =>
                $mode->requestVerify(new ProtectedModeVerifySignalData(self::AGENT, null, $previous)));
            $this->resume(self::LEADER, self::WITNESS, $peer);
            $this->sendWindowRights();
            $this->photographCircle();
        }
        $row = $this->row(self::LEADER);
        $from = $row->freezeId;
        $phase = $repeat ? ProtectedModeRuntime::PHASE_VERIFYING : ProtectedModeRuntime::PHASE_INACTIVE;
        self::assertSame($phase, $row->phase);
        $original = $row->toArray();
        $server = $this->network->server(self::LEADER);
        $term = $this->network->within(self::LEADER, $server->freezeTerm(...));
        $leader = $this->modes[self::LEADER];
        $pending = new ReflectionProperty($leader, 'leaderRound');
        $ready = new ReflectionProperty($leader, 'readySession');
        $intent = new ReflectionProperty($leader, 'leaderIntent');
        $published = $intent->getValue($leader);
        $loop = new EventLoop();
        $this->heldFreezeNode = self::LEADER;
        $leader->attachSlaveSyncEventLoop($loop);
        $waits = new ReflectionProperty($leader, 'rtWaits')->getValue($leader);
        $capacityWaits = new ReflectionProperty($this->leaderRtWork, 'rtCapacityWaiters');
        try {
            $this->issueEnable($direct);
            $this->deliverFreezeRequestToLeader();
            $round = $pending->getValue($leader);
            self::assertNotNull($round);
            self::assertSame($held, $ready->getValue($leader));
            $this->dispatchLeaderFreeze($loop, 1);
            self::assertSame($round, $pending->getValue($leader));
            self::assertSame($published, $intent->getValue($leader));
            self::assertSame($original, $row->toArray());

            if ($capacity) {
                $this->leaderRtWork->bind($loop);
                $fifo = new RtOrdinaryQueue(RtRowArena::process(), maxOperations: 1);
                $reservation = $fifo->reserve(1);
                RtOrdinaryAdmission::bindSourceQueue($fifo);
                try {
                    for ($turn = 0; $turn < 64 && !isset($waits[$round]); ++$turn) {
                        $this->dispatchLeaderFreeze($loop);
                    }
                    self::assertTrue(isset($waits[$round]));
                    self::assertArrayHasKey(spl_object_id($round), $capacityWaits->getValue($this->leaderRtWork));
                    self::assertSame($original, $row->toArray());
                } finally {
                    RtOrdinaryAdmission::reset();
                }
            }

            $pipe->cut();
            $this->network->run();
            if ($restart) {
                $stored = ProtectedModeRuntime::fromRow($this->row($peer)->toArray());
                $this->addNode($peer, NodeRole::Slave, $stored);
            }
            $next = $this->connect($peer);
            $current = $this->session(self::LEADER, $peer);
            self::assertNotSame($writer, $current->writer());
            self::assertSame(!$restart, $held === $current);
            self::assertSame($restart ? PeerSessionEndReason::NewStart : null, $held->session->endReason());
            self::assertSame($term, $this->network->within(self::LEADER, $server->freezeTerm(...)));
            if ($restart) {
                self::assertNull($pending->getValue($leader));
                self::assertNull($ready->getValue($leader));
                self::assertSame($original, $row->toArray());
                self::assertSame($published, $intent->getValue($leader));
                $this->assertEffect(self::LEADER, 'enterActivating', (int)$repeat);
                $this->assertEffect(self::LEADER, 'enterVerificationWindow', (int)$capacity);
                $this->assertEffect(self::LEADER, 'enterInactive', 0);
                $this->assertEffect($peer, 'notifyInitiatorReady', 0);
                if ($capacity) {
                    self::assertFalse(isset($waits[$round]));
                    self::assertArrayNotHasKey(spl_object_id($round), $capacityWaits->getValue($this->leaderRtWork));
                    $fifo->cancel($reservation);
                }
                $this->issueEnable($direct);
                $this->deliverFreezeRequestToLeader();
                self::assertNotNull($pending->getValue($leader));
                self::assertNotSame($round, $pending->getValue($leader));
            } else {
                self::assertSame($round, $pending->getValue($leader));
            }
            self::assertSame($current, $ready->getValue($leader));
            $expected = $pending->getValue($leader)->freeze->freezeId;
            for ($turn = 0; $turn < 64 && $row->freezeId !== $expected; ++$turn) {
                $this->dispatchLeaderFreeze($loop);
                $this->settle();
            }
            self::assertNotSame($from, $row->freezeId);
            self::assertSame($expected, $row->freezeId);
            $this->assertEffect(self::LEADER, 'enterActivating', (int)$repeat + (int)!$direct);
            $this->assertEffect(self::LEADER, 'enterVerificationWindow', (int)$direct + (int)$capacity);
            if ($repeat) {
                self::assertTrue($intent->getValue($leader)->allowsRelease($from));
            }
            if (!$direct) {
                $this->stop(self::LEADER, self::WITNESS, $peer);
            }
            for ($turn = 0; $turn < 64 && $ready->getValue($leader) !== null; ++$turn) {
                $this->dispatchLeaderFreeze($loop);
                $this->settle();
            }
            $this->settle();
            self::assertSame($direct ? ProtectedModeRuntime::PHASE_VERIFYING : ProtectedModeRuntime::PHASE_ACTIVE, $row->phase);
            self::assertCount(1, $this->readyOutcomes($next->deliveredFrames(self::LEADER)));
            $this->assertEffect($peer, 'notifyInitiatorReady', $repeat && !$restart ? 2 : 1);
        } finally {
            $this->heldFreezeNode = null;
            $this->leaderRtWork->bind(null);
            $leader->detachSlaveSyncEventLoop();
            $loop->close();
        }
    }

    #[TestWith(['direct', true])]
    #[TestWith(['full', true])]
    #[TestWith(['repeat', true])]
    #[TestWith(['full', false])]
    #[TestWith(['local', true])]
    public function testClusterEnableDeadlineFollowsTheFirstWriteAcrossFreezeTurns(string $mode, bool $expireBeforeWrite): void
    {
        $local = $mode === 'local';
        $direct = $local || $mode === 'direct';
        $repeat = $mode === 'repeat';
        if ($local) {
            $this->initiator = self::LEADER;
        }
        if ($repeat) {
            $generation = $this->enable();
            $this->stop(self::LEADER, self::WITNESS);
            $this->ask(self::WITNESS, fn (ClusterProtectedMode $mode) =>
                $mode->requestVerify(new ProtectedModeVerifySignalData(self::AGENT, null, $generation)));
            $this->resume(self::LEADER, self::WITNESS);
        }
        $row = $this->row(self::LEADER);
        self::assertSame($repeat ? ProtectedModeRuntime::PHASE_VERIFYING : ProtectedModeRuntime::PHASE_INACTIVE, $row->phase);
        $leader = $this->modes[self::LEADER];
        $server = $this->network->server(self::WITNESS);
        $held = $this->session(self::WITNESS, self::LEADER);
        $term = $this->network->within(self::WITNESS, $server->freezeTerm(...));
        $data = new ProtectedModeEnableSignalData(
            'restore', 'accept-key', self::INITIATOR_HASH, self::AGENT, null, $this->initiator,
            $direct ? ProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW : ProtectedModeRuntime::ENTRY_MODE_FREEZE,
            'next-attempt',
        );
        $outcomes = [];
        $issue = function () use ($local, $leader, $server, $held, $term, $data, &$outcomes): void {
            $answer = static function (PeerRequestOutcome $outcome) use (&$outcomes): void {
                $outcomes[] = $outcome->outcome;
            };
            $deadline = $this->requestMs + 1;
            if ($local) {
                $reply = new PeerRequestReply($answer, deadlineAtMs: $deadline, nowMs: fn (): int => $this->requestMs);
                $this->network->within(self::LEADER, static fn () => $reply->handle(
                    static function (PeerRequestReply $reply) use ($leader, $data, $deadline): void {
                        $reply->defer();
                        $leader->requestEnable($data, $deadline, $reply);
                    },
                ));
                return;
            }
            $this->network->within(self::WITNESS, static function () use ($server, $held, $term, $data, $answer, $deadline): void {
                $server->sendEnable($held, $term, $data, $answer, $deadline);
            });
            $this->deliverFreezeRequestToLeader();
        };
        $loop = new EventLoop();
        $this->heldFreezeNode = self::LEADER;
        $leader->attachSlaveSyncEventLoop($loop);
        $room = false;
        try {
            if ($local) {
                $this->leaderRtWork->bind($loop);
                RtTruthSourceRegistry::registerDaemon(BackupRuntime::RT_ITEM);
                RtOrdinaryAdmission::bindSourceQueue(new RtOrdinaryQueue(RtRowArena::process(), maxOperations: 1));
                RtOrdinaryAdmission::consumeBy(static function () use (&$room): bool {
                    return $room;
                });
                $this->network->within(self::LEADER, static function (): void {
                    Hilos::$rt->mountFeatureItem(BackupRuntime::RT_ITEM, BackupRuntime::create());
                    Hilos::$rt->hilosBackupRuntime->actions->markRunning('finished-backup', BackupScope::FULL);
                });
            }
            $original = $row->toArray();
            $issue();
            if ($expireBeforeWrite) {
                if ($local) {
                    $waits = new ReflectionProperty($this->leaderRtWork, 'rtCapacityWaiters');
                    for ($turn = 0; $turn < 64 && $waits->getValue($this->leaderRtWork) === []; ++$turn) {
                        $this->dispatchLeaderFreeze($loop);
                    }
                    self::assertCount(1, $waits->getValue($this->leaderRtWork));
                } else {
                    $this->dispatchLeaderFreeze($loop, 1);
                }
                self::assertSame($original, $row->toArray());
                self::assertSame([], $outcomes);
                ++$this->requestMs;
                if ($local) {
                    $room = true;
                    RtOrdinaryAdmission::handOnCommitted();
                }
                $this->dispatchLeaderFreeze($loop);
                $this->settle();
                self::assertSame([DeliveryOutcome::Expired], $outcomes);
                self::assertSame($original, $row->toArray());
                $this->assertEffect(self::LEADER, 'enterActivating', (int)$repeat);
                $this->assertEffect(self::LEADER, 'enterVerificationWindow', (int)$local);
                $issue();
            }
            $firstPhase = $direct ? ProtectedModeRuntime::PHASE_VERIFYING : ProtectedModeRuntime::PHASE_ACTIVATING;
            for ($turn = 0; $turn < 64 && $row->freezeAttemptId !== 'next-attempt'; ++$turn) {
                $this->dispatchLeaderFreeze($loop);
                $this->settle();
            }
            self::assertSame($firstPhase, $row->phase);
            self::assertSame('next-attempt', $row->freezeAttemptId);
            if (!$direct) {
                self::assertSame($expireBeforeWrite ? [DeliveryOutcome::Expired] : [], $outcomes);
                ++$this->requestMs;
                $this->stop(self::LEADER, self::WITNESS);
            }
            for ($turn = 0; $turn < 64 && !in_array(DeliveryOutcome::Done, $outcomes, true); ++$turn) {
                $this->dispatchLeaderFreeze($loop);
                $this->settle();
            }
            self::assertSame($expireBeforeWrite ? [DeliveryOutcome::Expired, DeliveryOutcome::Done] : [DeliveryOutcome::Done], $outcomes);
            self::assertSame($direct ? ProtectedModeRuntime::PHASE_VERIFYING : ProtectedModeRuntime::PHASE_ACTIVE, $row->phase);
        } finally {
            $this->heldFreezeNode = null;
            if ($local) {
                $this->leaderRtWork->bind(null);
                RtOrdinaryAdmission::reset();
                RtTruthSourceRegistry::unregisterDaemon(BackupRuntime::RT_ITEM);
            }
            $leader->detachSlaveSyncEventLoop();
            $loop->close();
        }
    }

    #[TestWith([false, true], 'expiry during release preparation')]
    #[TestWith([true, true], 'expiry before the standing row is read')]
    #[TestWith([false, false], 'published release still owes its local effect')]
    public function testPeerDisableDeadlineFollowsTheFirstPublicationAcrossFreezeTurns(bool $standing, bool $expireBeforePublication): void
    {
        $generation = $standing ? 'restored-generation' : $this->enable(direct: true, freezeAttemptId: 'original-attempt');
        $leader = $this->modes[self::LEADER];
        $row = $this->row(self::LEADER);
        $server = $this->network->server(self::WITNESS);
        $held = $this->session(self::WITNESS, self::LEADER);
        $term = $this->network->within(self::WITNESS, $server->freezeTerm(...));
        $data = new ProtectedModeDisableSignalData(
            self::AGENT,
            null,
            'original-attempt',
            $generation,
            $standing ? ProtectedModeDisableSignalData::RELEASE_OPERATOR : ProtectedModeDisableSignalData::RELEASE_ATTEMPT,
        );
        $outcomes = [];
        $issue = function () use ($server, $held, $term, $data, &$outcomes): void {
            $this->network->within(self::WITNESS, function () use ($server, $held, $term, $data, &$outcomes): void {
                $server->sendDisable($held, $term, $data, static function (PeerRequestOutcome $outcome) use (&$outcomes): void {
                    $outcomes[] = $outcome->outcome;
                }, $this->requestMs + 1);
            });
            $this->deliverFreezeRequestToLeader();
        };
        $loop = new EventLoop();
        $this->heldFreezeNode = self::LEADER;
        $leader->attachSlaveSyncEventLoop($loop);
        $pending = new ReflectionProperty($leader, 'leaderRelease');
        $intent = new ReflectionProperty($leader, 'leaderIntent');
        try {
            if ($standing) {
                $this->network->within(self::LEADER, static function () use ($leader, $generation, $row): void {
                    $row->actions->enterVerificationWindow(
                        new ProtectedModeQuiesceData('restore', self::AGENT, null, self::WITNESS, self::INITIATOR_HASH, $generation,
                            'original-attempt'),
                        'accept-key',
                    );
                    $leader->onBecameLeader();
                });
            }
            $issue();
            self::assertSame(!$standing, $pending->getValue($leader) !== null);
            self::assertSame([], $outcomes);
            if ($expireBeforePublication) {
                ++$this->requestMs;
                for ($turn = 0; $turn < 64 && $outcomes === []; ++$turn) {
                    $this->dispatchLeaderFreeze($loop);
                    $this->settle();
                }
                self::assertSame([DeliveryOutcome::Expired], $outcomes);
                self::assertSame($generation, $row->freezeId);
                self::assertSame(ProtectedModeRuntime::PHASE_VERIFYING, $row->phase);
                self::assertFalse($intent->getValue($leader)?->allowsRelease($generation) ?? false);
                $this->assertEffect(self::LEADER, 'enterInactive', 0);
                $issue();
            }
            for ($turn = 0; $turn < 64 && $pending->getValue($leader) !== null; ++$turn) {
                $this->dispatchLeaderFreeze($loop, 1);
            }
            self::assertTrue($intent->getValue($leader)->allowsRelease($generation));
            self::assertSame($generation, $row->freezeId);
            ++$this->requestMs;
            for ($turn = 0; $turn < 64 && $row->freezeId !== null; ++$turn) {
                $this->dispatchLeaderFreeze($loop);
                $this->settle();
            }
            self::assertSame($expireBeforePublication ? [DeliveryOutcome::Expired, DeliveryOutcome::Done] : [DeliveryOutcome::Done], $outcomes);
            self::assertSame(ProtectedModeRuntime::PHASE_INACTIVE, $row->phase);
            $this->assertEffect(self::LEADER, 'enterInactive', 1);
        } finally {
            $this->heldFreezeNode = null;
            $leader->detachSlaveSyncEventLoop();
            $loop->close();
        }
    }

    public function testInstalledEnableBarrierSurvivesItsInitiatorsNewStart(): void
    {
        $peer = $this->addParticipant(NodeRole::Slave);
        $this->initiator = $peer;
        $pipe = $this->connect($peer);
        $held = $this->session(self::LEADER, $peer);
        $this->heldFreezeNode = $peer;
        $generation = $this->enable(beforeClosure: true);
        $server = $this->network->server(self::LEADER);
        $term = $this->network->within(self::LEADER, $server->freezeTerm(...));
        $opened = $this->picture(self::WITNESS, self::LEADER)->intent;
        self::assertFalse($opened->target->barrierClosed);
        self::assertSame($generation, $opened->target->descriptor->freezeId);

        $pipe->cut();
        $this->network->run();
        $stored = ProtectedModeRuntime::fromRow($this->row($peer)->toArray());
        self::assertSame(ProtectedModeRuntime::PHASE_INACTIVE, $stored->phase);
        $this->addNode($peer, NodeRole::Slave, $stored);
        $this->heldFreezeNode = null;
        $next = $this->connect($peer);
        self::assertSame(PeerSessionEndReason::NewStart, $held->session->endReason());
        self::assertSame(ProtectedModeRuntime::PHASE_ACTIVATING, $this->row($peer)->phase);
        self::assertSame($generation, $this->row($peer)->freezeId);
        $this->stop(self::LEADER, self::WITNESS, $peer);
        $closed = $this->picture(self::WITNESS, self::LEADER)->intent;
        self::assertSame($term, $closed->term);
        self::assertSame($generation, $closed->target->descriptor->freezeId);
        self::assertTrue($closed->target->barrierClosed);
        $this->assertApplied($peer, $generation, ProtectedModeRuntime::PHASE_ACTIVE, true);
        $this->assertEffect(self::LEADER, 'enterActivating', 1);
        $this->assertEffect($peer, 'notifyInitiatorReady', 0);

        $this->issueEnable(direct: false);
        $this->settle();
        $this->assertReady($peer, $next, $generation, ProtectedModeRuntime::PHASE_ACTIVE);
    }

    public function testTheElectedSuccessorKeepsACompleteReleaseBeforeInstallingItLocally(): void
    {
        $this->initiator = self::LEADER;
        $this->addParticipant(NodeRole::Master);
        $this->connect(self::FOLLOWER);
        $this->network->link(self::FOLLOWER, self::WITNESS);
        $this->settle();

        // Start from accumulated releases from earlier process issuers.
        $issuers = array_map(static fn (int $number): string => "earlier-{$number}", range(1, 76));
        $history = array_fill_keys($issuers, 3);
        $this->network->within(self::LEADER, function () use ($history): void {
            $decision = new FreezeIntent($this->network->server(self::LEADER)->freezeTerm(), null, $history);
            new ReflectionMethod(ClusterProtectedMode::class, 'rememberDecision')->invoke($this->modes[self::LEADER], $decision, null);
        });
        $generation = $this->enable(direct: true);
        $this->photographCircle(empty: true);
        $former = $this->picture(self::WITNESS, self::LEADER)->intent;
        self::assertTrue($former->target->barrierClosed);
        self::assertSame($history, $former->releasedThrough);

        $held = $this->session(self::WITNESS, self::LEADER);
        $loop = new EventLoop();
        $successor = $this->modes[self::WITNESS];
        $successor->attachSlaveSyncEventLoop($loop);
        try {
            $this->network->within(self::LEADER, fn () => $this->modes[self::LEADER]->requestDisable(
                new ProtectedModeDisableSignalData(self::AGENT, null),
            ));
            // Deliver the complete numbered publication without running the receiver's local coordinator.
            $this->network->run();
            $accepted = $this->picture(self::WITNESS, self::LEADER)->intent;
            self::assertSame($held, $this->session(self::WITNESS, self::LEADER));
            self::assertNull($accepted->target);
            self::assertTrue($accepted->allowsRelease($generation));
            $budget = new RtWorkBudget(5);
            $loop->tick();
            $this->network->within(self::WITNESS, fn () => $successor->dispatchSlaveSyncReady($this->now, $budget));
            self::assertSame(5, $budget->usedSteps());
            self::assertSame($generation, $this->row(self::WITNESS)->freezeId);
            $this->assertEffect(self::WITNESS, 'enterInactive', 0);

            $this->votingPipe->cut();
            $this->network->run();
            $this->expire(self::WITNESS);
            self::assertSame($generation, $this->row(self::WITNESS)->freezeId);

            $this->network->within(self::WITNESS, function (): void {
                $this->masters[self::WITNESS]->triggerDesignatedElection();
                $this->masters[self::WITNESS]->tick(++$this->now);
            });
            $this->network->run();
            for ($turn = 0; $turn < 16 && $this->row(self::WITNESS)->freezeId !== null; ++$turn) {
                $loop->tick();
                $this->network->within(self::WITNESS, fn () => $successor->dispatchSlaveSyncReady($this->now, new RtWorkBudget(16)));
            }
            $this->settle();
            self::assertTrue($this->masters[self::WITNESS]->amLeader());
            $result = $this->picture(self::FOLLOWER, self::WITNESS)->intent;
            self::assertGreaterThan($former->term, $result->term);
            self::assertNull($result->target);
            self::assertSame($accepted->releasedThrough, $result->releasedThrough);
            self::assertTrue($result->allowsRelease($generation));
            self::assertSame(ProtectedModeRuntime::PHASE_INACTIVE, $this->row(self::WITNESS)->phase);
            $this->assertEffect(self::WITNESS, 'finishLift', 1);
            $this->assertEffect(self::WITNESS, 'notifyInitiatorReady', 0);
        } finally {
            $successor->detachSlaveSyncEventLoop();
            $loop->close();
        }
    }

    #[TestWith([false], 'lift completed')]
    #[TestWith([true], 'lift awaits its paid local turn')]
    public function testTheFollowerKeepsAnAcceptedReleaseWhenTheNewLeaderStillHoldsTheWindow(bool $pendingLift): void
    {
        $this->initiator = self::LEADER;
        $this->addParticipant(NodeRole::Master);
        $original = $this->connect(self::FOLLOWER);
        $next = $this->network->link(self::FOLLOWER, self::WITNESS);
        $this->settle();
        $generation = $this->enable(direct: true);
        $this->photographCircle();
        $this->sendWindowRights();
        self::assertSame([self::PASS_HASH], $this->row(self::FOLLOWER)->passHashes);
        self::assertSame([self::PASS_HASH], $this->row(self::WITNESS)->passHashes);

        $loop = new EventLoop();
        $follower = $this->modes[self::FOLLOWER];
        $heldWrite = new SplQueue();
        if ($pendingLift) {
            $this->executors[self::FOLLOWER]->writeInactive = static function (?Closure $canLift, ?Closure $onApplied) use ($heldWrite): void {
                $heldWrite->enqueue([$canLift, $onApplied]);
            };
            $follower->attachSlaveSyncEventLoop($loop);
        }
        try {
            $this->votingPipe->cut();
            $this->network->run();
            $this->disable();
            $release = $this->picture(self::FOLLOWER, self::LEADER)->intent;
            self::assertNull($release->target);
            self::assertTrue($release->allowsRelease($generation));
            self::assertSame($generation, $this->row(self::WITNESS)->freezeId);
            if ($pendingLift) {
                self::assertFalse($heldWrite->isEmpty());
                self::assertSame($generation, $this->row(self::FOLLOWER)->freezeId);
                $this->assertEffect(self::FOLLOWER, 'finishLift', 0);
                $this->heldFreezeNode = self::FOLLOWER;
            } else {
                self::assertNull($this->row(self::FOLLOWER)->freezeId);
                $this->assertEffect(self::FOLLOWER, 'finishLift', 1);
            }

            $this->expire(self::WITNESS);
            $this->network->within(self::WITNESS, function (): void {
                $this->masters[self::WITNESS]->triggerDesignatedElection();
                $this->masters[self::WITNESS]->tick(++$this->now);
            });
            $this->settle();
            $this->tickConsensus();
            $this->settle();
            self::assertTrue($this->masters[self::WITNESS]->amLeader());
            self::assertSame(self::WITNESS, $this->masters[self::FOLLOWER]->leaderId());
            $inherited = $this->picture(self::FOLLOWER, self::WITNESS)->intent;
            self::assertSame($generation, $inherited->target->descriptor->freezeId);
            self::assertTrue($inherited->target->barrierClosed);
            self::assertFalse($inherited->allowsRelease($generation));

            if ($pendingLift) {
                [$retiredLift] = $heldWrite->bottom();
                $this->network->within(self::FOLLOWER, static fn () => self::assertFalse($retiredLift()));
                $this->executors[self::FOLLOWER]->writeInactive = null;
                for ($turn = 0; $turn < 64; ++$turn) {
                    $loop->tick();
                    $this->network->within(self::FOLLOWER, fn () => $follower->dispatchSlaveSyncReady($this->now, new RtWorkBudget(5)));
                }
                $this->heldFreezeNode = null;
                $follower->detachSlaveSyncEventLoop();
                $this->settle();
            }
            self::assertNull($this->row(self::FOLLOWER)->freezeId);
            self::assertSame([], $this->row(self::FOLLOWER)->passHashes);
            $this->assertEffect(self::FOLLOWER, 'finishLift', 1);
            $this->assertEffect(self::FOLLOWER, 'notifyInitiatorReady', 0);

            // The original leader learns this newer term before the follower stands for election.
            $again = $this->network->link(self::WITNESS, self::LEADER);
            $this->settle();
            self::assertFalse($this->masters[self::LEADER]->amLeader());
            $again->cut();
            $next->cut();
            $this->network->run();
            $this->network->outlast(self::FOLLOWER, self::WITNESS);
            self::assertFalse($original->isCut());
            $this->network->within(self::FOLLOWER, function (): void {
                $this->masters[self::FOLLOWER]->triggerDesignatedElection();
                $this->masters[self::FOLLOWER]->tick(++$this->now);
            });
            $this->settle();
            self::assertTrue($this->masters[self::FOLLOWER]->amLeader());
            $successor = $this->picture(self::LEADER, self::FOLLOWER)->intent;
            self::assertNull($successor->target);
            self::assertSame($release->releasedThrough, $successor->releasedThrough);
            self::assertTrue($successor->allowsRelease($generation));
        } finally {
            if ($pendingLift) {
                $this->heldFreezeNode = null;
                $follower->detachSlaveSyncEventLoop();
            }
            $loop->close();
        }
    }

    /** @param bool $release Whether the leader closes the window during the follower's roster resume */
    #[TestWith([false], 'local catch-up completes')]
    #[TestWith([true], 'window ends during wait')]
    public function testLateMasterCatchesUpToFullVerificationOnAFreshSession(bool $release): void
    {
        $generation = $this->enable();
        $this->stop(self::LEADER, self::WITNESS);
        $this->photographCircle();
        $this->ask($this->initiator, fn (ClusterProtectedMode $mode) =>
            $mode->requestVerify(new ProtectedModeVerifySignalData(self::AGENT, null, $this->row($this->initiator)->freezeId)));
        $this->resume(self::LEADER, self::WITNESS);
        $this->sendWindowRights();
        self::assertSame(ProtectedModeRuntime::PHASE_VERIFYING, $this->row(self::LEADER)->phase);

        $this->addNode(self::FOLLOWER, NodeRole::Master);
        $this->executors[self::FOLLOWER]->delayDatabase = true;
        $fresh = $this->connect(self::FOLLOWER);
        $snapshot = $this->assertFreshBootstrap($fresh, self::LEADER);
        self::assertSame($generation, $snapshot->picture->intent?->target?->descriptor->freezeId);
        self::assertSame(ProtectedModeRuntime::PHASE_VERIFYING, $snapshot->picture->intent?->target?->phase);
        self::assertSame(ProtectedModeRuntime::PHASE_ACTIVATING, $this->row(self::FOLLOWER)->phase);
        self::assertTrue($this->row(self::FOLLOWER)->locksOut(null, self::INITIATOR_HASH));
        $this->assertEffect(self::FOLLOWER, 'catchUpLocalDatabase', 0);

        $this->stop(self::FOLLOWER);
        $passes = array_map(static fn (int $number): string => "pass-{$number}", range(1, 20));
        $admissions = array_map(static fn (int $number): string => "admission-{$number}", range(1, 20));
        foreach ($passes as $index => $pass) {
            $this->ask($this->initiator, fn (ClusterProtectedMode $mode) =>
                $mode->requestPass(new ProtectedModePassSignalData(self::AGENT, null, $pass, $generation)));
            $this->ask($this->initiator, fn (ClusterProtectedMode $mode) => $mode->requestAdmit($pass, $admissions[$index]));
        }
        $this->assertEffect(self::FOLLOWER, 'catchUpLocalDatabase', 1);
        $this->assertEffect(self::FOLLOWER, 'enterVerifying', 0);
        self::assertNull($this->picture(self::LEADER, self::FOLLOWER)?->applied);
        self::assertSame([], $this->row(self::FOLLOWER)->passHashes);
        $this->completeDatabase(self::FOLLOWER);
        $this->assertEffect(self::FOLLOWER, 'enterVerifying', 1);
        $this->assertEffect(self::FOLLOWER, 'finishVerifying', 0);
        self::assertNull($this->picture(self::LEADER, self::FOLLOWER)?->applied);

        $loop = new EventLoop();
        $mode = $this->modes[self::FOLLOWER];
        $mode->attachSlaveSyncEventLoop($loop);
        try {
            $advance = fn () => $this->network->within(self::FOLLOWER, function () use ($mode, $loop): void {
                $loop->tick();
                $mode->dispatchSlaveSyncReady();
            });
            if ($release) {
                $this->network->within($this->initiator, fn () =>
                    $this->modes[$this->initiator]->requestDisable(new ProtectedModeDisableSignalData(self::AGENT, null)));
                $this->network->run();
                $advance();
                self::assertNull(new ReflectionProperty(ClusterProtectedMode::class, 'localWindowEffects')->getValue($mode));
                self::assertSame([], $this->row(self::FOLLOWER)->passHashes);
            } else {
                $this->network->within(self::FOLLOWER, $mode->onRosterResumed(...));
                $progress = fn (): int => count($this->row(self::FOLLOWER)->passHashes)
                    + count($this->row(self::FOLLOWER)->admittedSessionTokenHashes);
                $advance();
                $before = $progress();
                self::assertGreaterThan(0, $before);
                self::assertLessThan(42, $before);
                $seen = null;
                $loop->createReadyWork(static function () use (&$seen, $progress): void {
                    $seen = $progress();
                })->markReady();
                $advance();
                self::assertSame($before, $seen);
                self::assertSame(42, $progress());
            }
        } finally {
            $mode->detachSlaveSyncEventLoop();
            $loop->close();
        }
        if ($release) {
            $this->resume(self::FOLLOWER);
            $this->resume(self::FOLLOWER);
            $this->assertApplied(self::FOLLOWER, $generation, ProtectedModeRuntime::PHASE_INACTIVE, false);
            self::assertSame([], $this->row(self::FOLLOWER)->passHashes);
            self::assertSame([], $this->row(self::FOLLOWER)->admittedSessionTokenHashes);
            return;
        }
        $this->network->run();
        $this->assertEffect(self::FOLLOWER, 'finishVerifying', 1);
        $this->assertApplied(self::FOLLOWER, $generation, ProtectedModeRuntime::PHASE_VERIFYING, false);
        $row = $this->row(self::FOLLOWER);
        self::assertSame([self::PASS_HASH, ...$passes], $row->passHashes);
        self::assertSame([self::ADMITTED_HASH, ...$admissions], $row->admittedSessionTokenHashes);
        self::assertFalse($row->locksOut(self::VISITOR_KEY, self::INITIATOR_HASH));
        self::assertFalse($row->locksOut(self::VISITOR_KEY, self::ADMITTED_HASH));
        self::assertFalse($row->locksOut(self::VISITOR_KEY, self::CIRCLE_HASH));
        $this->assertEffect(self::FOLLOWER, 'notifyInitiatorReady', 0);
        $this->assertEffect(self::WITNESS, 'notifyInitiatorReady', 1);
    }

    /** A fresh process with a persisted full row waits for DB before installing a newer direct window. */
    public function testRestartedFollowerCatchesUpFromPersistedFullBeforeApplyingDirect(): void
    {
        $peer = $this->addParticipant(NodeRole::Slave);
        $pipe = $this->connect($peer);
        $generation = $this->enable();
        $this->stop(self::LEADER, self::WITNESS, $peer);
        $this->assertApplied($peer, $generation, ProtectedModeRuntime::PHASE_ACTIVE, true);
        $stored = ProtectedModeRuntime::fromRow($this->row($peer)->toArray());

        $pipe->cut();
        $this->network->run();
        $this->expire($peer);
        $this->disable();
        $this->resume(self::LEADER, self::WITNESS);
        $direct = $this->enable(direct: true);
        $this->addNode($peer, NodeRole::Slave, $stored);
        $this->executors[$peer]->delayDatabase = true;
        $fresh = $this->connect($peer);
        [$incomingPosition, $incoming] = $this->numberedFrames($fresh->deliveredFrames(self::LEADER))[1];
        self::assertSame(2, $incomingPosition);
        self::assertInstanceOf(PeerTopicSnapshotDTO::class, $incoming);
        self::assertSame(PeerTopicName::Freeze, $incoming->topic);
        $intent = $incoming->picture->intent;
        self::assertSame($direct, $intent->target->descriptor->freezeId);
        self::assertTrue($intent->allowsRelease($generation));
        [$position, $outgoing] = $this->numberedFrames($fresh->deliveredFrames($peer))[1];
        self::assertSame(2, $position);
        self::assertInstanceOf(PeerTopicSnapshotDTO::class, $outgoing);
        self::assertSame(PeerTopicName::Freeze, $outgoing->topic);
        self::assertNull($outgoing->picture->applied);
        self::assertNull($this->picture(self::LEADER, $peer)?->applied);
        self::assertSame($generation, $this->row($peer)->freezeId);
        self::assertSame(ProtectedModeRuntime::PHASE_ACTIVE, $this->row($peer)->phase);
        $this->assertEffect($peer, 'catchUpLocalDatabase', 1);
        $this->assertEffect($peer, 'importLocalFreeze', 0);

        $this->completeDatabase($peer);
        self::assertSame($direct, $this->row($peer)->freezeId);
        self::assertSame(ProtectedModeRuntime::PHASE_VERIFYING, $this->row($peer)->phase);
        $this->assertApplied($peer, $direct, ProtectedModeRuntime::PHASE_VERIFYING, true);
        $this->assertEffect($peer, 'enterActivating', 0);
        $this->assertEffect($peer, 'enterVerifying', 0);
        $this->assertEffect($peer, 'enterInactive', 0);
    }

    /**
     * @param string $id Scripted node id
     * @param NodeRole $role Cluster role announced by the new peer
     * @param ?ProtectedModeRuntime $stored Occupied row loaded by a restarted process
     * @param ?PlacementExecutor $placementExecutor Worker placement port used at slave startup
     */
    private function addNode(
        string $id, NodeRole $role, ?ProtectedModeRuntime $stored = null, ?PlacementExecutor $placementExecutor = null,
    ): void
    {
        $rt = new ClusterProtectedModeTestRtContext();
        if ($stored === null) {
            $capabilities = $placementExecutor === null ? [] : [ResourceProfile::RESOURCE_SLOTS . NodeCapacities::CAPACITY_SEPARATOR . '2'];
            $this->network->addNode($id, $role, $capabilities, rt: $rt, requestNowMs: fn (): int => $this->requestClock ?? $this->requestMs);
        } else {
            $this->network->restart($id, rt: $rt);
        }
        $this->network->within($id, function () use ($id, $role, $rt, $stored, $placementExecutor): void {
            $rt->mountFeatureRuntime([]);
            if ($stored !== null) {
                $rt->hilosProtectedModeRuntime->actions->restoreFromDisk($stored);
            }
            $server = $this->network->server($id);
            if ($role === NodeRole::Slave) {
                if ($placementExecutor !== null) {
                    Hilos::$cluster->registerPlacementExecutor($placementExecutor);
                }
                new ReflectionMethod($server, 'onStart')->invoke($server);
            }
            $executor = new FakeProtectedModeExecutor();
            $executor->applyRuntime = true;
            $executor->writeWindow = static function (ProtectedModeQuiesceData $freeze, ?string $acceptKey): void {
                Hilos::$rt->hilosProtectedModeRuntime->actions->enterVerificationWindow($freeze, $acceptKey);
            };
            $mode = new ClusterProtectedMode($id, $server, $executor, $id === self::LEADER ? $this->leaderRtWork : null);
            $server->registerProtectedMode($mode);
            $placement = $this->createStub(WorkerPlacement::class);
            $placement->method('locate')->willReturnCallback(fn () =>
                $this->initiator === $id ? AgentLocation::here() : AgentLocation::onNode($this->initiator));
            Hilos::$cluster->registerWorkerPlacement($placement);
            $this->modes[$id] = $mode;
            $this->executors[$id] = $executor;
            if ($role === NodeRole::Master) {
                $observer = $this->createStub(LeadershipObserver::class);
                $observer->method('onBecameLeader')->willReturnCallback($mode->onBecameLeader(...));
                $observer->method('onLostLeadership')->willReturnCallback($mode->onLostLeadership(...));
                $observer->method('onQuorumLost')->willReturnCallback($mode->onFreezeAuthorityLost(...));
                $consensus = PeerTestVoting::coordinator(
                    new ClusterConsensusConfig($id, [self::LEADER, self::WITNESS, self::FOLLOWER], 2, 1000, 1000, 100),
                    $server,
                    $observer,
                );
                new ReflectionProperty(PeerServer::class, 'coordinator')->setValue($server, $consensus);
                Hilos::$cluster->registerLeadership($consensus);
                $this->masters[$id] = $consensus;
            }
        });
    }

    /**
     * @param NodeRole $role Role under test
     * @return string Node id assigned to that role
     */
    private function addParticipant(NodeRole $role): string
    {
        $id = $role === NodeRole::Master ? self::FOLLOWER : self::SLAVE;
        $this->addNode($id, $role);
        return $id;
    }

    /**
     * @param string $node Dialing follower or slave
     * @return ScriptedPeerPipe Settled working pipe
     */
    private function connect(string $node): ScriptedPeerPipe
    {
        $pipe = $this->network->link($node, self::LEADER);
        $this->network->run();
        if (isset($this->masters[$node])) {
            ++$this->now;
            $this->network->within(self::LEADER, fn () => $this->masters[self::LEADER]->tick($this->now));
            $this->network->run();
            $this->tickConsensus();
            self::assertSame(self::LEADER, $this->masters[$node]->leaderId());
            self::assertTrue($this->masters[$node]->hasQuorum());
        }
        $this->settle();
        return $pipe;
    }

    /** Advance consensus on the explicit clock after membership and heartbeat delivery. */
    private function tickConsensus(): void
    {
        foreach ($this->masters as $id => $consensus) {
            $this->network->within($id, fn () => $consensus->tick($this->now));
        }
    }

    /** Drive topic and executor work until two passes produce no further delivered frames. */
    private function settle(): void
    {
        for ($round = 0; $round < ScriptedPeerNetwork::MAX_ROUNDS; ++$round) {
            $before = $this->network->journal();
            $this->network->run();
            foreach (array_keys($this->modes) as $id) {
                $this->tickFreeze($id);
            }
            $this->network->run();
            if ($this->network->journal() === $before) {
                return;
            }
        }
        self::fail('Freeze traffic did not settle on the scripted network');
    }

    /** @param string $id Node whose scan and publication turns advance */
    private function tickFreeze(string $id): void
    {
        if ($id === $this->heldFreezeNode) {
            return;
        }
        $this->network->within($id, function () use ($id): void {
            $this->modes[$id]->tickSlaveSync($this->now);
            $this->modes[$id]->tickSlaveSync($this->now);
        });
    }

    /**
     * @param EventLoop $loop Leader's ready queue
     * @param int $steps Shared freeze allowance for this turn
     */
    private function dispatchLeaderFreeze(EventLoop $loop, int $steps = FreezeDispatchBudget::STEPS): void
    {
        $loop->tick();
        $this->network->within(self::LEADER, fn () => $this->modes[self::LEADER]->dispatchSlaveSyncReady(
            $this->now, new RtWorkBudget($steps, FreezeDispatchBudget::BYTES),
        ));
    }

    /** Deliver the initiator's queued request before the leader's next duty turn. */
    private function deliverFreezeRequestToLeader(): void
    {
        $outgoing = $this->session($this->initiator, self::LEADER)->writer();
        $incoming = $this->session(self::LEADER, $this->initiator)->writer();
        $this->network->within($this->initiator, $outgoing->write(...));
        $this->network->within(self::LEADER, $incoming->read(...));
    }

    /**
     * @param string $node Process where the request originates
     * @param Closure(ClusterProtectedMode): void $request Operation to run inside that node
     */
    private function ask(string $node, Closure $request): void
    {
        $this->network->within($node, fn () => $request($this->modes[$node]));
        $this->settle();
    }

    /**
     * @param bool $direct Whether to open verification without a full stop
     * @param bool $beforeClosure Whether to stop after the followers report their first local facts
     * @param string $operation Operation carried by the target
     * @param ?string $freezeAttemptId ID carried by the enable, if any
     * @return string Generation minted for the request
     */
    private function enable(
        bool $direct = false, bool $beforeClosure = false, string $operation = 'restore', ?string $freezeAttemptId = null,
    ): string {
        $this->issueEnable($direct, $operation, $freezeAttemptId);
        if ($beforeClosure) {
            $this->network->run();
            foreach (array_keys($this->modes) as $node) {
                if ($node !== self::LEADER) {
                    $this->tickFreeze($node);
                }
            }
            $this->network->run();
        } else {
            $this->settle();
        }
        $generation = $this->row(self::LEADER)->freezeId;
        self::assertNotNull($generation);
        return $generation;
    }

    /**
     * @param bool $direct Whether to request a verification window without a full stop
     * @param string $operation Operation carried by the target
     * @param ?string $freezeAttemptId ID carried by the enable, if any
     */
    private function issueEnable(bool $direct, string $operation = 'restore', ?string $freezeAttemptId = null): void
    {
        $data = new ProtectedModeEnableSignalData(
            $operation, 'accept-key', self::INITIATOR_HASH, self::AGENT, null, $this->initiator,
            $direct ? ProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW : ProtectedModeRuntime::ENTRY_MODE_FREEZE,
            $freezeAttemptId,
        );
        $this->network->within($this->initiator, fn () => $this->modes[$this->initiator]->requestEnable($data));
    }

    /** Request explicit release from the same agent that entered. */
    private function disable(): void
    {
        $this->ask($this->initiator, fn (ClusterProtectedMode $mode) =>
            $mode->requestDisable(new ProtectedModeDisableSignalData(self::AGENT, null)));
    }

    /** @param bool $empty Whether the photograph contains no named verifiers */
    private function photographCircle(bool $empty = false): void
    {
        $photo = new ProtectedModeCircleSignalData(
            self::AGENT, null, $empty ? 0 : 1, $empty ? [] : [self::CIRCLE_HASH], $this->row($this->initiator)->freezeId,
        );
        $this->ask($this->initiator, fn (ClusterProtectedMode $mode) => $mode->requestCircle($photo));
    }

    /** Mint and spend a pass through the established window actions. */
    private function sendWindowRights(): void
    {
        $this->ask($this->initiator, fn (ClusterProtectedMode $mode) =>
            $mode->requestPass(new ProtectedModePassSignalData(self::AGENT, null, self::PASS_HASH, $this->row($this->initiator)->freezeId)));
        $this->ask($this->initiator, fn (ClusterProtectedMode $mode) => $mode->requestAdmit(self::PASS_HASH, self::ADMITTED_HASH));
    }

    /** @param string ...$nodes Nodes whose roster stop completed */
    private function stop(string ...$nodes): void
    {
        foreach ($nodes as $node) {
            $this->ask($node, $this->modes[$node]->onRosterStopped(...));
        }
    }

    /** @param string ...$nodes Nodes whose roster resume completed */
    private function resume(string ...$nodes): void
    {
        foreach ($nodes as $node) {
            $this->ask($node, $this->modes[$node]->onRosterResumed(...));
        }
    }

    /** @param string $node Node whose outstanding DB effect completes now */
    private function completeDatabase(string $node): void
    {
        self::assertCount(1, $this->executors[$node]->databaseContinuations);
        $this->ask($node, fn () => $this->executors[$node]->databaseContinuations[0](new ReHydrateVerdict(null, null, true, [])));
    }

    /** @param string $peer Other end of the session timed out at both ends */
    private function expire(string $peer): void
    {
        $held = $this->session(self::LEADER, $peer);
        $this->network->outlast(self::LEADER, $peer);
        $this->network->outlast($peer, self::LEADER);
        self::assertSame(PeerSessionEndReason::Silence, $held->session->endReason());
        self::assertNull($this->network->server(self::LEADER)->freezeSession($peer));
        $this->settle();
    }

    /**
     * Gives the returning handshake a real membership change to publish.
     *
     * @param string $peer Slave reloading its display name while disconnected
     */
    private function renameReturningSlave(string $peer): void
    {
        $this->network->within($peer, function () use ($peer): void {
            Hilos::$cluster->registry()->merge(NodeIdentity::of($peer, 'Returning slave', NodeRole::Slave, []), true, $this->now);
            $this->network->server($peer)->announceLocalNode();
        });
    }

    /**
     * @param string $node Node whose local effect is inspected
     * @return ProtectedModeView Mounted runtime row
     */
    private function row(string $node): ProtectedModeView
    {
        return $this->network->within($node, static fn () => Hilos::$rt->hilosProtectedModeRuntime);
    }

    /**
     * @param string $reader Node which holds the session
     * @param string $owner Remote endpoint
     * @return PeerNodeSession Exact logical session
     */
    private function session(string $reader, string $owner): PeerNodeSession
    {
        $held = $this->network->server($reader)->freezeSession($owner);
        self::assertNotNull($held);
        return $held;
    }

    /**
     * @param string $reader Node reading the copy
     * @param string $owner Publisher of the copy
     * @return ?FreezePicture Current copy on the exact session
     */
    private function picture(string $reader, string $owner): ?FreezePicture
    {
        return $this->network->server($reader)->freezePicture($this->session($reader, $owner));
    }

    /** @param PeerDTO $frame Complete publication rebuilt from its numbered parts */
    private static function photographedTarget(PeerDTO $frame): ?FreezeTarget
    {
        $target = match (true) {
            $frame instanceof PeerTopicSnapshotDTO && $frame->picture instanceof FreezePicture => $frame->picture->intent?->target,
            $frame instanceof PeerTopicChangeDTO && $frame->change instanceof FreezeChange
                && $frame->change->value instanceof FreezeIntent => $frame->change->value->target,
            default => null,
        };
        return $target?->window?->circle === null ? null : $target;
    }

    /** @param PeerDTO $frame Complete publication rebuilt from its numbered parts */
    private static function windowInputInFrame(PeerDTO $frame): ?FreezeWindowInput
    {
        return $frame instanceof PeerTopicChangeDTO && $frame->change instanceof FreezeChange
            && $frame->change->value instanceof FreezeWindowInput ? $frame->change->value : null;
    }

    /**
     * @param string $phase Requested intent phase
     * @param bool $closed Whether the barrier must be closed
     * @return Closure(PeerDTO): bool Selector for the exact kind and phase
     */
    private static function intentFrame(string $phase, bool $closed): Closure
    {
        return static fn (PeerDTO $frame): bool => $frame instanceof PeerTopicChangeDTO && $frame->topic === PeerTopicName::Freeze
            && $frame->change instanceof FreezeChange && $frame->change->kind === FreezeChange::KIND_INTENT
            && $frame->change->value instanceof FreezeIntent && $frame->change->value->target?->phase === $phase
            && $frame->change->value->target->barrierClosed === $closed;
    }

    /**
     * @param string $generation Released generation the intent must cover
     * @return Closure(PeerDTO): bool Selector for explicit release
     */
    private static function releaseFrame(string $generation): Closure
    {
        return static fn (PeerDTO $frame): bool => $frame instanceof PeerTopicChangeDTO && $frame->topic === PeerTopicName::Freeze
            && $frame->change instanceof FreezeChange && $frame->change->kind === FreezeChange::KIND_INTENT
            && $frame->change->value instanceof FreezeIntent && $frame->change->value->target === null
            && $frame->change->value->allowsRelease($generation);
    }

    /**
     * @param string $generation Generation the publisher actually applied
     * @param string $phase Phase whose effect completed
     * @param bool $ready Local barrier readiness of that phase
     * @return Closure(PeerDTO): bool Selector for the exact local fact
     */
    private static function appliedFrame(string $generation, string $phase, bool $ready): Closure
    {
        $fact = new FreezeApplied($generation, $phase, $ready);
        return static fn (PeerDTO $frame): bool => $frame instanceof PeerTopicChangeDTO && $frame->topic === PeerTopicName::Freeze
            && $frame->change instanceof FreezeChange && $frame->change->kind === FreezeChange::KIND_APPLIED && $frame->change->value == $fact;
    }

    /**
     * @param string $owner Node with the bound topic
     * @param FreezeTopic $topic Topic retaining the work
     * @param EventLoop $loop Existing owner FIFO
     */
    private function drainFreezeBudget(string $owner, FreezeTopic $topic, EventLoop $loop): void
    {
        $workBudget = new ReflectionProperty(FreezeTopic::class, 'workBudget')->getValue($topic);
        for ($round = 0; $round < ScriptedPeerNetwork::MAX_ROUNDS && $topic->hasDelivery(); ++$round) {
            $this->network->within($owner, $loop->tick(...));
            $budget = $workBudget->peer($loop);
            self::assertLessThanOrEqual(32, $budget->usedSteps() + $topic->syncBudget()->usedSteps());
            self::assertLessThanOrEqual(32768, $budget->usedBytes() + $topic->syncBudget()->usedBytes());
            $this->network->run();
        }
        self::assertFalse($topic->hasDelivery());
    }

    /**
     * @param PeerServer $server Publisher using the native RT wake port
     * @param FreezeTopic $topic Topic retaining the multipart write
     * @param EventLoop $loop Native loop shared by the topic and the dispatcher
     * @return DaemonManager Master that owns the continued RT work
     */
    private function bindNativeFreezeWriter(PeerServer $server, FreezeTopic $topic, EventLoop $loop): DaemonManager
    {
        $master = $this->network->within(self::LEADER, static fn () => new ReaderRepairManager());
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($master, $loop);
        $this->network->within(self::LEADER, static fn () =>
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($master));
        $server->setRtSyncStreamWake($master->wakeRtSyncStream(...));
        $topic->bindDeliveryLoop($loop);
        return $master;
    }

    /**
     * @param PeerServer $server Publisher using the native RT wake port
     * @param FreezeTopic $topic Topic retaining the multipart write
     * @param EventLoop $loop Native loop shared by the topic and the dispatcher
     * @param DaemonManager $master Master owning the RT continuations
     */
    private function unbindNativeFreezeWriter(PeerServer $server, FreezeTopic $topic, EventLoop $loop, DaemonManager $master): void
    {
        new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($master);
        $server->setRtSyncStreamWake(null);
        $topic->bindDeliveryLoop(null);
        $loop->close();
    }

    /**
     * @param DaemonManager $master Native owner of the source FIFO
     * @param bool $ran Set when dispatch visits the predecessor ahead of the RT wake
     */
    private function parkNativeFreezeContinuation(DaemonManager $master, bool &$ran): void
    {
        $work = static function () use (&$ran): Generator {
            $ran = true;
            yield;
        };
        $this->network->within(self::LEADER, static fn () =>
            new ReflectionMethod(DaemonManager::class, 'dispatchSourceWork')->invoke($master, $work, null, true));
    }

    /**
     * @param DaemonManager $master Native owner of the source FIFO
     * @return bool Whether a normal master dispatch still owes work
     */
    private function nativeFreezeWorkPending(DaemonManager $master): bool
    {
        return new ReflectionMethod(DaemonManager::class, 'hasRunnableSignalDispatch')->invoke($master);
    }

    /** @param DaemonManager $master Native owner of the source FIFO */
    private function drainNativeFreezeContinuations(DaemonManager $master): void
    {
        $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignals');
        $work = new ReflectionProperty(DaemonManager::class, 'rtWork')->getValue($master);
        for ($round = 0; $round < ScriptedPeerNetwork::MAX_ROUNDS && $this->nativeFreezeWorkPending($master); ++$round) {
            $work->beginPass();
            $this->network->within(self::LEADER, static fn () => $dispatch->invoke($master));
            $this->network->run();
        }
        self::assertFalse($this->nativeFreezeWorkPending($master));
    }

    /** @param string $name Updated local name published through ordinary membership reload */
    private function renameFreezePublisher(string $name): void
    {
        $this->network->within(self::LEADER, function () use ($name): void {
            Hilos::$cluster->registry()->merge(NodeIdentity::of(self::LEADER, $name, NodeRole::Master, []), true, $this->now);
            $this->network->server(self::LEADER)->announceLocalNode();
        });
    }

    /**
     * @param string $owner Publishing node
     * @param ScriptedPeerPipe $pipe Connection that receives the first part
     * @param FreezeTopic $topic Native owner of the unfinished version
     * @param EventLoop $loop The topic's dispatch
     * @param string $generation Window named by the replacement
     */
    private function startLargeChange(string $owner, ScriptedPeerPipe $pipe, FreezeTopic $topic, EventLoop $loop, string $generation): void
    {
        $before = count($this->freezeParts($pipe, $owner));
        $server = $this->network->server($owner);
        $this->network->within($owner, static fn () => $server->retainLocalFreezeWindowInput(self::largeWindowInput($generation)));
        for ($round = 0; $round < ScriptedPeerNetwork::MAX_ROUNDS && count($this->freezeParts($pipe, $owner)) === $before; ++$round) {
            $this->network->within($owner, $loop->tick(...));
            $this->network->run();
        }
        $parts = array_slice($this->freezeParts($pipe, $owner), $before);
        self::assertNotEmpty($parts);
        self::assertSame(PeerFreezePartDTO::CHANGE, $parts[0]->kind);
        self::assertFalse(end($parts)->last);
        self::assertTrue($topic->hasDelivery());
    }

    /**
     * @param string $generation Window reported by the peer
     * @return FreezeWindowInput Contribution that needs more than one small replay window
     */
    private static function largeWindowInput(string $generation): FreezeWindowInput
    {
        $admissions = array_map(static fn (int $number): FreezeWindowAdmission => new FreezeWindowAdmission(
            hash('sha256', "pass-{$number}"),
            hash('sha256', "session-{$number}"),
        ), range(1, 200));

        return new FreezeWindowInput($generation, null, $admissions);
    }

    /**
     * @param ScriptedPeerPipe $pipe Connection whose physical frames were read
     * @param string $sender Publisher of the freeze versions
     * @return list<PeerFreezePartDTO> Numbered freeze parts, including an incomplete version
     */
    private function freezeParts(ScriptedPeerPipe $pipe, string $sender): array
    {
        return array_values(array_filter(array_map(PeerDTO::fromWire(...), $pipe->deliveredFrames($sender)),
            static fn (PeerDTO $frame): bool => $frame instanceof PeerFreezePartDTO));
    }

    /**
     * @param list<string> $lines Complete wire lines in transport order
     * @return list<array{int, PeerDTO}> Numbered positions and decoded frames
     */
    private function numberedFrames(array $lines): array
    {
        $frames = [];
        $partial = null;
        foreach ($lines as $line) {
            $envelope = PeerSessionWire::envelopeOf(json_decode($line, true, flags: JSON_THROW_ON_ERROR), $line);
            if ($envelope?->sequence === null) {
                continue;
            }
            $frame = PeerDTO::fromWire($line);
            if ($frame instanceof PeerFreezePartDTO) {
                if ($frame->part === 0) {
                    $partial = $frame->bytes();
                } elseif ($partial !== null) {
                    $partial .= $frame->bytes();
                }
                if (!$frame->last || $partial === null) {
                    continue;
                }
                $frame = PeerFreezeWireFixture::publication($frame, $partial);
                $partial = null;
            }
            $frames[] = [$envelope->sequence, $frame];
        }
        return $frames;
    }

    /**
     * Discard the held stream at the first unread numbered frame.
     *
     * @param ScriptedPeerPipe $pipe Pipe already holding writes in this direction
     * @param string $sender Node that sent the frame
     * @param Closure(PeerDTO): bool $matches Expected unread change
     * @param int $precedingFrames Number of other unread frames before the change
     * @return list<array{int, PeerDTO}> Lost suffix
     */
    private function cutBefore(ScriptedPeerPipe $pipe, string $sender, Closure $matches, int $precedingFrames = 0): array
    {
        $held = new ReflectionProperty(ScriptedPeerTransport::class, 'held')->getValue($pipe->receiverFor($sender));
        self::assertIsString($held);
        $pending = $this->numberedFrames(explode("\n", rtrim($held, "\n")));
        self::assertArrayHasKey($precedingFrames, $pending);
        [, $frame] = $pending[$precedingFrames];
        self::assertInstanceOf(PeerTopicChangeDTO::class, $frame);
        self::assertTrue($matches($frame), $frame->toJson());
        $prefix = $pipe->deliveredFrames($sender);
        $pipe->cut();
        $this->settle();
        self::assertTrue($pipe->isCut());
        self::assertSame($prefix, $pipe->deliveredFrames($sender));
        $delivered = array_column($this->numberedFrames($prefix), 0);
        self::assertSame($pending[0][0] - 1, end($delivered));
        return $pending;
    }

    /**
     * @param PeerNodeSession $previous Session retained at the leader across the cut
     * @param string $peer Follower or slave attached to it
     * @param ScriptedPeerPipe $pipe Replacement writer
     * @param string $sender Owner of the replayed change
     * @param list<array{int, PeerDTO}> $lost Unread numbered suffix from the original writer
     */
    private function assertReplay(PeerNodeSession $previous, string $peer, ScriptedPeerPipe $pipe, string $sender, array $lost): void
    {
        self::assertSame($previous, $this->session(self::LEADER, $peer));
        $frames = $this->numberedFrames($pipe->deliveredFrames($sender));
        self::assertEquals($lost, array_slice($frames, 0, count($lost)));
        $positions = array_column($frames, 0);
        self::assertSame(range($positions[0], end($positions)), $positions);
        foreach ($frames as [, $frame]) {
            if ($frame instanceof PeerTopicSnapshotDTO) {
                self::assertNotSame(PeerTopicName::Freeze, $frame->topic);
            }
        }
    }

    /**
     * @param ScriptedPeerPipe $pipe Fresh connection
     * @param string $sender Sender whose bootstrap order is observed
     * @return PeerTopicSnapshotDTO Freeze picture sent after membership
     */
    private function assertFreshBootstrap(ScriptedPeerPipe $pipe, string $sender): PeerTopicSnapshotDTO
    {
        [[$membershipPosition, $membership], [$freezePosition, $freeze], [$changePosition, $change]]
            = $this->numberedFrames($pipe->deliveredFrames($sender));
        self::assertSame([1, 2, 3], [$membershipPosition, $freezePosition, $changePosition]);
        self::assertInstanceOf(PeerTopicSnapshotDTO::class, $membership);
        self::assertSame(PeerTopicName::Membership, $membership->topic);
        self::assertInstanceOf(PeerTopicSnapshotDTO::class, $freeze);
        self::assertSame(PeerTopicName::Freeze, $freeze->topic);
        self::assertInstanceOf(FreezePicture::class, $freeze->picture);
        self::assertInstanceOf(PeerTopicChangeDTO::class, $change);
        self::assertSame(PeerTopicName::Membership, $change->topic);
        return $freeze;
    }

    /**
     * @param string $peer Publisher of the local completion
     * @param string $generation Round whose effect completed
     * @param string $phase Applied phase expected on the peer copy
     * @param bool $ready Whether the phase is barrier-ready
     */
    private function assertApplied(string $peer, string $generation, string $phase, bool $ready): void
    {
        self::assertEquals(new FreezeApplied($generation, $phase, $ready), $this->picture(self::LEADER, $peer)?->applied);
    }

    /**
     * @param string $node Process executing the effect
     * @param string $effect Executor call under observation
     * @param int $count Exact number of occurrences
     */
    private function assertEffect(string $node, string $effect, int $count): void
    {
        self::assertCount($count, array_keys($this->executors[$node]->calls, $effect, true), "$node $effect");
    }

    /**
     * @param list<string> $frames Frames observed on the wire
     * @return list<PeerRequestOutcomeDTO> Successful enable outcomes
     */
    private function readyOutcomes(array $frames): array
    {
        return array_values(array_filter(array_column($this->numberedFrames($frames), 1),
            static fn (PeerDTO $frame): bool => $frame instanceof PeerRequestOutcomeDTO && $frame->reply instanceof PeerProtectedModeReadyDTO));
    }

    /**
     * @param list<string> $frames Frames observed on the wire
     * @return list<DeliveryRefusalReason> Request refusals sent over this hop
     */
    private function refusalReasons(array $frames): array
    {
        $refused = array_filter(array_column($this->numberedFrames($frames), 1),
            static fn (PeerDTO $frame): bool => $frame instanceof PeerRequestOutcomeDTO && $frame->outcome === DeliveryOutcome::Refused);
        return array_values(array_column($refused, 'reason'));
    }

    /**
     * @param string $peer Initiator waiting on this session
     * @param ScriptedPeerPipe $pipe Writer delivering the closure and ready
     * @param string $generation Generation ready is for
     * @param string $phase Closed phase required before ready
     */
    private function assertReady(string $peer, ScriptedPeerPipe $pipe, string $generation, string $phase): void
    {
        $closedPosition = null;
        $readyPositions = [];
        $closed = self::intentFrame($phase, true);
        foreach ($this->numberedFrames($pipe->deliveredFrames(self::LEADER)) as [$position, $frame]) {
            if ($closed($frame)) {
                self::assertSame($generation, $frame->change->value->target->descriptor->freezeId);
                $closedPosition = $position;
            }
            if ($frame instanceof PeerRequestOutcomeDTO && $frame->reply instanceof PeerProtectedModeReadyDTO) {
                self::assertSame(DeliveryOutcome::Done, $frame->outcome);
                self::assertSame($generation, $frame->reply->freezeId);
                $readyPositions[] = $position;
            }
        }
        self::assertNotNull($closedPosition);
        self::assertCount(1, $readyPositions);
        self::assertGreaterThan($closedPosition, $readyPositions[0]);
        self::assertSame($phase, $this->row($peer)->phase);
        self::assertSame($generation, $this->row($peer)->freezeId);
        $this->assertApplied($peer, $generation, $phase, true);
        $this->assertEffect($peer, 'notifyInitiatorReady', 1);
    }
}
