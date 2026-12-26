<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Placement;

use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Consensus\ConsensusInspection;
use Hilos\Cluster\Consensus\ConsensusRole;
use Hilos\Cluster\Leadership;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\PeerOrderGroup;
use Hilos\Cluster\Peer\Session\PeerAfterHoldFrame;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\Topic\PlacementView;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\MoveObstacle;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementSnapshot;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Hilos;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Whether a planned move may take an agent off its node (HIL-2775).
 *
 * A refusal proves nothing on its own here: every case that closes the move starts from the same
 * confirmed copy that {@see self::testAConfirmedRunningCopyMayBeMoved()} shows to be movable, or
 * ends by showing that the address opens again.
 */
final class ClusterPlacementMoveRuleTest extends TestCase
{
    private const string SELF = 'node-a';
    private const string HOST = 'node-b';
    private const string OTHER = 'node-c';
    private const int TERM = 2;

    /** @var class-string<Hilos> App class bound before this test touched it */
    private string $boundAppClass;

    private FakePlacementMesh $mesh;

    private FakePlacementExecutor $executor;

    private PlacementTopicsFixture $topics;

    protected function setUp(): void
    {
        $this->boundAppClass = Hilos::appClass();
        $this->bindAppClass(MoveRuleTestHilos::class);
    }

    protected function tearDown(): void
    {
        $this->bindAppClass($this->boundAppClass);
        Hilos::$cluster = null;

        parent::tearDown();
    }

    public function testAConfirmedRunningCopyMayBeMoved(): void
    {
        $placement = $this->leader();
        $this->confirm($placement, 'plain');

        $verdict = $placement->moveVerdict('plain', null);

        self::assertTrue($verdict->isAllowed());
        self::assertNull($verdict->obstacle);
        self::assertFalse($verdict->singleWriter);
        self::assertNull($verdict->busyUntilMs);
    }

    /** Owning data marks the agent and does not hold it on its node. */
    public function testTheOwnerOfDataMayBeMovedAndIsMarked(): void
    {
        $placement = $this->leader();
        $this->confirm($placement, 'owner');

        $verdict = $placement->moveVerdict('owner', null);

        self::assertTrue($verdict->isAllowed());
        self::assertTrue($verdict->singleWriter);
    }

    /**
     * Nothing is confirmed on this leader, so every agent here also lacks a known state; the
     * reason that waiting cannot clear is the one to name.
     */
    #[TestWith(['replica', MoveObstacle::NodeDuty])]
    #[TestWith(['singleton', MoveObstacle::LeaderDuty])]
    #[TestWith(['pinned', MoveObstacle::Pinned])]
    public function testAPermanentObstacleIsNamedBeforeAPassingOne(string $agentType, MoveObstacle $expected): void
    {
        $leader = $this->leader();
        self::assertSame($expected, $leader->moveVerdict($agentType, null)->obstacle);
        self::assertFalse($expected->passes());

        $placed = $leader->moveVerdict('plain', null);
        self::assertSame(MoveObstacle::StateUnknown, $placed->obstacle);
        self::assertTrue($placed->obstacle->passes());
        self::assertFalse($placed->isAllowed());
        self::assertTrue(MoveObstacle::Busy->passes());

        // The declaration is the same on a node that does not lead.
        $leader->onLostLeadership();
        self::assertSame($expected, $leader->moveVerdict($agentType, null)->obstacle);
    }

    /** Room elsewhere comes and goes; only a move looks for it, so the verdict still allows one. */
    public function testAMissingDestinationPassesByItself(): void
    {
        self::assertTrue(MoveObstacle::NoDestination->passes());

        $placement = $this->leader();
        $this->confirm($placement, 'plain');
        $this->mesh->online = [self::HOST];

        self::assertTrue($placement->moveVerdict('plain', null)->isAllowed());
        self::assertSame(MoveObstacle::NoDestination, $placement->movePlanned('plain', null, static function (): void {
            self::fail('Nothing started, so nothing ended');
        })->obstacle);
    }

