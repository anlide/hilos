<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\Consensus\ClusterConsensusConfig;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\LeadershipObserver;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeAdmitDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeCircleDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeEnableDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModePassDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeReadyDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeVerifyDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSyncStreamDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\DTO\PeerWelcomeDTO;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Cluster\Peer\Topic\FreezeApplied;
use Hilos\Cluster\Peer\Topic\FreezeChange;
use Hilos\Cluster\Peer\Topic\FreezeIntent;
use Hilos\Cluster\Peer\Topic\FreezePicture;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\Topic\PeerPlacementTopicSession;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Placement\AgentLocation;
use Hilos\Cluster\WorkerPlacement;
use Hilos\Constants\HilosAgentType;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Database\DTO\ReHydrateVerdict;
use Hilos\Hilos;
use Hilos\ProtectedMode\ClusterProtectedMode;
use Hilos\ProtectedMode\DTO\ProtectedModeCircleSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeDisableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeEnableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModePassSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\ProtectedMode\DTO\ProtectedModeRefreezeSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeVerifySignalData;
use Hilos\ProtectedMode\VerifierCircleSnapshot;
use Hilos\ProtectedMode\ProtectedModeRefusalCopy;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Runtime\Stream\RtSyncStreamFrame;
use Hilos\Runtime\View\Item\ProtectedModeRuntime as ProtectedModeView;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Tests\Unit\ProtectedMode\ClusterProtectedModeTestRtContext;
use Hilos\Tests\Unit\ProtectedMode\FakeClusterInitiatorRelay;
use Hilos\Tests\Unit\ProtectedMode\FakeProtectedModeExecutor;
use Hilos\Tests\Unit\ProtectedMode\ProtectedModeCatchUpRequests;
use Hilos\TruthSource\RtTruthSourceRegistry;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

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

    private string $initiator = self::WITNESS;
    private int $now = 1000;
    private int $requestMs = 1000;

    /** Mount the stable voting pair used during the cuts. */
    protected function setUp(): void
    {
        $this->network = new ScriptedPeerNetwork();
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
        self::assertTrue($server->hasPositionedFreezeIntent($held, $intent));
        $frames = array_column($this->numberedFrames($pipe->deliveredFrames(self::LEADER)), 1);
        $closed = array_find_key($frames, self::intentFrame($phase, true));
        $ready = array_find_key($frames, static fn (PeerDTO $frame): bool =>
            $frame instanceof PeerRequestOutcomeDTO && $frame->reply instanceof PeerProtectedModeReadyDTO);
        self::assertIsInt($closed);
        self::assertIsInt($ready);
        self::assertLessThan($ready, $closed);
        self::assertSame($generation, $frames[$ready]->reply->freezeId);
        self::assertTrue($held->rtSyncStream()->isWriting());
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
        self::assertFalse($this->row(self::WITNESS)->circlePhotographed);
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
            self::assertSame(!$empty, $topic->hasDelivery());
            if ($namedCount > 32) {
                $owedAfterOnePortion = null;
                $loop->createReadyWork(static function () use ($topic, &$owedAfterOnePortion): void {
                    $owedAfterOnePortion = $topic->hasDelivery();
                })->markReady();
                $this->network->within(self::LEADER, $loop->tick(...));
                self::assertTrue($owedAfterOnePortion);
            }
            for ($turn = 0; $turn < 3 && $topic->hasDelivery(); ++$turn) {
                $this->network->within(self::LEADER, $loop->tick(...));
            }
            self::assertFalse($topic->hasDelivery());
        } finally {
            $topic->bindDeliveryLoop(null);
            $loop->close();
        }

        self::assertSame([DeliveryOutcome::Done], array_column($outcomes, 'outcome'));
        $frames = array_slice($fresh->deliveredFrames(self::LEADER), $freshBefore);
        $numbered = $this->numberedFrames($frames);
        $photos = array_values(array_filter($numbered, static fn (array $pair): bool => $pair[1] instanceof PeerProtectedModeCircleDTO));
        $ready = array_values(array_filter($numbered, static fn (array $pair): bool =>
            $pair[1] instanceof PeerRequestOutcomeDTO && $pair[1]->reply instanceof PeerProtectedModeReadyDTO));
        self::assertCount(1, $photos);
        self::assertCount(1, $ready);
        self::assertLessThan($ready[0][0], $photos[0][0]);
        $snapshot = $photos[0][1]->snapshot;
        self::assertSame($generation, $snapshot->freezeId);
        self::assertSame(count($hashes), $snapshot->namedCount);
        self::assertSame($hashes, $snapshot->sessionTokenHashes);
        self::assertSame([true, $snapshot->namedCount, $snapshot->sessionTokenHashes], $atReady);
        self::assertSame('original-attempt', $this->row(self::WITNESS)->freezeAttemptId);
        self::assertSame($snapshot->sessionTokenHashes, $this->row(self::WITNESS)->circleSessionTokenHashes);
        $otherFrames = array_slice($otherPipe->deliveredFrames(self::LEADER), $otherBefore);
        self::assertNotContains(PeerProtectedModeCircleDTO::MESSAGE_TYPE, array_map(ScriptedPeerTransport::frameType(...), $otherFrames));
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
        $this->ask($peer, static fn (ClusterProtectedMode $mode) => $mode->requestEnable($data));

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
        $generation = $this->enable();
        $this->stop(self::LEADER, self::WITNESS);
        $this->assertEffect(self::WITNESS, 'notifyInitiatorReady', 1);
        $relay = new FakeClusterInitiatorRelay();
        $this->network->within(self::WITNESS, static fn () => Hilos::$cluster->registerProtectedModeInitiatorRelay($relay));
        $pipe = $this->votingPipe;
        $held = $this->session(self::WITNESS, self::LEADER);
        $pipe->hold(self::LEADER);
        $before = count($pipe->deliveredFrames(self::WITNESS));
        $first = new ProtectedModeEnableSignalData('manual_maintenance', null, null, HilosAgentType::HILOS_INDEX, null,
            self::WITNESS, ProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW);
        $this->ask(self::WITNESS, static fn (ClusterProtectedMode $mode) => $mode->requestEnable($first));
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

    public function testVerifyCanFollowAPositionedFullReadyDuringAnRtWrite(): void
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
        self::assertTrue($this->network->server(self::LEADER)->hasPositionedFreezeIntent($held, $closed));

        $this->tickFreeze($peer);
        self::assertSame(ProtectedModeRuntime::PHASE_ACTIVE, $this->row($peer)->phase);
        $this->assertEffect($peer, 'notifyInitiatorReady', 1);
        self::assertCount(1, $this->readyOutcomes($pipe->deliveredFrames(self::LEADER)));
        self::assertTrue($held->rtSyncStream()->isWriting());
        $this->network->within($peer, fn () => $this->modes[$peer]->requestVerify(new ProtectedModeVerifySignalData(self::AGENT, null)));
        $pipe->release($peer);
        $this->settle();
        self::assertSame($held, $this->session(self::LEADER, $peer));
        self::assertSame(ProtectedModeRuntime::PHASE_VERIFYING, $this->row(self::LEADER)->phase);
        $frames = $pipe->deliveredFrames(self::LEADER);
        self::assertSame([], $this->refusalReasons($frames));
        self::assertCount(1, $this->readyOutcomes($frames));

        $this->completeDatabase(self::WITNESS);
        $this->completeDatabase($peer);
        $this->resume(self::LEADER, self::WITNESS, $peer);
        $this->ask($peer, static fn (ClusterProtectedMode $mode) =>
            $mode->requestRefreeze(new ProtectedModeRefreezeSignalData(self::AGENT, null)));
        $this->stop(self::LEADER, self::WITNESS, $peer);
        self::assertNotSame($generation, $this->enable());
        self::assertSame($held, $this->session(self::LEADER, $peer));
        $this->assertEffect($peer, 'notifyInitiatorReady', 2);
        $frames = $pipe->deliveredFrames(self::LEADER);
        self::assertSame([], $this->refusalReasons($frames));
        self::assertCount(2, $this->readyOutcomes($frames));
    }

    public function testVerifyRefusesTheLiveEnableStillWaitingForItsPhotograph(): void
    {
        $generation = $this->enable(freezeAttemptId: 'original-attempt');
        $this->stop(self::LEADER, self::WITNESS);
        $server = $this->network->server(self::LEADER);
        $held = $this->session(self::LEADER, self::WITNESS);
        $topic = new ReflectionProperty(PeerServer::class, 'freezeTopic')->getValue($server);
        $loop = new EventLoop();
        $topic->bindDeliveryLoop($loop);
        try {
            $before = count($this->votingPipe->deliveredFrames(self::LEADER));
            $this->photographCircle();
            $this->issueEnable(direct: false, freezeAttemptId: 'original-attempt');
            $this->settle();
            $position = $server->freezeCirclePosition($held, $server->freezeTerm(), $generation);
            self::assertNotNull($position);
            self::assertNull($position->position);
            self::assertSame([], $this->readyOutcomes(array_slice($this->votingPipe->deliveredFrames(self::LEADER), $before)));

            $this->ask(self::WITNESS, static fn (ClusterProtectedMode $mode) =>
                $mode->requestVerify(new ProtectedModeVerifySignalData(self::AGENT, null)));
            self::assertSame(ProtectedModeRuntime::PHASE_VERIFYING, $this->row(self::LEADER)->phase);
            $this->network->within(self::LEADER, $loop->tick(...));
            $this->settle();
            $frames = array_slice($this->votingPipe->deliveredFrames(self::LEADER), $before);
            self::assertSame([DeliveryRefusalReason::FreezeCanceledByVerify], $this->refusalReasons($frames));
            self::assertSame([], $this->readyOutcomes($frames));
        } finally {
            $topic->bindDeliveryLoop(null);
            $loop->close();
        }
    }

    #[TestWith(['ended'], 'positioned session ends before the first visit')]
    #[TestWith(['release'], 'leader releases before the first visit')]
    #[TestWith(['new version'], 'new version takes a position during an RT write')]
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
            $this->network->within(self::WITNESS, fn () =>
                $this->modes[self::WITNESS]->requestPass(new ProtectedModePassSignalData(self::AGENT, null, self::PASS_HASH)));
            $this->network->run();
            $latest = $intentProperty->getValue($leader);
            self::assertNotSame($intent, $latest);
            self::assertSame($generation, $latest->target->descriptor->freezeId);
            self::assertTrue($server->hasPositionedFreezeIntent($held, $latest));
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
            for ($turn = 0; $turn < 4 && $warned() < 41; ++$turn) {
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
            $sent = 0;
            for ($dispatch = 0; $dispatch < 4 && $sent < 2 * count($pipes); ++$dispatch) {
                $tick();
                $this->network->run();
                $total = array_sum(array_map(static fn (ScriptedPeerPipe $pipe): int => count($closedVersions($pipe)), $pipes));
                self::assertGreaterThan($sent, $total);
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

    /** @param string $connection What happens to the recipient before the native owner visits it */
    #[TestWith(['same writer'])]
    #[TestWith(['replacement writer'])]
    #[TestWith(['new session'])]
    #[TestWith(['completed window'])]
    public function testFullVerificationTakesItsPositionBeforeTheFirstWindowActions(string $connection): void
    {
        $this->initiator = self::LEADER;
        $peer = $this->addParticipant(NodeRole::Master);
        $pipe = $this->connect($peer);
        $held = $this->session(self::LEADER, $peer);
        $this->enable();
        $this->stop(self::LEADER, self::WITNESS, $peer);
        self::assertSame(ProtectedModeRuntime::PHASE_ACTIVE, $this->row($peer)->phase);

        $server = $this->network->server(self::LEADER);
        $topic = new ReflectionProperty(PeerServer::class, 'freezeTopic')->getValue($server);
        $loop = new EventLoop();
        $topic->bindDeliveryLoop($loop);
        try {
            $generation = $this->row(self::LEADER)->freezeId;
            $this->network->within(self::LEADER, function () use ($generation): void {
                $mode = $this->modes[self::LEADER];
                $mode->requestVerify(new ProtectedModeVerifySignalData(self::AGENT, null));
                $mode->requestPass(new ProtectedModePassSignalData(self::AGENT, null, self::PASS_HASH));
                $mode->requestAdmit(self::PASS_HASH, self::ADMITTED_HASH);
                $mode->requestCircle(new ProtectedModeCircleSignalData(self::AGENT, null, 1, [self::CIRCLE_HASH], $generation));
            });
            $this->network->run();
            self::assertSame([self::PASS_HASH], $this->row(self::LEADER)->passHashes);
            self::assertSame(ProtectedModeRuntime::PHASE_ACTIVE, $this->row($peer)->phase);
            $verify = self::intentFrame(ProtectedModeRuntime::PHASE_VERIFYING, true);
            $isAction = static fn (PeerDTO $frame): bool => $frame instanceof PeerProtectedModePassDTO
                || $frame instanceof PeerProtectedModeAdmitDTO || $frame instanceof PeerProtectedModeCircleDTO;
            self::assertSame([], array_filter(array_column($this->numberedFrames($pipe->deliveredFrames(self::LEADER)), 1), $isAction));

            if ($connection === 'completed window') {
                $generation = $this->row(self::LEADER)->freezeId;
                $this->disable();
                for ($turn = 0; $turn < 4 && $topic->hasDelivery(); ++$turn) {
                    $this->network->within(self::LEADER, $loop->tick(...));
                }
                $this->network->run();
                $frames = array_column($this->numberedFrames($pipe->deliveredFrames(self::LEADER)), 1);
                self::assertSame([], array_filter($frames, $isAction));
                $release = $this->picture($peer, self::LEADER)->intent;
                self::assertNull($release->target);
                self::assertTrue($release->allowsRelease($generation));
                return;
            }

            if ($connection !== 'same writer') {
                $pipe->cut();
                $this->network->run();
                if ($connection === 'new session') {
                    $this->expire($peer);
                } else {
                    self::assertNull($held->writer());
                    $this->network->within(self::LEADER, $loop->tick(...));
                }
                $pipe = $this->connect($peer);
            }
            $fresh = $connection === 'new session';
            $current = $this->session(self::LEADER, $peer);
            if ($fresh) {
                self::assertNotSame($held, $current);
                [[$membershipPosition, $membership], [$freezePosition, $snapshot]]
                    = $this->numberedFrames($pipe->deliveredFrames(self::LEADER));
                self::assertSame([1, 2], [$membershipPosition, $freezePosition]);
                self::assertInstanceOf(PeerTopicSnapshotDTO::class, $membership);
                self::assertSame(PeerTopicName::Membership, $membership->topic);
                self::assertInstanceOf(PeerTopicSnapshotDTO::class, $snapshot);
                self::assertSame(PeerTopicName::Freeze, $snapshot->topic);
                $window = $snapshot->picture->intent->target->slaveWindow;
                self::assertSame([self::PASS_HASH], $window->passHashes);
                self::assertSame([self::ADMITTED_HASH], $window->admittedSessionTokenHashes);
                self::assertSame([self::CIRCLE_HASH], $window->circleSessionTokenHashes);
            } else {
                self::assertSame($held, $current);
            }

            $this->network->within(self::LEADER, $loop->tick(...));
            $this->settle();
            $circleAtAnnouncement = null;
            $this->executors[$peer]->onFinishVerifying = function () use ($peer, &$circleAtAnnouncement): void {
                $circleAtAnnouncement = $this->row($peer)->circleSessionTokenHashes;
            };
            $this->resume(self::LEADER, self::WITNESS, $peer);
            $frames = $this->numberedFrames($pipe->deliveredFrames(self::LEADER));
            $changes = array_filter($frames, static fn (array $entry): bool => $verify($entry[1]));
            $actions = array_values(array_filter($frames, static fn (array $entry): bool => $isAction($entry[1])));
            $row = $this->row($peer);
            self::assertSame(ProtectedModeRuntime::PHASE_VERIFYING, $row->phase);
            if ($fresh) {
                self::assertSame([], $changes);
                self::assertSame([], $actions);
                self::assertSame([], $row->passHashes);
                return;
            }

            self::assertSame(
                [PeerProtectedModePassDTO::class, PeerProtectedModeAdmitDTO::class, PeerProtectedModeCircleDTO::class],
                array_map(static fn (array $entry): string => $entry[1]::class, $actions),
            );
            self::assertNotEmpty($changes);
            self::assertGreaterThan(reset($changes)[0], $actions[0][0]);
            self::assertGreaterThan($actions[0][0], $actions[1][0]);
            self::assertGreaterThan($actions[1][0], $actions[2][0]);
            self::assertSame($generation, $actions[2][1]->snapshot->freezeId);
            self::assertSame([self::CIRCLE_HASH], $circleAtAnnouncement);
            self::assertSame([self::PASS_HASH], $row->passHashes);
            self::assertSame([self::ADMITTED_HASH], $row->admittedSessionTokenHashes);
            self::assertSame([self::CIRCLE_HASH], $row->circleSessionTokenHashes);
            if ($connection === 'replacement writer') {
                self::assertSame([], array_filter(array_column($frames, 1), static fn (PeerDTO $frame): bool =>
                    $frame instanceof PeerTopicSnapshotDTO && $frame->topic === PeerTopicName::Freeze));
            }
        } finally {
            $topic->bindDeliveryLoop(null);
            $loop->close();
        }
    }

    public function testPublishedCircleRetiresInTheSameBudgetAsFreezeDeliveries(): void
    {
        $peer = $this->addParticipant(NodeRole::Master);
        $this->connect($peer);
        $this->enable();
        $this->stop(self::LEADER, self::WITNESS, $peer);
        $this->ask($this->initiator, static fn (ClusterProtectedMode $mode) =>
            $mode->requestVerify(new ProtectedModeVerifySignalData(self::AGENT, null)));
        $this->resume(self::LEADER, self::WITNESS, $peer);
        $server = $this->network->server(self::LEADER);
        $topic = new ReflectionProperty(PeerServer::class, 'freezeTopic')->getValue($server);
        $loop = new EventLoop();
        $topic->bindDeliveryLoop($loop);
        try {
            $hashes = array_map(static fn (int $number): string => hash('sha256', "verifier-{$number}"), range(1, 70));
            $generation = $this->row($this->initiator)->freezeId;
            $diagnostics = new ReflectionProperty(ClusterProtectedMode::class, 'diagnosticWork');
            $this->network->within($this->initiator, fn () => $this->modes[$this->initiator]
                ->requestCircle(new ProtectedModeCircleSignalData(self::AGENT, null, count($hashes), $hashes, $generation)));
            $this->network->run();
            foreach ([$this->initiator, self::LEADER] as $node) {
                $queue = $diagnostics->getValue($this->modes[$node]);
                self::assertFalse($queue->isEmpty());
                $this->tickFreeze($node);
                self::assertFalse($queue->isEmpty());
                $this->tickFreeze($node);
                self::assertTrue($queue->isEmpty());
            }
            $seen = null;
            $loop->createReadyWork(static function () use (&$seen, $topic): void {
                $seen = $topic->hasDelivery();
            })->markReady();
            $this->network->within(self::LEADER, $loop->tick(...));
            self::assertTrue($seen);
            $this->network->run();
            self::assertSame($hashes, $this->row($peer)->circleSessionTokenHashes);
            $this->assertEffect($peer, 'finishVerifying', 1);
            $this->assertEffect($peer, 'announceVerifierCircle', 1);
            $this->network->within(self::LEADER, $loop->tick(...));
            self::assertTrue($topic->hasDelivery());
            $this->network->within(self::LEADER, $loop->tick(...));
            self::assertFalse($topic->hasDelivery());
        } finally {
            $topic->bindDeliveryLoop(null);
            $loop->close();
        }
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
        $this->addParticipant(NodeRole::Master);
        $this->connect(self::FOLLOWER);
        $this->network->link(self::FOLLOWER, self::WITNESS);
        $this->settle();
        $old = $this->enable();
        $this->stop(self::LEADER, self::WITNESS, self::FOLLOWER);
        $this->executors[self::WITNESS]->delayDatabase = true;
        $this->ask($this->initiator, static fn (ClusterProtectedMode $mode) =>
            $mode->requestVerify(new ProtectedModeVerifySignalData(self::AGENT, null)));
        $this->resume(self::LEADER, self::FOLLOWER);
        $this->ask($this->initiator, static fn (ClusterProtectedMode $mode) =>
            $mode->requestRefreeze(new ProtectedModeRefreezeSignalData(self::AGENT, null)));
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
        $this->assertEffect(self::WITNESS, 'notifyInitiatorReady', 1);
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
        self::assertEquals($closed->target, $recovered->target);
        self::assertSame('attempt-first', $recovered->target->descriptor->freezeAttemptId);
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
        $photos = array_values(array_filter($numbered, static fn (array $pair): bool => $pair[1] instanceof PeerProtectedModeCircleDTO));
        $ready = array_values(array_filter($numbered, static fn (array $pair): bool =>
            $pair[1] instanceof PeerRequestOutcomeDTO && $pair[1]->reply instanceof PeerProtectedModeReadyDTO));
        self::assertCount(1, $photos);
        self::assertCount(1, $ready);
        self::assertSame($generation, $photos[0][1]->snapshot->freezeId);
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
            self::assertTrue($this->row(self::LEADER)->circlePhotographed);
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
            self::assertSame([], $this->readyOutcomes($resumed->deliveredFrames(self::LEADER)));

            $this->network->within(self::LEADER, $loop->tick(...));
            $this->settle();
            $numbered = $this->numberedFrames($resumed->deliveredFrames(self::LEADER));
            $photos = array_values(array_filter($numbered, static fn (array $pair): bool => $pair[1] instanceof PeerProtectedModeCircleDTO));
            $ready = array_values(array_filter($numbered, static fn (array $pair): bool =>
                $pair[1] instanceof PeerRequestOutcomeDTO && $pair[1]->reply instanceof PeerProtectedModeReadyDTO));
            self::assertCount(1, $photos);
            self::assertCount(1, $ready);
            self::assertLessThan($ready[0][0], $photos[0][0]);
            self::assertSame($generation, $photos[0][1]->snapshot->freezeId);
            self::assertSame([], $photos[0][1]->snapshot->sessionTokenHashes);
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
            $mode->requestVerify(new ProtectedModeVerifySignalData(self::AGENT, null)));
        self::assertTrue($hosted->holdsAgent(PeerLink::orderAgentId('document', '1')));

        $frames = $this->numberedFrames(array_slice($this->votingPipe->deliveredFrames(self::WITNESS), $before));
        $window = array_values(array_filter(array_column($frames, 1), static fn (PeerDTO $frame): bool =>
            $frame instanceof PeerProtectedModeCircleDTO || $frame instanceof PeerProtectedModeVerifyDTO));
        self::assertSame([PeerProtectedModeCircleDTO::class, PeerProtectedModeVerifyDTO::class],
            array_map(static fn (PeerDTO $frame): string => $frame::class, $window));
        self::assertSame($generation, $window[0]->snapshot->freezeId);
        self::assertSame(ProtectedModeRuntime::PHASE_VERIFYING, $this->row(self::LEADER)->phase);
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
            $mode->requestVerify(new ProtectedModeVerifySignalData(self::AGENT, null)));
        self::assertSame(ProtectedModeRuntime::PHASE_VERIFYING, $this->row(self::LEADER)->phase);
        self::assertSame(ProtectedModeRuntime::PHASE_VERIFYING, $this->row($peer)->phase);
        self::assertTrue($hosted->holdsAgent(PeerLink::orderAgentId('document', '1')));
        $numbered = $this->numberedFrames(array_slice($pipe->deliveredFrames(self::LEADER), $before));
        $verify = self::intentFrame(ProtectedModeRuntime::PHASE_VERIFYING, true);
        $ordered = array_values(array_filter(array_column($numbered, 1), static fn (PeerDTO $frame): bool =>
            $frame instanceof PeerProtectedModeCircleDTO || $frame instanceof PeerProtectedModeVerifyDTO || $verify($frame)));
        self::assertSame([PeerProtectedModeCircleDTO::class, PeerTopicChangeDTO::class, PeerProtectedModeVerifyDTO::class],
            array_map(static fn (PeerDTO $frame): string => $frame::class, $ordered));
        self::assertSame($generation, $ordered[0]->snapshot->freezeId);
        self::assertSame([self::CIRCLE_HASH], $this->row($peer)->circleSessionTokenHashes);
    }

    public function testVerifyIsWithheldWhenItsPhotographCannotTakeAPosition(): void
    {
        $generation = $this->enable();
        $this->stop(self::LEADER, self::WITNESS);
        $held = $this->session(self::WITNESS, self::LEADER);
        $server = $this->network->server(self::WITNESS);
        $intent = $this->picture(self::WITNESS, self::LEADER)->intent;
        $before = count($this->votingPipe->deliveredFrames(self::WITNESS));
        $this->network->within(self::WITNESS, static function () use ($server, $held, $intent, $generation): void {
            $checks = 0;
            $server->sendCircleToSession(
                $held, $intent->target->descriptor, new VerifierCircleSnapshot(1, [self::CIRCLE_HASH], $generation),
                static function () use (&$checks): bool {
                    return ++$checks === 1;
                },
            );
            self::assertSame(2, $checks);
            self::assertFalse($server->freezeCirclePosition($held, $intent->term, $generation)?->position);
        });
        $this->ask(self::WITNESS, static fn (ClusterProtectedMode $mode) =>
            $mode->requestVerify(new ProtectedModeVerifySignalData(self::AGENT, null)));

        $frames = $this->numberedFrames(array_slice($this->votingPipe->deliveredFrames(self::WITNESS), $before));
        self::assertSame([], array_filter(array_column($frames, 1), static fn (PeerDTO $frame): bool =>
            $frame instanceof PeerProtectedModeCircleDTO || $frame instanceof PeerProtectedModeVerifyDTO));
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
                    placementTurn: $left === 1, followsPlacementTurn: true,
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
            $mode->requestVerify(new ProtectedModeVerifySignalData(self::AGENT, null));
        });
        $this->settle();
        self::assertTrue($stream->isWriting());
        $this->votingPipe->release(self::LEADER);

        $frames = $this->numberedFrames(array_slice($this->votingPipe->deliveredFrames(self::WITNESS), $before));
        $window = array_values(array_filter(array_column($frames, 1), static fn (PeerDTO $frame): bool =>
            $frame instanceof PeerProtectedModeCircleDTO || $frame instanceof PeerProtectedModeVerifyDTO));
        self::assertSame([PeerProtectedModeCircleDTO::class, PeerProtectedModeVerifyDTO::class],
            array_map(static fn (PeerDTO $frame): string => $frame::class, $window));
        self::assertSame($generation, $window[0]->snapshot->freezeId);
        self::assertSame(ProtectedModeRuntime::PHASE_VERIFYING, $this->row(self::LEADER)->phase);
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
        $this->ask($this->initiator, static fn (ClusterProtectedMode $mode) =>
            $mode->requestVerify(new ProtectedModeVerifySignalData(self::AGENT, null)));
        $this->resume(self::LEADER, self::WITNESS, $peer);
        $this->assertApplied($peer, $first, ProtectedModeRuntime::PHASE_VERIFYING, false);

        $before = count($pipe->deliveredFrames($peer));
        $this->ask($this->initiator, static fn (ClusterProtectedMode $mode) =>
            $mode->requestRefreeze(new ProtectedModeRefreezeSignalData(self::AGENT, null)));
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

        $this->ask($this->initiator, static fn (ClusterProtectedMode $mode) =>
            $mode->requestVerify(new ProtectedModeVerifySignalData(self::AGENT, null)));
        $this->resume(self::LEADER, self::WITNESS);
        $this->ask($this->initiator, static fn (ClusterProtectedMode $mode) =>
            $mode->requestRefreeze(new ProtectedModeRefreezeSignalData(self::AGENT, null)));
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

    /** The original freeze snapshot may be inside the unreceived suffix of a resumed session. */
    public function testUnreadFirstFreezeSnapshotReplaysWithAllSlaveWindowRights(): void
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
        self::assertCount(1, array_filter($frames, static fn (array $entry): bool => $entry[1] instanceof PeerProtectedModeCircleDTO));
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

        $frames = $this->numberedFrames($pipe->deliveredFrames(self::LEADER));
        $photos = array_values(array_filter($frames, static fn (array $entry): bool => $entry[1] instanceof PeerProtectedModeCircleDTO));
        self::assertCount(1, $photos);
        self::assertGreaterThan($frames[1][0], $photos[0][0]);
        $expectedHashes = $empty ? [] : [self::CIRCLE_HASH];
        self::assertSame($expectedHashes, $photos[0][1]->snapshot->sessionTokenHashes);
        self::assertSame($expectedHashes, $this->row($peer)->circleSessionTokenHashes);
        $this->assertEffect($peer, 'finishVerifying', 1);
        $this->assertEffect(self::WITNESS, 'finishVerifying', 1);
        $this->assertEffect($peer, 'notifyInitiatorReady', 0);
    }

    /** @param bool $empty Whether the snapshot can itself prove that the slave has the photograph */
    #[TestWith([false], 'named circle in the snapshot')]
    #[TestWith([true], 'empty circle still needs its frame')]
    public function testDirectPhotographSurvivesACutAfterTheFreshSlaveSnapshot(bool $empty): void
    {
        $generation = $this->enable(direct: true);
        $this->photographCircle($empty);
        $this->sendWindowRights();
        $this->addNode(self::SLAVE, NodeRole::Slave);
        $fresh = $this->network->link(self::SLAVE, self::LEADER);
        // Keep the handshake and three bootstrap frames, then cut before the separate photograph.
        $fresh->cutAfter(self::LEADER, 4);
        $this->settle();
        self::assertTrue($fresh->isCut());
        $snapshot = $this->assertFreshBootstrap($fresh, self::LEADER);
        self::assertSame($generation, $snapshot->picture->intent->target->descriptor->freezeId);
        $held = $this->session(self::LEADER, self::SLAVE);
        self::assertSame(ProtectedModeRuntime::PHASE_VERIFYING, $this->row(self::SLAVE)->phase);
        $this->assertEffect(self::SLAVE, 'finishVerifying', $empty ? 0 : 1);

        $resumed = $this->connect(self::SLAVE);
        self::assertSame($held, $this->session(self::LEADER, self::SLAVE));
        $frames = $this->numberedFrames($resumed->deliveredFrames(self::LEADER));
        $photos = array_values(array_filter($frames, static fn (array $entry): bool => $entry[1] instanceof PeerProtectedModeCircleDTO));
        self::assertCount(1, $photos);
        self::assertSame($empty ? 0 : 1, $photos[0][1]->snapshot->namedCount);
        $this->assertEffect(self::SLAVE, 'finishVerifying', 1);
        $this->assertApplied(self::SLAVE, $generation, ProtectedModeRuntime::PHASE_VERIFYING, true);
        $row = $this->row(self::SLAVE);
        self::assertSame([self::PASS_HASH], $row->passHashes);
        self::assertSame([self::ADMITTED_HASH], $row->admittedSessionTokenHashes);
        self::assertSame($empty ? [] : [self::CIRCLE_HASH], $row->circleSessionTokenHashes);
    }

    #[TestWith([false, false], 'named photograph in the accepted intent only')]
    #[TestWith([true, true], 'empty photograph received in its frame')]
    #[TestWith([true, false], 'empty photograph lost with the session')]
    public function testTheElectedSuccessorSendsOnlyAProvenDirectPhotograph(bool $empty, bool $deliverFrame): void
    {
        $this->initiator = $this->addParticipant(NodeRole::Master);
        $this->connect(self::FOLLOWER);
        $this->network->link(self::FOLLOWER, self::WITNESS);
        $this->settle();
        $generation = $this->enable(direct: true);
        $phase = ProtectedModeRuntime::PHASE_VERIFYING;
        $pipe = $this->votingPipe;
        $beforePhoto = count($pipe->deliveredFrames(self::LEADER));
        $hashes = $empty ? [] : [self::CIRCLE_HASH];
        $circle = new ProtectedModeCircleSignalData(self::AGENT, null, $empty ? 0 : 1, $hashes);
        $this->network->within(self::FOLLOWER, fn () => $this->modes[self::FOLLOWER]->requestCircle($circle));
        // The authorized write publishes the intent before the leader's addressing pass.
        $this->network->run();
        $this->tickFreeze(self::WITNESS);
        $accepted = $this->picture(self::WITNESS, self::LEADER)->intent;
        self::assertSame($generation, $accepted->target->descriptor->freezeId);
        self::assertTrue($accepted->target->barrierClosed);
        self::assertSame($hashes, $accepted->target->slaveWindow->circleSessionTokenHashes);
        self::assertSame([], $this->row(self::WITNESS)->circleSessionTokenHashes);
        $this->assertEffect(self::WITNESS, 'finishVerifying', 0);

        if (!$deliverFrame) {
            $pipe->hold(self::LEADER);
        }
        $this->settle();
        $delivered = array_slice($pipe->deliveredFrames(self::LEADER), $beforePhoto);
        $types = array_map(ScriptedPeerTransport::frameType(...), $delivered);
        self::assertCount($deliverFrame ? 1 : 0, array_keys($types, PeerProtectedModeCircleDTO::MESSAGE_TYPE, true));
        if (!$deliverFrame) {
            $pending = new ReflectionProperty(ScriptedPeerTransport::class, 'held')->getValue($pipe->receiverFor(self::LEADER));
            self::assertIsString($pending);
            $types = array_map(ScriptedPeerTransport::frameType(...), explode("\n", rtrim($pending, "\n")));
            self::assertCount(1, array_keys($types, PeerProtectedModeCircleDTO::MESSAGE_TYPE, true));
        }
        $pipe->cut();
        $this->settle();
        $this->expire(self::WITNESS);
        $this->network->within(self::WITNESS, function (): void {
            $this->masters[self::WITNESS]->triggerDesignatedElection();
            $this->masters[self::WITNESS]->tick(++$this->now);
        });
        $this->settle();
        self::assertTrue($this->masters[self::WITNESS]->amLeader());
        $proven = !$empty || $deliverFrame;
        $this->assertEffect(self::WITNESS, 'finishVerifying', $proven ? 1 : 0);
        $this->assertEffect(self::WITNESS, 'notifyInitiatorReady', 0);
        self::assertSame($hashes, $this->row(self::WITNESS)->circleSessionTokenHashes);

        $peer = $this->addParticipant(NodeRole::Slave);
        $fresh = $this->network->link($peer, self::WITNESS);
        $this->settle();
        $intent = $this->assertFreshBootstrap($fresh, self::WITNESS)->picture->intent;
        self::assertGreaterThan($accepted->term, $intent->term);
        self::assertSame($generation, $intent->target->descriptor->freezeId);
        self::assertTrue($intent->target->barrierClosed);
        self::assertSame($phase, $intent->target->phase);
        self::assertEquals(new FreezeApplied($generation, $phase, true), $this->picture(self::WITNESS, $peer)?->applied);
        self::assertTrue($this->row($peer)->locksOut(self::VISITOR_KEY, null));

        $frames = $this->numberedFrames($fresh->deliveredFrames(self::WITNESS));
        $photos = array_values(array_filter($frames, static fn (array $entry): bool => $entry[1] instanceof PeerProtectedModeCircleDTO));
        self::assertCount($proven ? 1 : 0, $photos);
        if ($proven) {
            self::assertGreaterThan($frames[1][0], $photos[0][0]);
            self::assertSame($circle->namedCount, $photos[0][1]->snapshot->namedCount);
            self::assertSame($hashes, $photos[0][1]->snapshot->sessionTokenHashes);
        }
        self::assertSame($hashes, $this->row($peer)->circleSessionTokenHashes);
        $this->assertEffect($peer, 'finishVerifying', $proven ? 1 : 0);
        $this->assertEffect($peer, 'notifyInitiatorReady', 0);
    }

    /** @param bool $release Whether the leader closes the window during the follower's roster resume */
    #[TestWith([false], 'local catch-up completes')]
    #[TestWith([true], 'window ends during wait')]
    public function testLateMasterCatchesUpToFullVerificationOnAFreshSession(bool $release): void
    {
        $generation = $this->enable();
        $this->stop(self::LEADER, self::WITNESS);
        $this->ask($this->initiator, fn (ClusterProtectedMode $mode) =>
            $mode->requestVerify(new ProtectedModeVerifySignalData(self::AGENT, null)));
        $this->resume(self::LEADER, self::WITNESS);
        $this->photographCircle();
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
        $this->ask($this->initiator, static function (ClusterProtectedMode $mode) use ($passes, $admissions): void {
            foreach ($passes as $index => $pass) {
                $mode->requestPass(new ProtectedModePassSignalData(self::AGENT, null, $pass));
                $mode->requestAdmit($pass, $admissions[$index]);
            }
        });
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
                self::assertCount(0, new ReflectionProperty(ClusterProtectedMode::class, 'pendingWindowActions')->getValue($mode));
                $retirement = new ReflectionProperty(ClusterProtectedMode::class, 'diagnosticWork')->getValue($mode)->bottom();
                $progress = static fn (): int => $retirement->valid() ? $retirement->key() : 40;
            } else {
                $this->network->within(self::FOLLOWER, $mode->onRosterResumed(...));
                $progress = fn (): int => count($this->row(self::FOLLOWER)->passHashes)
                    + count($this->row(self::FOLLOWER)->admittedSessionTokenHashes);
                $advance();
            }
            self::assertSame(32, $progress());
            $seen = null;
            $loop->createReadyWork(static function () use (&$seen, $progress): void {
                $seen = $progress();
            })->markReady();
            $advance();
            self::assertSame(32, $seen);
            self::assertSame(40, $progress());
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
        self::assertSame($passes, $row->passHashes);
        self::assertSame($admissions, $row->admittedSessionTokenHashes);
        self::assertFalse($row->locksOut(self::VISITOR_KEY, self::INITIATOR_HASH));
        self::assertTrue($row->locksOut(self::VISITOR_KEY, self::ADMITTED_HASH));
        self::assertTrue($row->locksOut(self::VISITOR_KEY, self::CIRCLE_HASH));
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
     */
    private function addNode(string $id, NodeRole $role, ?ProtectedModeRuntime $stored = null): void
    {
        $rt = new ClusterProtectedModeTestRtContext();
        if ($stored === null) {
            $this->network->addNode($id, $role, rt: $rt, requestNowMs: fn (): int => $this->requestMs);
        } else {
            $this->network->restart($id, rt: $rt);
        }
        $this->network->within($id, function () use ($id, $role, $rt, $stored): void {
            $placement = $this->createStub(WorkerPlacement::class);
            $placement->method('locate')->willReturnCallback(fn () =>
                $this->initiator === $id ? AgentLocation::here() : AgentLocation::onNode($this->initiator));
            Hilos::$cluster->registerWorkerPlacement($placement);
            $rt->mountFeatureRuntime([]);
            if ($stored !== null) {
                $rt->hilosProtectedModeRuntime->actions->restoreFromDisk($stored);
            }
            $server = $this->network->server($id);
            if ($role === NodeRole::Slave) {
                new ReflectionMethod($server, 'onStart')->invoke($server);
            }
            $executor = new FakeProtectedModeExecutor();
            $executor->applyRuntime = true;
            $executor->writeWindow = static function (ProtectedModeQuiesceData $freeze, ?string $acceptKey): void {
                Hilos::$rt->hilosProtectedModeRuntime->actions->enterVerificationWindow($freeze, $acceptKey);
            };
            $mode = new ClusterProtectedMode($id, $server, $executor);
            $server->registerProtectedMode($mode);
            $this->modes[$id] = $mode;
            $this->executors[$id] = $executor;
            if ($role === NodeRole::Master) {
                $observer = $this->createStub(LeadershipObserver::class);
                $observer->method('onBecameLeader')->willReturnCallback($mode->onBecameLeader(...));
                $observer->method('onLostLeadership')->willReturnCallback($mode->onLostLeadership(...));
                $observer->method('onQuorumLost')->willReturnCallback($mode->onFreezeAuthorityLost(...));
                $consensus = new ClusterCoordinator(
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
        $this->network->within($id, function () use ($id): void {
            $this->modes[$id]->tickSlaveSync($this->now);
            $this->modes[$id]->tickSlaveSync($this->now);
        });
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
     * @param ?string $freezeAttemptId ID carried by the enable, if any
     * @return string Generation minted for the request
     */
    private function enable(bool $direct = false, bool $beforeClosure = false, ?string $freezeAttemptId = null): string
    {
        $this->issueEnable($direct, $freezeAttemptId);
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
     * @param ?string $freezeAttemptId ID carried by the enable, if any
     */
    private function issueEnable(bool $direct, ?string $freezeAttemptId = null): void
    {
        $data = new ProtectedModeEnableSignalData(
            'restore', 'accept-key', self::INITIATOR_HASH, self::AGENT, null, $this->initiator,
            $direct ? ProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW : ProtectedModeRuntime::ENTRY_MODE_FREEZE,
            $freezeAttemptId,
        );
        $this->network->within($this->initiator, fn () => $this->modes[$this->initiator]->requestEnable($data));
    }

    /** Request explicit release from the same agent that entered. */
    private function disable(): void
    {
        $this->ask($this->initiator, static fn (ClusterProtectedMode $mode) =>
            $mode->requestDisable(new ProtectedModeDisableSignalData(self::AGENT, null)));
    }

    /** @param bool $empty Whether the photograph contains no named verifiers */
    private function photographCircle(bool $empty = false): void
    {
        $photo = new ProtectedModeCircleSignalData(
            self::AGENT,
            null,
            $empty ? 0 : 1,
            $empty ? [] : [self::CIRCLE_HASH],
            $this->row($this->initiator)->freezeId,
        );
        $this->ask($this->initiator, static fn (ClusterProtectedMode $mode) => $mode->requestCircle($photo));
    }

    /** Mint and spend a pass through the established window actions. */
    private function sendWindowRights(): void
    {
        $this->ask($this->initiator, static fn (ClusterProtectedMode $mode) =>
            $mode->requestPass(new ProtectedModePassSignalData(self::AGENT, null, self::PASS_HASH)));
        $this->ask($this->initiator, static fn (ClusterProtectedMode $mode) => $mode->requestAdmit(self::PASS_HASH, self::ADMITTED_HASH));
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
     * @param list<string> $lines Complete wire lines in transport order
     * @return list<array{int, PeerDTO}> Numbered positions and decoded frames
     */
    private function numberedFrames(array $lines): array
    {
        $frames = [];
        foreach ($lines as $line) {
            $envelope = PeerSessionWire::envelopeOf(json_decode($line, true, flags: JSON_THROW_ON_ERROR), $line);
            if ($envelope?->sequence !== null) {
                $frames[] = [$envelope->sequence, PeerDTO::fromWire($line)];
            }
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