    public function testAnAgentTheRegistryDoesNotDeclareIsUnknown(): void
    {
        self::assertSame(MoveObstacle::StateUnknown, $this->leader()->moveVerdict('never-declared', null)->obstacle);
    }

    /** @param class-string<AbstractAgent> $workerClass Class with one claim of one width */
    #[TestWith([MoveRuleDbOwner::class])]
    #[TestWith([MoveRuleDbRowsOwner::class])]
    #[TestWith([MoveRuleDbSetOwner::class])]
    #[TestWith([MoveRuleRtOwner::class])]
    #[TestWith([MoveRuleRtRowsOwner::class])]
    #[TestWith([MoveRuleRtSetOwner::class])]
    public function testAClaimOfAnyWidthMarksTheSingleWriter(string $workerClass): void
    {
        $this->bindAppClass(MoveRuleWritersTestHilos::class);

        self::assertTrue($this->leader()->moveVerdict($workerClass, null)->singleWriter);
    }

    /** A follower holds the leader's confirmed view and still does not answer for the leader. */
    public function testANodeThatDoesNotLeadCannotConfirmAnything(): void
    {
        $placement = $this->node();
        $order = new PlacementId(self::HOST, 1, 1);
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerLeadership(new MoveRuleTestConsensus(self::HOST, 1));
        PlacementTopicsFixture::receiveView($placement, self::HOST, new PlacementView(self::HOST,
            [self::OTHER => [new PeerPlacedAgentEntry('plain', null, $order, PlacementState::Started, workerStarted: true)]],
            new PlacementSnapshot(self::HOST, 1, 1, [$this->running('plain', self::OTHER, $order)])));
        self::assertSame(self::OTHER, $placement->locate('plain', null)->nodeId);

        self::assertSame(MoveObstacle::StateUnknown, $placement->moveVerdict('plain', null)->obstacle);
    }

    public function testALeaderConsensusHasAlreadyReplacedCannotConfirmAnything(): void
    {
        $placement = $this->leader();
        $this->confirm($placement, 'plain');
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerLeadership(new MoveRuleTestConsensus(self::SELF, self::TERM));
        self::assertTrue($placement->moveVerdict('plain', null)->isAllowed());

        Hilos::$cluster->registerLeadership(new MoveRuleTestConsensus(self::OTHER, self::TERM + 1));

        self::assertSame(MoveObstacle::StateUnknown, $placement->moveVerdict('plain', null)->obstacle);
    }

    /** Without hosted topics the leader has its own record and nobody's word for it. */
    public function testARecordAloneIsNotAConfirmation(): void
    {
        $record = $this->running('plain', self::HOST, new PlacementId(self::SELF, self::TERM, 1));
        $alone = new ClusterPlacement(self::SELF, new FakePlacementMesh([]), new FakePlacementExecutor());
        $alone->onBecameLeader(1000.0, self::TERM);
        $alone->registry()->put($record);
        self::assertSame(MoveObstacle::StateUnknown, $alone->moveVerdict('plain', null)->obstacle);

        // With topics the host has been heard, and it does not name this copy.
        $placement = $this->leader();
        $placement->registry()->put($record);
        self::assertSame(MoveObstacle::StateUnknown, $placement->moveVerdict('plain', null)->obstacle);
    }

    /** The order goes out, the host seats the agent, the worker reports: only the last step confirms. */
    public function testAStartIsConfirmedOnlyByItsWorker(): void
    {
        $placement = $this->leader();
        $placement->placeAgentOnNode('plain', null, self::HOST);
        $frame = $this->mesh->sent[0][1];
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $frame);
        self::assertSame(MoveObstacle::StateUnknown, $placement->moveVerdict('plain', null)->obstacle);

        $this->reports($placement, self::HOST, [
            new PeerPlacedAgentEntry('plain', null, $frame->placementId, PlacementState::Started),
        ]);
        self::assertSame(PlacementState::Started, $placement->registry()->get('plain')?->state);
        self::assertSame(MoveObstacle::StateUnknown, $placement->moveVerdict('plain', null)->obstacle);

        $this->confirm($placement, 'plain', $frame->placementId);
        self::assertTrue($placement->moveVerdict('plain', null)->isAllowed());
    }

    public function testASilentHostWithdrawsItsConfirmation(): void
    {
        $placement = $this->leader();
        $order = $this->confirm($placement, 'plain');

        $placement->noteNodeOffline(self::HOST, 1000.1);
        self::assertSame(self::HOST, $placement->registry()->get('plain')?->nodeId);
        self::assertSame(MoveObstacle::StateUnknown, $placement->moveVerdict('plain', null)->obstacle);

        $placement->noteNodeOnline(self::HOST, 1000.2);
        $this->topics->reconnect(self::HOST);
        self::assertSame(MoveObstacle::StateUnknown, $placement->moveVerdict('plain', null)->obstacle);
        $this->confirm($placement, 'plain', $order);
        self::assertTrue($placement->moveVerdict('plain', null)->isAllowed());
    }

    /**
     * In most histories these marks stand together or beside an unconfirmed record; each must
     * close the move alone.
     *
     * @param string $mark Placement field keeping one kind of unfinished operation by agent id
     */
    #[TestWith(['restartsElsewhere'])]
    #[TestWith(['restartsInPlace'])]
    #[TestWith(['forwardedRestarts'])]
    #[TestWith(['peerStops'])]
    #[TestWith(['failoverDeadlines'])]
    #[TestWith(['localStops'])]
    #[TestWith(['hostedStops'])]
    public function testEachMarkOfAnUnfinishedOperationClosesTheMoveAlone(string $mark): void
    {
        $placement = $this->leader();
        $this->confirm($placement, 'plain');
        $field = new ReflectionProperty(ClusterPlacement::class, $mark);
        self::assertSame([], $field->getValue($placement));

        $field->setValue($placement, ['plain' => []]);
        self::assertSame(MoveObstacle::StateUnknown, $placement->moveVerdict('plain', null)->obstacle);

        $field->setValue($placement, ['another' => []]);
        self::assertTrue($placement->moveVerdict('plain', null)->isAllowed());
    }

    public function testAMoveInFlightClosesTheAddressUntilTheNewHostConfirms(): void
    {
        $placement = $this->leader();
        $this->confirm($placement, 'plain');

        $placement->restartElsewhere('plain', null, self::HOST, self::OTHER);
        self::assertSame(PlacementState::Started, $placement->registry()->get('plain')?->state);
        self::assertSame(MoveObstacle::StateUnknown, $placement->moveVerdict('plain', null)->obstacle);

        $stop = $this->mesh->sent[0][1];
        self::assertInstanceOf(PeerStopAgentDTO::class, $stop);
        $this->reports($placement, self::HOST, []);
        $this->mesh->answerStopRequest($stop);
        $moved = $placement->registry()->get('plain');
        self::assertSame(self::OTHER, $moved?->nodeId);
        $this->confirm($placement, 'plain', $moved->placementId, self::OTHER);
        self::assertTrue($placement->moveVerdict('plain', null)->isAllowed());
    }

    /** The stray copy closes the address from the moment it is reported, before the leader acts on it. */
    public function testAStrayCopyClosesTheAddressUntilItsHostNoLongerReportsIt(): void
    {
        $placement = $this->leader();
        $this->confirm($placement, 'plain', new PlacementId(self::SELF, self::TERM, 5));
        $stray = $this->entry('plain', new PlacementId(self::SELF, self::TERM, 1));

        $this->topics->hosted(self::OTHER, new HostedAgentsPicture([$stray], null));
        self::assertSame([], $this->mesh->sent);
        self::assertSame(MoveObstacle::StateUnknown, $placement->moveVerdict('plain', null)->obstacle);

        $this->settle($placement, 1000.2);
        self::assertInstanceOf(PeerStopAgentDTO::class, $this->mesh->sent[0][1]);
        self::assertSame(MoveObstacle::StateUnknown, $placement->moveVerdict('plain', null)->obstacle);

        $this->reports($placement, self::OTHER, []);
        self::assertTrue($placement->moveVerdict('plain', null)->isAllowed());
    }

    /** The cleanup mark outlives its Stop here, so the mark alone cannot be the answer. */
    public function testAStrayCopyLostWithItsHostDoesNotCloseTheAddressForGood(): void
    {
        $placement = $this->leader();
        $this->confirm($placement, 'plain', new PlacementId(self::SELF, self::TERM, 5));
        $this->reports($placement, self::OTHER, [$this->entry('plain', new PlacementId(self::SELF, self::TERM, 1))]);
        self::assertSame(MoveObstacle::StateUnknown, $placement->moveVerdict('plain', null)->obstacle);

        // The isolated host may still run the copy until its grace is over.
        $placement->noteNodeOffline(self::OTHER, 1000.3);
        $this->settle($placement, 1000.3);
        self::assertSame(MoveObstacle::StateUnknown, $placement->moveVerdict('plain', null)->obstacle);
        $this->settle($placement, 1100.0);
        self::assertTrue($placement->moveVerdict('plain', null)->isAllowed());

        $placement->noteNodeOnline(self::OTHER, 1100.1);
        $this->topics->reconnect(self::OTHER);
        $this->settle($placement, 1100.1);
        self::assertSame(MoveObstacle::StateUnknown, $placement->moveVerdict('plain', null)->obstacle);

        $this->reports($placement, self::OTHER, [], 1100.2);
        self::assertArrayHasKey('plain', new ReflectionProperty($placement, 'cleanupStops')->getValue($placement));
        self::assertTrue($placement->moveVerdict('plain', null)->isAllowed());
    }

    /** A named placement waits for the picture of a node that has just joined. */
    public function testADemandStillHeldClosesTheAddress(): void
    {
        $placement = $this->leader();
        $this->confirm($placement, 'plain');
        $placement->noteNodeOnline('node-d', 1000.2);
        $this->settle($placement, 1000.2);
        self::assertTrue($placement->moveVerdict('plain', null)->isAllowed());

        $placement->placeAgentOnNode('plain', null, self::OTHER);
        self::assertSame([], $this->mesh->sent);

        self::assertSame(MoveObstacle::StateUnknown, $placement->moveVerdict('plain', null)->obstacle);
    }

    /** The former leader canceled this very order; its record arrives after the copy was adopted. */
    public function testAnOlderDecisionNotYetAppliedClosesTheAddress(): void
    {
        $placement = $this->leader();
        $order = $this->confirm($placement, 'plain', new PlacementId(self::OTHER, 1, 1));
        self::assertTrue($placement->moveVerdict('plain', null)->isAllowed());
        $canceled = new PlacementRecord('plain', null, self::HOST, PlacementState::Stopped, placementId: $order);

        $this->topics->hosted(self::OTHER, new HostedAgentsPicture([], new PlacementSnapshot(self::OTHER, 1, 9, [$canceled])));
        self::assertSame(PlacementState::Started, $placement->registry()->get('plain')?->state);
        self::assertSame(MoveObstacle::StateUnknown, $placement->moveVerdict('plain', null)->obstacle);

        $placement->tick(1000.2);
        self::assertSame(PlacementState::Stopped, $placement->registry()->get('plain')?->state);
    }

    /** The new leader once ran the agent itself, and its old copy is still going down. */
    public function testTheLeadersOwnUnfinishedStopClosesTheAddress(): void
    {
        $placement = $this->node();
        $old = new PlacementId(self::OTHER, 1, 1);
        PlacementTopicsFixture::recognize($placement, self::OTHER, 1);
        PlaceRequestFixture::receive($placement, self::OTHER, new PeerPlaceAgentDTO('plain', null, $old));
        $placement->noteAgentStarted('plain', null, placementId: $old);
        $this->executor->holdStopped = true;
        $this->mesh->holdRtWritesAnswered = true;
        $placement->stopRejectedLocalStart('plain', null, $old);
        $this->lead($placement);
        $this->confirm($placement, 'plain', new PlacementId(self::OTHER, 1, 2));
        self::assertSame(MoveObstacle::StateUnknown, $placement->moveVerdict('plain', null)->obstacle);

        // The worker is gone, and its last writes are not answered yet.
        $this->executor->releaseStopped();
        $this->settle($placement, 1000.2);
        self::assertSame(MoveObstacle::StateUnknown, $placement->moveVerdict('plain', null)->obstacle);

        $this->mesh->releaseRtWritesAnswered();
        $this->settle($placement, 1000.3);
        self::assertTrue($placement->moveVerdict('plain', null)->isAllowed());
    }

    /** The replacement worker has reported, and the restart has not been closed yet. */
    public function testARestartInPlaceClosesTheAddressUntilItEnds(): void
    {
        $placement = $this->leader();
        $placement->placeAgentOnNode('plain', null, self::SELF);
        $order = $placement->localPlacementId('plain');
        self::assertNotNull($order);
        $placement->noteAgentStarted('plain', null, placementId: $order);
        $this->settle($placement, 1000.1);
        self::assertTrue($placement->moveVerdict('plain', null)->isAllowed());

        $placement->beginInPlaceRestart('plain', null);
        $this->settle($placement, 1000.2);
        self::assertSame(MoveObstacle::StateUnknown, $placement->moveVerdict('plain', null)->obstacle);
        $placement->noteAgentStarted('plain', null, placementId: $order);
        $this->settle($placement, 1000.3);
        self::assertTrue($placement->registry()->get('plain')?->workerStarted);
        self::assertSame(MoveObstacle::StateUnknown, $placement->moveVerdict('plain', null)->obstacle);

        $placement->endInPlaceRestart('plain', null, true, '');
        self::assertTrue($placement->moveVerdict('plain', null)->isAllowed());
    }

    /** Two operators can restart the same agent, and one answer says nothing about the other request. */
    public function testEachForwardedRestartHoldsTheAddressUntilItsOwnAnswer(): void
    {
        $placement = $this->leader();
        $this->confirm($placement, 'plain');
        $first = $placement->holdForwardedRestart('plain', null);
        $second = $placement->holdForwardedRestart('plain', null);

        $first();
        $first();
        self::assertSame(MoveObstacle::StateUnknown, $placement->moveVerdict('plain', null)->obstacle);

        $second();
        self::assertTrue($placement->moveVerdict('plain', null)->isAllowed());
    }

    public function testAForwardedRestartDoesNotOutliveTheLeadershipThatSentIt(): void
    {
        $placement = $this->leader();
        $release = $placement->holdForwardedRestart('plain', null);
        $placement->onLostLeadership();
        $placement->onBecameLeader(1000.1, self::TERM + 1);
        $this->reports($placement, self::HOST, []);
        $this->reports($placement, self::OTHER, []);
        $this->confirm($placement, 'plain', new PlacementId(self::SELF, self::TERM + 1, 1));
        self::assertTrue($placement->moveVerdict('plain', null)->isAllowed());

        $placement->holdForwardedRestart('plain', null);
        $release();
        self::assertSame(MoveObstacle::StateUnknown, $placement->moveVerdict('plain', null)->obstacle);
    }

    /** The picture still names a running copy, and the fact that replaces it waits behind a held write. */
    public function testAFactTheHostHasSentAlreadyClosesTheAddressBeforeItIsApplied(): void
    {
        $placement = $this->leader();
        $this->reports($placement, self::HOST, [
            $this->entry('plain', new PlacementId(self::SELF, self::TERM, 1)), $this->entry('owner', new PlacementId(self::SELF, self::TERM, 2)),
        ]);
        self::assertTrue($placement->moveVerdict('plain', null)->isAllowed());

        $address = [PeerOrderGroup::Agent->value . ':plain' => true];
        $this->topics->session(self::HOST)->acceptIncoming(new PeerAfterHoldFrame(
            1, 1, $address, static function (): void {}, hostedAgentGroups: $address,
        ));

        self::assertSame(MoveObstacle::StateUnknown, $placement->moveVerdict('plain', null)->obstacle);
        self::assertTrue($placement->moveVerdict('owner', null)->isAllowed());
    }

    /** @return ClusterPlacement Coordinator with hosted topics, before it leads */
    private function node(): ClusterPlacement
    {
        $slots = ['slots=10'];
        $this->mesh = new FakePlacementMesh(
            [self::SELF => $slots, self::HOST => $slots, self::OTHER => $slots],
            linked: [self::HOST, self::OTHER], online: [self::SELF, self::HOST, self::OTHER],
        );
        $this->executor = new FakePlacementExecutor();
        $placement = new ClusterPlacement(self::SELF, $this->mesh, $this->executor);
        $this->topics = new PlacementTopicsFixture(self::SELF, $placement, rejoinStops: true);

        return $placement;
    }

    /** @return ClusterPlacement Leader that has heard both peers, each hosting nothing */
    private function leader(): ClusterPlacement
    {
        $placement = $this->node();
        $this->lead($placement);

        return $placement;
    }

    private function lead(ClusterPlacement $placement): void
    {
        $placement->onBecameLeader(1000.0, self::TERM);
        $this->reports($placement, self::HOST, []);
        $this->reports($placement, self::OTHER, []);
    }

    /**
     * Reports the agent as running and lets the leader take the report in.
     *
     * @param ClusterPlacement $placement Leader under test
     * @param string $agentType Agent the host runs
     * @param ?PlacementId $order Order of the copy, or null for this leader's own
     * @param string $nodeId Host of the copy
     * @return PlacementId Order now confirmed
     */
    private function confirm(ClusterPlacement $placement, string $agentType, ?PlacementId $order = null, string $nodeId = self::HOST): PlacementId
    {
        $order ??= new PlacementId(self::SELF, self::TERM, 1);
        $this->reports($placement, $nodeId, [$this->entry($agentType, $order)]);
        self::assertTrue($placement->registry()->get($agentType)?->sameAs($this->running($agentType, $nodeId, $order)));

        return $order;
    }

    /**
     * @param ClusterPlacement $placement Leader under test
     * @param string $nodeId Peer supplying its complete picture
     * @param list<PeerPlacedAgentEntry> $entries Copies it hosts
     * @param float $now Moment the leader takes the picture in
     */
    private function reports(ClusterPlacement $placement, string $nodeId, array $entries, float $now = 1000.1): void
    {
        $this->topics->hosted($nodeId, new HostedAgentsPicture($entries, null));
        $this->settle($placement, $now);
    }

    /** Applying a fact queues the same address once more, so one pass does not empty the queue. */
    private function settle(ClusterPlacement $placement, float $now): void
    {
        for ($pass = 0; $pass < 3; ++$pass) {
            $placement->tick($now);
        }
    }

    private function entry(string $agentType, PlacementId $order): PeerPlacedAgentEntry
    {
        return new PeerPlacedAgentEntry($agentType, null, $order, PlacementState::Started, workerStarted: true);
    }

    private function running(string $agentType, string $nodeId, PlacementId $order): PlacementRecord
    {
        return new PlacementRecord($agentType, null, $nodeId, PlacementState::Started, placementId: $order, workerStarted: true);
    }

    /**
     * @param class-string<Hilos> $hilosClass App class to bind as the topology source
     */
    private function bindAppClass(string $hilosClass): void
    {
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $hilosClass);
    }
}

/** Consensus that names one leader and term. */
final class MoveRuleTestConsensus implements Leadership, ConsensusInspection
{
    public function __construct(private readonly string $leader, private readonly int $term)
    {
    }

    public function amLeader(): bool
    {
        return $this->leader === 'node-a';
    }

    public function leaderId(): ?string
    {
        return $this->leader;
    }

    public function leaderWebSocketOpen(): bool
    {
        return true;
    }

    public function hasQuorum(): bool
    {
        return true;
    }

    public function term(): int
    {
        return $this->term;
    }

    public function consensusRole(): ConsensusRole
    {
        return ConsensusRole::Leader;
    }

    public function onlineMasterCount(): int
    {
        return 3;
    }

    public function masterSetSize(): int
    {
        return 3;
    }

    public function quorumSize(): int
    {
        return 2;
    }
}

/** Agent whose class claims no write. */
class MoveRulePlainAgent extends AbstractAgent
{
    public function onStop(): void
    {
    }
}

final class MoveRuleDbOwner extends MoveRulePlainAgent
{
    public const array OWNS_DB = ['rows' => [TruthSourceOperation::Update]];
}

final class MoveRuleDbRowsOwner extends MoveRulePlainAgent
{
    public const array OWNS_DB_ROWS = ['rows' => [TruthSourceOperation::Update]];
}

final class MoveRuleDbSetOwner extends MoveRulePlainAgent
{
    public const array OWNS_DB_SET = ['rows' => [TruthSourceOperation::Update]];
}

final class MoveRuleRtOwner extends MoveRulePlainAgent
{
    public const array OWNS_RT = ['states' => [TruthSourceOperation::Update]];
}

final class MoveRuleRtRowsOwner extends MoveRulePlainAgent
{
    public const array OWNS_RT_ROWS = ['states' => [TruthSourceOperation::Update]];
}

final class MoveRuleRtSetOwner extends MoveRulePlainAgent
{
    public const array OWNS_RT_SET = ['states' => [TruthSourceOperation::Update]];
}

/**
 * Project facade with one agent per answer the rule has to tell apart.
 *
 * Abstract because only its registry constant is read: nothing here builds a database.
 */
abstract class MoveRuleTestHilos extends Hilos
{
    public const array AGENTS = [
        'plain' => [AgentRegistryKey::WORKER => MoveRulePlainAgent::class, AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY],
        'pinned' => [
            AgentRegistryKey::WORKER => MoveRulePlainAgent::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
            AgentRegistryKey::PINNED => true,
        ],
        'owner' => [AgentRegistryKey::WORKER => MoveRuleDbOwner::class, AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY],
        'replica' => [AgentRegistryKey::WORKER => MoveRulePlainAgent::class, AgentRegistryKey::SCOPE => AgentScope::NODE],
        'singleton' => [AgentRegistryKey::WORKER => MoveRulePlainAgent::class],
        'busy' => [AgentRegistryKey::WORKER => MoveRulePlainAgent::class, AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY],
    ];
}

/** Project facade with one owner per width of claim, each registered under its own class name. */
abstract class MoveRuleWritersTestHilos extends Hilos
{
    public const array AGENTS = [
        MoveRuleDbOwner::class => [AgentRegistryKey::WORKER => MoveRuleDbOwner::class],
        MoveRuleDbRowsOwner::class => [AgentRegistryKey::WORKER => MoveRuleDbRowsOwner::class],
        MoveRuleDbSetOwner::class => [AgentRegistryKey::WORKER => MoveRuleDbSetOwner::class],
        MoveRuleRtOwner::class => [AgentRegistryKey::WORKER => MoveRuleRtOwner::class],
        MoveRuleRtRowsOwner::class => [AgentRegistryKey::WORKER => MoveRuleRtRowsOwner::class],
        MoveRuleRtSetOwner::class => [AgentRegistryKey::WORKER => MoveRuleRtSetOwner::class],
    ];
}
