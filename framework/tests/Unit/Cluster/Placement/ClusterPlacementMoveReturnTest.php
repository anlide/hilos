<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Placement;

use Hilos\Cluster\Exception\PlacementCapabilityException;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerPlacementRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementVerdictDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\Topic\PlacementViewPicture;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\MoveEnd;
use Hilos\Cluster\Placement\MoveObstacle;
use Hilos\Cluster\Placement\MoveOutcome;
use Hilos\Cluster\Placement\MoveVerdict;
use Hilos\Cluster\Placement\NodePlacementReading;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementRefusal;
use Hilos\Cluster\Placement\PlacementRefusalCode;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Hilos;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestMarkers;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestTls;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

/** A planned move has one end, whatever takes its agent over on the way (HIL-2779). */
final class ClusterPlacementMoveReturnTest extends TestCase
{
    private const string SELF = 'node-a';
    private const string HOST = 'node-b';
    private const string OTHER = 'node-c';
    /** Node that joins during a move, so nobody has told yet what it hosts */
    private const string JOINED = 'node-d';
    private const int TERM = 2;
    private const string SUPERSEDED = 'another placement superseded the restart';
    private const string NO_NODE = 'no capable node is available';
    private const string LOST = 'node node-b went silent during the restart';
    private const string HELD = 'a planned move has stopped the agent and no node is named yet';
    /** Past every retry: one armed between ticks is timed by the machine's clock, not by the tick's */
    private const float MUCH_LATER = 1.0e9;

    /** @var class-string<Hilos> App class bound before this test touched it */
    private string $boundAppClass;

    private FakePlacementMesh $mesh;

    private FakePlacementExecutor $executor;

    private PlacementTopicsFixture $topics;

    /** @var list<MoveEnd> Ends told to the move's caller */
    private array $ends = [];

    /** @var list<?string> Node of the agent's record at the moment each end was told */
    private array $nodesAtEnd = [];

    /** @var list<?string> Reason of the agent's record at the moment each end was told */
    private array $reasonsAtEnd = [];

    /** Raised by the move's caller once it has heard the end, or null when the caller takes it quietly */
    private ?RuntimeException $raisedAtEnd = null;

    protected function setUp(): void
    {
        $this->boundAppClass = Hilos::appClass();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, MoveRuleTestHilos::class);
    }

    protected function tearDown(): void
    {
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->boundAppClass);

        parent::tearDown();
    }

    /** The pick is made before anything is stopped, so an agent nobody else can take keeps running. */
    public function testAMoveWithoutADestinationTouchesNothing(): void
    {
        $leader = $this->leader();
        $this->confirm($leader);
        $this->mesh->placementReadings[self::OTHER] = NodePlacementReading::Blocked;
        try {
            $leader->placeAgentOnNode('plain', null, self::OTHER);
            self::fail('A blocked node takes no agent');
        } catch (PlacementCapabilityException) {
        }
        $this->settle($leader);
        $this->mesh->placementReadings[self::SELF] = NodePlacementReading::Blocked;
        $running = $leader->registry()->get('plain');
        $refusals = $leader->placementRefusals();
        self::assertCount(1, $refusals);
        self::assertSame(self::HOST, $leader->bestNodeFor('plain', null), 'Only the host itself has room');

        self::assertSame(MoveObstacle::NoDestination, $this->move($leader)->obstacle);

        $this->settle($leader);
        self::assertSame([], $this->mesh->sent);
        self::assertSame($running, $leader->registry()->get('plain'));
        self::assertSame($refusals, $leader->placementRefusals(), 'The last refusal is not replaced by the search of the move');
        self::assertSame([], $this->ends);
        self::assertTrue($leader->moveVerdict('plain', null)->isAllowed());
    }

    /** A host that only accepted the agent has not started it. */
    public function testOnlyTheWorkerOfTheNewHostEndsTheMoveAsDone(): void
    {
        $leader = $this->orderedMove();
        $order = $this->onlyStart(self::OTHER)->placementId;

        $this->reports($leader, self::OTHER, [new PeerPlacedAgentEntry('plain', null, $order, PlacementState::Started)]);
        self::assertSame(PlacementState::Started, $leader->registry()->get('plain')?->state);
        self::assertSame([], $this->ends);

        $this->reports($leader, self::OTHER, [$this->entry('plain', $order)]);
        $this->reports($leader, self::OTHER, [$this->entry('plain', $order)]);
        self::assertEquals([new MoveEnd(MoveOutcome::Moved, self::OTHER)], $this->ends);
    }

    /** Nobody confirmed that the source is empty, so its loss is an ordinary one and the picked node is forgotten. */
    public function testASourceLostBeforeItsStopIsConfirmedLeavesTheAgentToFailover(): void
    {
        $leader = $this->leader();
        $this->confirm($leader);
        self::assertTrue($this->move($leader)->isAllowed());
        $this->mesh->capabilities[self::SELF] = ['slots=1000'];
        $this->mesh->online = [self::SELF, self::OTHER];
        $leader->noteNodeOffline(self::HOST, 1000.2);

        $this->settle($leader, 1008.1);
        self::assertSame([], $this->ends);
        self::assertSame(self::HOST, $leader->registry()->get('plain')?->nodeId);
        $this->settle($leader, 1008.3);

        self::assertEquals([$this->interrupted('node node-b went silent during the restart')], $this->ends);
        self::assertSame([], $this->starts(), 'The node picked for the move is not the target of failover');
        self::assertSame([['plain', null]], $this->executor->executed);
        $this->confirmLocal($leader);
        self::assertSame(self::SELF, $leader->registry()->get('plain')?->nodeId);
        self::assertCount(1, $this->ends);
    }

    /** The order may have started the agent there, so nothing is started elsewhere before the grace is over. */
    public function testATargetLostWithTheOrderLeavesTheAgentToFailover(): void
    {
        $leader = $this->orderedMove();
        $start = $this->onlyStart(self::OTHER);
        $this->mesh->online = [self::SELF, self::HOST];
        $leader->noteNodeOffline(self::OTHER, 1000.2);
        $this->mesh->completeRequest($start, new PeerRequestOutcome(DeliveryOutcome::Unknown));

        $this->settle($leader, 1008.1);
        self::assertSame([], $this->ends);
        self::assertSame([], $this->executor->executed);
        $this->settle($leader, 1008.3);

        self::assertEquals([$this->interrupted('node node-c went silent during the restart')], $this->ends);
        self::assertSame([['plain', null]], $this->executor->executed);
        $this->confirmLocal($leader);
        self::assertSame(self::SELF, $leader->registry()->get('plain')?->nodeId);
        self::assertCount(1, $this->ends);
    }

    /**
     * Nobody has the order yet, so the move only has one node less to choose from.
     *
     * @param bool $leaves Whether the picked node goes offline; otherwise it stops taking new work
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testAPickedNodeLostWhileTheMoveIsHeldIsReplacedByAnother(bool $leaves): void
    {
        $leader = $this->heldMove();
        if ($leaves) {
            $this->mesh->online = [self::SELF, self::HOST];
            $leader->noteNodeOffline(self::OTHER, 1000.2);
        } else {
            $this->mesh->placementReadings[self::OTHER] = NodePlacementReading::Blocked;
        }
        $this->reports($leader, self::JOINED, []);
        self::assertSame([], $this->ends);
        if ($leaves) {
            self::assertSame([], $this->executor->executed, 'The node that left may still host a copy');
            $this->settle($leader, 1008.3);
        }

        self::assertSame([['plain', null]], $this->executor->executed);
        self::assertSame([], $this->starts());
        self::assertSame([], $this->ends);
        $this->confirmLocal($leader);
        self::assertEquals([new MoveEnd(MoveOutcome::Moved, self::SELF)], $this->ends);
    }

    /**
     * The next leader knows nothing of the move, and finds the agent wherever the move left it.
     *
     * @param string $stage How far the move got
     * @param ?string $nodeId Node whose copy the next leader adopts, or null when it has to start one
     */
    #[TestWith(['stop in flight', self::HOST])]
    #[TestWith(['source released', null])]
    #[TestWith(['release published', null])]
    #[TestWith(['order in flight', self::OTHER])]
    public function testALostTermEndsTheMoveAndTheNextLeaderFindsOneCopy(string $stage, ?string $nodeId): void
    {
        if ($stage === 'stop in flight') {
            $leader = $this->leader();
            $this->confirm($leader);
            self::assertTrue($this->move($leader)->isAllowed());
        } else {
            $leader = $stage === 'order in flight' ? $this->orderedMove() : $this->heldMove();
        }
        if ($stage === 'release published') {
            $this->settle($leader);
        }

        $leader->onLostLeadership();
        self::assertEquals([$this->interrupted('leadership changed during the move')], $this->ends);

        $order = match ($stage) {
            'stop in flight' => new PlacementId(self::SELF, self::TERM, 1),
            'source released', 'release published' => null,
            'order in flight' => $this->onlyStart(self::OTHER)->placementId,
        };
        $this->mesh->answerStopRequest($this->mesh->sent[0][1]);
        $copies = $nodeId === null ? [] : [$nodeId => [$this->entry('plain', $order)]];
        $this->reports($leader, self::OTHER, $copies[self::OTHER] ?? []);
        self::assertCount(1, $this->ends, 'Late answers end nothing twice');

        [$next, $mesh, $executor] = $this->nextLeader($leader->hostedAgentsPicture(), $copies);
        // The daemon declares its agents through this request as well, and it starts no second copy.
        $next->placeAgentOnBestNode('plain', null);
        $this->settle($next, 1020.0);
        self::assertSame([], $executor->executed);
        self::assertSame($nodeId === null ? [self::OTHER] : [], array_column($mesh->sent, 0));
        self::assertSame($nodeId ?? self::OTHER, $next->registry()->get('plain')?->nodeId);
    }

    /** The release of the source keeps the move outside the table that the end of the term clears. */
    public function testATermLostInsideTheReleaseOfTheSourceEndsTheMoveOnce(): void
    {
        $leader = $this->leader();
        $this->confirm($leader);
        self::assertTrue($this->move($leader)->isAllowed());
        $released = false;
        $this->onNextFactOf($leader, 'plain', function () use ($leader, &$released): void {
            self::assertNull($leader->registry()->get('plain'));
            $leader->onLostLeadership();
            self::assertSame([], $this->ends);
            $released = true;
        });

        $this->stopSource($leader);

        self::assertTrue($released);
        self::assertEquals([$this->interrupted('leadership changed during the move')], $this->ends);
        self::assertSame([], $this->starts());
        self::assertSame([], $this->executor->executed);
    }

    /**
     * An operator who takes the agent over after the source has stopped; before that, see
     * {@see ClusterPlacementPlannedMoveTest::testAnyOtherStopReplacesAPlannedOneStillOut()}.
     *
     * @param string $action What the operator does
     * @param bool $ordered Whether another node already has the order of the move
     */
    #[TestWith(['restart', true])]
    #[TestWith(['cancellation', true])]
    #[TestWith(['cancellation', false])]
    public function testAnOperatorWhoTakesTheAgentOverEndsTheMove(string $action, bool $ordered): void
    {
        $leader = $ordered ? $this->orderedMove() : $this->heldMove();
        $order = $ordered ? $this->onlyStart(self::OTHER)->placementId : null;

        if ($action === 'restart') {
            $leader->restartElsewhere('plain', null, self::OTHER, self::SELF);
        } else {
            $leader->stopAgentOnNode('plain', null, $ordered ? self::OTHER : null);
        }
        $told = [$this->interrupted($action === 'restart' ? self::SUPERSEDED : 'placement canceled')];
        self::assertEquals($told, $this->ends);

        if ($order !== null) {
            $this->reports($leader, self::OTHER, [$this->entry('plain', $order)]);
            $stop = $this->mesh->sent[2][1];
            self::assertInstanceOf(PeerStopAgentDTO::class, $stop);
            $this->reports($leader, self::OTHER, []);
            $this->mesh->answerStopRequest($stop);
        } else {
            $this->reports($leader, self::JOINED, []);
        }
        $this->settle($leader);
        self::assertEquals($told, $this->ends);
        self::assertCount($ordered ? 1 : 0, $this->starts());
        if ($action === 'restart') {
            self::assertSame([['plain', null]], $this->executor->executed);
            self::assertSame(self::SELF, $leader->registry()->get('plain')?->nodeId);
        } else {
            self::assertSame([], $this->executor->executed);
            self::assertSame(PlacementState::Stopped, $leader->registry()->get('plain')?->state);
        }
    }

    /** The operator's restart is on its way by then, so the operator hears of that restart alone. */
    public function testACallerThatThrowsAtTheEndDoesNotFailTheOperatorsRestart(): void
    {
        $leader = $this->orderedMove();
        $this->raisedAtEnd = new RuntimeException('the caller failed');
        $answers = [];

        $leader->restartElsewhere('plain', null, self::OTHER, self::SELF,
            reply: static function (?string $nodeId, ?string $failure) use (&$answers): void {
                $answers[] = [$nodeId, $failure];
            });

        self::assertEquals([$this->interrupted(self::SUPERSEDED)], $this->ends);
        self::assertSame([], $answers);
        $stop = $this->mesh->sent[2][1];
        self::assertInstanceOf(PeerStopAgentDTO::class, $stop);
        $this->reports($leader, self::OTHER, []);
        $this->mesh->answerStopRequest($stop);
        $this->confirmLocal($leader);
        self::assertSame([[self::SELF, null]], $answers);
        self::assertCount(1, $this->ends);
    }

    /**
     * The leader's own worker is stopped without a peer Stop, and started without a peer order.
     *
     * @param string $role What the leader is to the move
     */
    #[TestWith(['source'])]
    #[TestWith(['target'])]
    public function testARefusedClaimOnTheLeaderItselfEndsTheMove(string $role): void
    {
        $leader = $this->leader();
        if ($role === 'source') {
            $leader->placeAgentOnNode('plain', null, self::SELF);
            $this->confirmLocal($leader);
            $this->executor->holdStopped = true;
            self::assertTrue($this->move($leader)->isAllowed());
            self::assertSame([['plain', null]], $this->executor->revoked);
        } else {
            $this->confirm($leader);
            $this->mesh->placementReadings[self::OTHER] = NodePlacementReading::Blocked;
            self::assertTrue($this->move($leader)->isAllowed());
            $this->stopSource($leader);
        }
        self::assertSame([['plain', null]], $this->executor->executed);
        self::assertSame(self::SELF, $leader->registry()->get('plain')?->nodeId);
        self::assertSame([], $this->ends);
        $order = $leader->localPlacementId('plain');

        $leader->refusePlacement('plain', null, self::SELF);
        $told = [$this->interrupted('placement refused by the truth-source guard')];
        self::assertEquals($told, $this->ends);

        $leader->noteAgentStarted('plain', null, placementId: $order);
        $this->executor->releaseStopped();
        $this->settle($leader);
        self::assertEquals($told, $this->ends);
        self::assertSame(PlacementState::Refused, $leader->registry()->get('plain')?->state);
        self::assertSame([], $this->starts());
        self::assertCount(1, $this->executor->executed);
    }

    /**
     * Whoever asks for the agent while the move waits for a node gets the copy the move starts. The last
     * request comes when the joined node has reported, the retry is due and the move has not looked again.
     *
     * @param string $request Automatic request for the same agent
     */
    #[TestWith(['policy'])]
    #[TestWith(['demand'])]
    #[TestWith(['demand on the free address'])]
    public function testAnAutomaticRequestLeavesTheAgentToTheHeldMove(string $request): void
    {
        $leader = $this->heldMove();

        if ($request === 'policy') {
            self::assertNull($leader->placeAgentOnBestNode('plain', null));
        } elseif ($request === 'demand') {
            $this->mesh->receivePlacementRequest($leader, self::HOST, new PeerPlacementRequestDTO('plain', null, self::TERM));
        } else {
            $this->settle($leader);
            $leader->notePlacementOpen(self::OTHER, 1000.1);
            $this->onNextFactOf($leader, 'owner', function () use ($leader): void {
                $this->mesh->receivePlacementRequest($leader, self::HOST, new PeerPlacementRequestDTO('plain', null, self::TERM));
            });
            $this->reports($leader, self::JOINED, [$this->entry('owner', new PlacementId(self::SELF, self::TERM, 7))]);
        }
        $this->settle($leader);
        self::assertSame([], $this->ends);
        $this->reports($leader, self::JOINED, []);

        $start = $this->onlyStart(self::OTHER);
        self::assertSame([], $this->ends);
        self::assertSame([], $this->mesh->outcomes);
        $this->reports($leader, self::OTHER, [$this->entry('plain', $start->placementId)]);
        self::assertEquals([new MoveEnd(MoveOutcome::Moved, self::OTHER)], $this->ends);
        if ($request === 'policy') {
            return;
        }
        self::assertCount(1, $this->mesh->outcomes);
        [$asker, $answer] = $this->mesh->outcomes[0];
        self::assertSame(self::HOST, $asker);
        self::assertInstanceOf(PeerPlacementVerdictDTO::class, $answer->reply);
        self::assertSame(PlacementState::Started, $answer->reply->state);
        self::assertSame(self::OTHER, $answer->reply->nodeId);
    }

    /** A node named for the agent decides where it works, though nothing can be started there yet. */
    public function testANamedNodeEndsTheHeldMove(): void
    {
        $leader = $this->heldMove();

        $leader->placeAgentOnNode('plain', null, self::SELF);
        self::assertEquals([$this->interrupted(self::SUPERSEDED)], $this->ends);
        self::assertSame([], $this->executor->executed);

        $this->reports($leader, self::JOINED, []);
        self::assertSame([['plain', null]], $this->executor->executed);
        self::assertSame(self::SELF, $leader->registry()->get('plain')?->nodeId);
        self::assertSame([], $this->starts());
        self::assertCount(1, $this->ends);
        $this->confirmLocal($leader);
        self::assertTrue($leader->moveVerdict('plain', null)->isAllowed(), 'Nothing of the move is left at the address');
    }

    /**
     * The joined node has reported, and another of its agents is taken in first: the address is free
     * and the move has not looked at it again.
     *
     * @param string $request Who places the agent first
     * @param string $nodeId Where that request puts it
     */
    #[TestWith(['named', self::SELF])]
    #[TestWith(['policy', self::OTHER])]
    public function testARequestThatPlacesTheAgentFirstEndsTheMove(string $request, string $nodeId): void
    {
        $leader = $this->heldMove();
        $this->settle($leader);
        $this->onNextFactOf($leader, 'owner', static function () use ($leader, $request, $nodeId): void {
            if ($request === 'named') {
                $leader->placeAgentOnNode('plain', null, $nodeId);
            } else {
                self::assertSame($nodeId, $leader->placeAgentOnBestNode('plain', null));
            }
        });

        $this->reports($leader, self::JOINED, [$this->entry('owner', new PlacementId(self::SELF, self::TERM, 7))]);

        self::assertSame($nodeId, $leader->registry()->get('plain')?->nodeId);
        self::assertCount(1, [...$this->executor->executed, ...$this->starts()], 'The move sends no order of its own');
        self::assertEquals([$this->interrupted(self::SUPERSEDED)], $this->ends);
        self::assertSame([$nodeId], $this->nodesAtEnd, 'The caller hears of it after the placement that took over');
    }

    /** The move was started, so it is owed an end even when the node named instead cannot take the agent. */
    public function testANamedNodeThatRefusesTheAgentStillEndsTheMove(): void
    {
        $leader = $this->heldMove();
        $this->mesh->placementReadings[self::SELF] = NodePlacementReading::Blocked;
        $this->settle($leader);
        $refusal = null;
        $this->onNextFactOf($leader, 'owner', static function () use ($leader, &$refusal): void {
            try {
                $leader->placeAgentOnNode('plain', null, self::SELF);
            } catch (PlacementCapabilityException $raised) {
                $refusal = $raised;
            }
        });

        $this->reports($leader, self::JOINED, [$this->entry('owner', new PlacementId(self::SELF, self::TERM, 7))]);

        self::assertNotNull($refusal);
        self::assertEquals([$this->interrupted(self::SUPERSEDED)], $this->ends);
        self::assertSame(PlacementState::Unplaced, $leader->registry()->get('plain')?->state);
        self::assertSame([], $this->starts());
    }

    /**
     * Until the source is stopped, and once another node has the order, a named node changes nothing.
     *
     * @param bool $ordered Whether the order of the move is already out
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testANamedNodeDoesNotEndAMoveThatStillHoldsTheAgent(bool $ordered): void
    {
        $leader = $this->leader();
        $this->confirm($leader);
        self::assertTrue($this->move($leader)->isAllowed());
        if ($ordered) {
            $this->stopSource($leader);
        }

        $leader->placeAgentOnNode('plain', null, self::SELF);
        self::assertSame([], $this->ends);
        if (!$ordered) {
            $this->stopSource($leader);
        }

        $start = $this->onlyStart(self::OTHER);
        $this->reports($leader, self::OTHER, [$this->entry('plain', $start->placementId)]);
        self::assertSame([], $this->executor->executed);
        self::assertEquals([new MoveEnd(MoveOutcome::Moved, self::OTHER)], $this->ends);
    }

    /** The policy never returns the agent: its source is skipped even when it is the roomiest node left. */
    public function testATargetThatStoppedFittingGivesWayToAnotherNodeAndNeverToTheSource(): void
    {
        $leader = $this->leader();
        $this->confirm($leader);
        self::assertTrue($this->move($leader)->isAllowed());
        $this->mesh->placementReadings[self::OTHER] = NodePlacementReading::Blocked;
        $this->mesh->capabilities[self::HOST] = ['slots=1000'];
        self::assertSame(self::HOST, $leader->bestNodeFor('plain', null));

        $this->stopSource($leader);

        self::assertSame([['plain', null]], $this->executor->executed);
        self::assertSame([], $this->starts());
        $this->confirmLocal($leader);
        self::assertEquals([new MoveEnd(MoveOutcome::Moved, self::SELF)], $this->ends);
    }

    /**
     * No node has the order, and no node but the source is left to pick.
     *
     * @param DeliveryOutcome $outcome How the order ended on its way
     * @param ?DeliveryRefusalReason $refusal Why the node refused it
     */
    #[TestWith([DeliveryOutcome::NotDelivered, null])]
    #[TestWith([DeliveryOutcome::Expired, null])]
    #[TestWith([DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader])]
    public function testAnOrderNobodyAcceptedWithNoNodeLeftSendsTheAgentBack(DeliveryOutcome $outcome, ?DeliveryRefusalReason $refusal): void
    {
        $leader = $this->orderedMove();
        $this->mesh->placementReadings[self::OTHER] = NodePlacementReading::Blocked;
        $this->mesh->placementReadings[self::SELF] = NodePlacementReading::Blocked;

        $this->mesh->completeRequest($this->onlyStart(self::OTHER), new PeerRequestOutcome($outcome, $refusal));

        $back = $this->orderBack(2);
        self::assertEquals(new PlacementId(self::SELF, self::TERM, 1), $back->restores, 'The source hears which stopped order it takes back');
        self::assertSame([], $this->executor->executed);
        self::assertSame([], $this->ends);
        $this->reports($leader, self::HOST, [new PeerPlacedAgentEntry('plain', null, $back->placementId, PlacementState::Started)]);
        self::assertSame([], $this->ends, 'A source that only accepted the agent has not started it');
        $this->reports($leader, self::HOST, [$this->entry('plain', $back->placementId)]);
        self::assertEquals([new MoveEnd(MoveOutcome::Returned, self::HOST, reason: self::NO_NODE)], $this->ends);
        self::assertSame([self::HOST], $this->nodesAtEnd);
    }

    /** The policy picks once more after the first node declined; a second node that declines ends the picking. */
    public function testASecondPickNobodyAcceptedSendsTheAgentBack(): void
    {
        $leader = $this->orderedMove();
        $this->mesh->completeRequest($this->onlyStart(self::OTHER), new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
        self::assertSame([self::OTHER, self::OTHER], array_column($this->starts(), 0), 'The roomiest node is picked again, not the source');
        self::assertNull($this->starts()[1][1]->restores);

        $this->mesh->completeRequest($this->starts()[1][1], new PeerRequestOutcome(DeliveryOutcome::Expired));

        $back = $this->orderBack(3);
        $this->reports($leader, self::HOST, [$this->entry('plain', $back->placementId)]);
        $told = new MoveEnd(MoveOutcome::Returned, self::HOST, reason: "placement request expired on node 'node-c'");
        self::assertEquals([$told], $this->ends);
    }

    /** Only the failure of the order the move gave sends the agent back, and it does so once. */
    public function testOnlyTheFailureOfTheExactOrderSendsTheAgentBack(): void
    {
        $leader = $this->orderedMove();
        $start = $this->onlyStart(self::OTHER);
        $stopped = new PlacementId(self::SELF, self::TERM, 1);

        FakePlacementMesh::status($leader, self::OTHER, PeerAgentStatusDTO::failed(
            'plain', null, 'other', placementId: $stopped, authorityTerm: self::TERM,
        ));
        $this->settle($leader);
        self::assertCount(1, $this->starts(), 'The failure of another order proves nothing about this one');
        self::assertSame([], $this->ends);

        $this->mesh->completeRequest($start, $this->failure($start, 'boom'));
        $back = $this->orderBack(2);
        self::assertEquals($stopped, $back->restores);

        FakePlacementMesh::status($leader, self::OTHER, $this->failure($start, 'late')->reply);
        $this->settle($leader);
        self::assertCount(2, $this->starts(), 'A repeated answer orders nothing more');
        self::assertSame([], $this->ends);
        $this->reports($leader, self::HOST, [$this->entry('plain', $back->placementId)]);
        self::assertEquals([new MoveEnd(MoveOutcome::Returned, self::HOST, reason: 'boom')], $this->ends);
        FakePlacementMesh::status($leader, self::OTHER, $this->failure($start, 'late')->reply);
        $this->settle($leader, 1030.0);
        self::assertCount(1, $this->ends);
        self::assertCount(2, $this->starts());
    }

    /**
     * A handler that failed may have left work running, so the agent goes back only once that order is stopped.
     *
     * @param bool $confirmed Whether the node answered the stop
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testAFailedHandlerSendsTheAgentBackOnlyAfterItsOrderIsStopped(bool $confirmed): void
    {
        $leader = $this->orderedMove();
        $start = $this->onlyStart(self::OTHER);

        $this->mesh->completeRequest($start, new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed));
        [$nodeId, $stop] = $this->mesh->sent[2];
        self::assertSame(self::OTHER, $nodeId);
        self::assertInstanceOf(PeerStopAgentDTO::class, $stop);
        self::assertEquals($start->placementId, $stop->placementId);
        $this->settle($leader, self::MUCH_LATER);
        self::assertCount(1, $this->starts(), 'Neither the move nor the retry starts a copy while one may still run');
        self::assertSame([], $this->executor->executed);
        self::assertSame([], $this->ends);
        $failure = "placement handler failed on node 'node-c'";

        if (!$confirmed) {
            $this->mesh->completeRequest($stop, new PeerRequestOutcome(DeliveryOutcome::Unknown));
            $unstopped = "the stop of its failed start on node 'node-c' was not confirmed";
            self::assertEquals([new MoveEnd(MoveOutcome::Waiting, reason: $unstopped)], $this->ends);
            self::assertSame([$unstopped], $this->reasonsAtEnd);
            self::assertCount(1, $this->starts());
            return;
        }
        $this->mesh->answerStopRequest($stop);
        $back = $this->orderBack(2);
        $this->reports($leader, self::HOST, [$this->entry('plain', $back->placementId)]);
        self::assertEquals([new MoveEnd(MoveOutcome::Returned, self::HOST, reason: $failure)], $this->ends);
    }

    /**
     * Nobody knows whether the order started the agent, so nothing starts it anywhere until somebody does.
     *
     * @param string $proof What settles the order
     */
    #[TestWith(['worker'])]
    #[TestWith(['absence'])]
    #[TestWith(['loss'])]
    public function testAnOrderWithAnUnknownOutcomeStartsNoCopyUntilItIsSettled(string $proof): void
    {
        $leader = $this->orderedMove();
        $start = $this->onlyStart(self::OTHER);
        $this->mesh->completeRequest($start, new PeerRequestOutcome(DeliveryOutcome::Unknown));
        $this->settle($leader, 1030.0);
        self::assertCount(1, $this->starts());
        self::assertSame([], $this->executor->executed);
        self::assertSame([], $this->ends);
        self::assertSame(PlacementState::Placing, $leader->registry()->get('plain')?->state);

        if ($proof === 'worker') {
            $this->reports($leader, self::OTHER, [$this->entry('plain', $start->placementId)]);
            self::assertEquals([new MoveEnd(MoveOutcome::Moved, self::OTHER)], $this->ends);
        } elseif ($proof === 'absence') {
            $leader->noteNodeOffline(self::OTHER, 1030.1);
            $leader->noteNodeOnline(self::OTHER, 1030.2);
            $this->topics->reconnect(self::OTHER);
            $this->topics->hosted(self::OTHER, new HostedAgentsPicture([], null));
            $this->settle($leader, 1030.3);
            $back = $this->orderBack(2);
            $this->topics->hosted(self::HOST, new HostedAgentsPicture([$this->entry('plain', $back->placementId)], null));
            $this->settle($leader, 1030.4);
            self::assertEquals([new MoveEnd(MoveOutcome::Returned, self::HOST, reason: 'its worker was lost')], $this->ends);
        } else {
            $this->mesh->online = [self::SELF, self::HOST];
            $leader->noteNodeOffline(self::OTHER, 1030.1);
            $this->settle($leader, 1038.0);
            self::assertSame([], $this->ends);
            self::assertCount(1, $this->starts());
            $this->settle($leader, 1038.2);
            self::assertEquals([$this->interrupted('node node-c went silent during the restart')], $this->ends);
            self::assertSame([['plain', null]], $this->executor->executed, 'The lost copy is replaced the way any lost agent is');
        }
        self::assertCount(1, $this->ends);
    }

    /**
     * A source that cannot take the agent back leaves it waiting, with the reason of its record.
     *
     * @param bool $leaves Whether the source goes offline; otherwise it has no room left
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testASourceThatCannotTakeTheAgentBackLeavesItToTheRetry(bool $leaves): void
    {
        $leader = $this->orderedMove();
        $start = $this->onlyStart(self::OTHER);
        if ($leaves) {
            $this->mesh->online = [self::SELF, self::OTHER];
            $leader->noteNodeOffline(self::HOST, 1000.2);
        } else {
            $this->mesh->capabilities[self::HOST] = ['slots=0'];
        }

        $this->mesh->completeRequest($start, $this->failure($start, 'boom'));
        $this->settle($leader, 1000.3);

        self::assertCount(1, $this->ends);
        self::assertSame(MoveOutcome::Waiting, $this->ends[0]->outcome);
        self::assertNotNull($this->ends[0]->reason);
        self::assertNotSame('boom', $this->ends[0]->reason, 'The caller hears why the agent did not go back');
        self::assertSame([$this->ends[0]->reason], $this->reasonsAtEnd);
        self::assertSame([], $this->executor->executed);

        $this->settle($leader, self::MUCH_LATER);
        self::assertSame([self::OTHER, self::OTHER], array_column($this->starts(), 0), 'The ordinary retry places the agent by policy');
        self::assertNull($this->starts()[1][1]->restores);
        self::assertCount(1, $this->ends);
    }

    /**
     * The move orders the agent back once: what becomes of that order is the last thing the move does.
     *
     * @param string $fate What happens to the order back
     */
    #[TestWith(['failed'])]
    #[TestWith(['not delivered'])]
    #[TestWith(['unknown, then its node lost'])]
    public function testTheMoveOrdersTheAgentBackOnlyOnce(string $fate): void
    {
        [$leader, $back] = $this->returningMove();

        if ($fate === 'failed') {
            $this->mesh->completeRequest($back, $this->failure($back, 'no worker'));
            self::assertEquals([new MoveEnd(MoveOutcome::Waiting, reason: 'no worker')], $this->ends);
        } elseif ($fate === 'not delivered') {
            $this->mesh->completeRequest($back, new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
            self::assertEquals([new MoveEnd(MoveOutcome::Waiting, reason: "peer send refused for node 'node-b'")], $this->ends);
        } else {
            $this->mesh->completeRequest($back, new PeerRequestOutcome(DeliveryOutcome::Unknown));
            $this->settle($leader, 1030.0);
            self::assertSame([], $this->ends);
            self::assertCount(2, $this->starts(), 'An order back with an unknown outcome is waited for like any other');
            $this->mesh->online = [self::SELF, self::OTHER];
            $leader->noteNodeOffline(self::HOST, 1030.1);
            $this->settle($leader, 1038.0);
            self::assertSame([], $this->ends);
            $this->settle($leader, 1038.2);
            self::assertEquals([$this->interrupted(self::LOST)], $this->ends);
            self::assertCount(3, $this->starts(), 'The lost copy is replaced the way any lost agent is');
            return;
        }
        self::assertSame([$this->ends[0]->reason], $this->reasonsAtEnd);
        self::assertCount(2, $this->starts(), 'The move orders neither a second return nor another node');
        self::assertSame([], $this->executor->executed);
        $this->settle($leader, self::MUCH_LATER);
        self::assertCount(3, $this->starts(), 'The ordinary retry owns the agent from here');
        self::assertNull($this->starts()[2][1]->restores);
        self::assertCount(1, $this->ends);
    }

    /** The return had no order out yet, so the agent is not lost with its source: the retry places it. */
    public function testASourceLostWhileTheReturnIsHeldLeavesTheAgentToTheRetry(): void
    {
        $leader = $this->orderedMove();
        $start = $this->onlyStart(self::OTHER);
        $leader->noteNodeOnline(self::JOINED, 1000.1);
        $this->settle($leader);
        $this->mesh->completeRequest($start, $this->failure($start, 'boom'));
        self::assertSame([], $this->ends);

        $this->mesh->online = [self::SELF, self::OTHER];
        $leader->noteNodeOffline(self::HOST, 1000.2);

        $offline = "its source node 'node-b' is offline";
        self::assertEquals([new MoveEnd(MoveOutcome::Waiting, reason: $offline)], $this->ends);
        self::assertSame([$offline], $this->reasonsAtEnd);
        $this->reports($leader, self::JOINED, []);
        $this->settle($leader, self::MUCH_LATER);
        self::assertSame([self::OTHER, self::OTHER], array_column($this->starts(), 0));
        self::assertCount(1, $this->ends);
    }

    /** The node hosted other agents too, and they are lost with it whatever the move's caller does. */
    public function testACallerThatThrowsAtTheEndLeavesTheOtherAgentsOfTheLostNodeToFailover(): void
    {
        $leader = $this->heldReturn();
        $this->reports($leader, self::HOST, [$this->entry('owner', new PlacementId(self::SELF, self::TERM, 7))]);
        self::assertSame(self::HOST, $leader->registry()->get('owner')?->nodeId);
        $this->raisedAtEnd = new RuntimeException('the caller failed');
        $this->mesh->online = [self::SELF, self::OTHER];

        $leader->noteNodeOffline(self::HOST, 1000.2);

        self::assertEquals([new MoveEnd(MoveOutcome::Waiting, reason: "its source node 'node-b' is offline")], $this->ends);
        $this->reports($leader, self::JOINED, []);
        $this->settle($leader, 1008.1);
        self::assertSame(self::HOST, $leader->registry()->get('owner')?->nodeId, 'The grace of the lost node is not over');
        $this->settle($leader, 1008.3);
        self::assertSame(self::OTHER, $leader->registry()->get('owner')?->nodeId);
        self::assertCount(1, $this->ends);
    }

    /** The retry of the failed start comes due while the return waits for a joined node's report. */
    public function testTheRetryLeavesTheAgentToAReturnThatIsHeld(): void
    {
        $leader = $this->orderedMove();
        $start = $this->onlyStart(self::OTHER);
        $leader->noteNodeOnline(self::JOINED, 1000.1);
        $this->settle($leader);

        $this->mesh->completeRequest($start, $this->failure($start, 'boom'));
        $this->settle($leader, self::MUCH_LATER);
        self::assertCount(1, $this->starts(), 'Neither the return nor the retry orders the agent anywhere yet');
        self::assertSame([], $this->executor->executed);
        self::assertSame([], $this->ends);
        self::assertNull($leader->placeAgentOnBestNode('plain', null), 'An automatic request leaves the agent to the move');
        self::assertCount(1, $this->starts());

        $this->reports($leader, self::JOINED, []);
        $back = $this->orderBack(2);
        $this->reports($leader, self::HOST, [$this->entry('plain', $back->placementId)]);
        self::assertEquals([new MoveEnd(MoveOutcome::Returned, self::HOST, reason: 'boom')], $this->ends);
    }

    /** The leader's own worker gets the agent back without a peer order. */
    public function testTheLeaderAsTheSourceStartsTheAgentItselfAgain(): void
    {
        $leader = $this->leader();
        $leader->placeAgentOnNode('plain', null, self::SELF);
        $this->confirmLocal($leader);
        self::assertTrue($this->move($leader)->isAllowed());
        $start = $this->onlyStart(self::OTHER);
        self::assertCount(1, $this->executor->executed);

        $this->mesh->completeRequest($start, $this->failure($start, 'boom'));

        self::assertCount(2, $this->executor->executed);
        self::assertCount(1, $this->starts(), 'No frame carries the return to the leader itself');
        self::assertSame([], $this->ends);
        $this->confirmLocal($leader);
        self::assertEquals([new MoveEnd(MoveOutcome::Returned, self::SELF, reason: 'boom')], $this->ends);
    }

    /**
     * The source closed after it had stopped the agent, or the leader has lost sight of its mode.
     *
     * @param NodePlacementReading $mode What a reader knows of the source's mode
     */
    #[TestWith([NodePlacementReading::Blocked])]
    #[TestWith([NodePlacementReading::Unknown])]
    public function testAClosedSourceIsOrderedToTakeBackItsOwnAgentAndNoOtherOne(NodePlacementReading $mode): void
    {
        $leader = $this->orderedMove();
        $start = $this->onlyStart(self::OTHER);
        $this->mesh->placementReadings[self::HOST] = $mode;
        try {
            $leader->placeAgentOnNode('owner', null, self::HOST);
            self::fail('A closed node takes no other agent');
        } catch (PlacementCapabilityException) {
        }

        $this->mesh->completeRequest($start, $this->failure($start, 'boom'));

        $back = $this->orderBack(2);
        $this->reports($leader, self::HOST, [$this->entry('plain', $back->placementId)]);
        self::assertEquals([new MoveEnd(MoveOutcome::Returned, self::HOST, reason: 'boom')], $this->ends);
    }

    /** Whoever names the closed source while the return is held takes the agent over, and brings no right of return along. */
    public function testANamedOrderToTheClosedSourceIsNotItsReturn(): void
    {
        $leader = $this->heldReturn();
        $this->mesh->placementReadings[self::HOST] = NodePlacementReading::Blocked;

        $leader->placeAgentOnNode('plain', null, self::HOST);
        self::assertEquals([$this->interrupted(self::SUPERSEDED)], $this->ends);
        $this->reports($leader, self::JOINED, []);

        self::assertSame([self::OTHER, self::OTHER], array_column($this->starts(), 0), 'The closed node refused, and the retry picked another');
        self::assertCount(1, $this->ends);
    }

    /** The leader closed itself after its own agent had left, and no frame asks it again. */
    public function testAClosedLeaderAsTheSourceTakesTheAgentBack(): void
    {
        $leader = $this->leader();
        $leader->placeAgentOnNode('plain', null, self::SELF);
        $this->confirmLocal($leader);
        self::assertTrue($this->move($leader)->isAllowed());
        $start = $this->onlyStart(self::OTHER);
        $this->mesh->placementReadings[self::SELF] = NodePlacementReading::Blocked;

        $this->mesh->completeRequest($start, $this->failure($start, 'boom'));

        self::assertCount(2, $this->executor->executed);
        $this->confirmLocal($leader);
        self::assertEquals([new MoveEnd(MoveOutcome::Returned, self::SELF, reason: 'boom')], $this->ends);
    }

    /** The right of return ends with the return: the source is closed to the retry that follows, however roomy it is. */
    public function testTheRetryAfterAFailedReturnPassesTheClosedSourceBy(): void
    {
        $leader = $this->orderedMove();
        $start = $this->onlyStart(self::OTHER);
        $this->mesh->placementReadings[self::HOST] = NodePlacementReading::Blocked;
        $this->mesh->capabilities[self::HOST] = ['slots=1000'];
        $this->mesh->completeRequest($start, $this->failure($start, 'boom'));
        $back = $this->orderBack(2);

        $this->mesh->completeRequest($back, $this->failure($back, 'no worker'));
        self::assertEquals([new MoveEnd(MoveOutcome::Waiting, reason: 'no worker')], $this->ends);

        $this->settle($leader, self::MUCH_LATER);
        self::assertSame([self::OTHER, self::HOST, self::OTHER], array_column($this->starts(), 0));
        self::assertCount(1, $this->ends);
    }

    /**
     * The node checks the order against its own memory of the stop, not against the leader's word.
     *
     * @param NodePlacementReading $mode The source's reading of its own mode
     */
    #[TestWith([NodePlacementReading::Blocked])]
    #[TestWith([NodePlacementReading::Unknown])]
    public function testAClosedSourceTakesBackTheCopyItStoppedForAMove(NodePlacementReading $mode): void
    {
        [$source, $mesh, $executor] = $this->source();
        $stopped = new PlacementId(self::SELF, self::TERM, 1);
        $this->stop($mesh, $source, $stopped);
        $mesh->placementReadings[self::HOST] = $mode;
        $back = new PlacementId(self::SELF, self::TERM, 3);

        $mesh->receivePlaceRequest($source, self::SELF, new PeerPlaceAgentDTO('plain', null, $back, $stopped));

        self::assertSame([['plain', null], ['plain', null]], $executor->executed);
        self::assertEquals($back, $source->localPlacementId('plain'));
        self::assertSame(PlacementState::Started, $mesh->placeOutcomes[0][1]->reply?->state);
    }

    /** The leader repeats the stop on the session that follows a cut one; within one term that takes nothing off the memory of it. */
    public function testAClosedSourceRemembersItsStopAcrossALostSession(): void
    {
        [$source, $mesh, $executor] = $this->source();
        $stopped = new PlacementId(self::SELF, self::TERM, 1);
        $this->stop($mesh, $source, $stopped);
        $mesh->placementReadings[self::HOST] = NodePlacementReading::Blocked;
        $source->noteNodeOffline(self::SELF, 1000.1);
        $source->noteNodeOnline(self::SELF, 1000.2);
        PlacementTopicsFixture::recognize($source, self::SELF, self::TERM);
        $this->stop($mesh, $source, $stopped);
        self::assertCount(2, $mesh->outcomes);
        self::assertCount(1, $executor->revoked, 'The repeated stop has nothing left to stop');

        $mesh->receivePlaceRequest($source, self::SELF,
            new PeerPlaceAgentDTO('plain', null, new PlacementId(self::SELF, self::TERM, 3), $stopped));

        self::assertCount(2, $executor->executed);
    }

    /**
     * Without the planned stop of the named order in its memory, a closed node refuses the agent as it refuses any.
     *
     * @param string $order What the node knows of the order, and what the order says
     */
    #[TestWith(['restores nothing'])]
    #[TestWith(['restores another copy'])]
    #[TestWith(['restores a copy stopped for another reason'])]
    #[TestWith(['restores a copy stopped before the last one'])]
    #[TestWith(['restores a copy never stopped here'])]
    #[TestWith(['restores a copy stopped for the previous leader'])]
    public function testAClosedSourceRefusesAnyOtherOrder(string $order): void
    {
        [$source, $mesh, $executor] = $this->source($order !== 'restores a copy never stopped here');
        $stopped = new PlacementId(self::SELF, self::TERM, 1);
        $leaderNodeId = self::SELF;
        $id = new PlacementId(self::SELF, self::TERM, 5);
        $restores = $stopped;
        if ($order === 'restores nothing') {
            $this->stop($mesh, $source, $stopped);
            $restores = null;
        } elseif ($order === 'restores another copy') {
            $this->stop($mesh, $source, $stopped);
            $restores = new PlacementId(self::SELF, self::TERM, 2);
        } elseif ($order === 'restores a copy stopped for another reason') {
            $this->stop($mesh, $source, $stopped, planned: false);
        } elseif ($order === 'restores a copy stopped before the last one') {
            $this->stop($mesh, $source, $stopped);
            $later = new PlacementId(self::SELF, self::TERM, 3);
            $mesh->receivePlaceRequest($source, self::SELF, new PeerPlaceAgentDTO('plain', null, $later));
            self::assertEquals($later, $source->localPlacementId('plain'));
            $this->stop($mesh, $source, $later, planned: false);
        } elseif ($order === 'restores a copy stopped for the previous leader') {
            $this->stop($mesh, $source, $stopped);
            $leaderNodeId = self::OTHER;
            $id = new PlacementId(self::OTHER, self::TERM + 1, 1);
            PlacementTopicsFixture::recognize($source, self::OTHER, self::TERM + 1);
        }
        $mesh->placementReadings[self::HOST] = NodePlacementReading::Blocked;
        $executed = $executor->executed;
        $mesh->placeOutcomes = [];

        $mesh->receivePlaceRequest($source, $leaderNodeId, new PeerPlaceAgentDTO('plain', null, $id, $restores));

        self::assertSame($executed, $executor->executed);
        self::assertSame([PlacementRefusalCode::PlacementBlocked], $this->refusalCodes($mesh));
    }

    /**
     * Only the mode is waived: a source that lost a tag or its room since the stop cannot run the agent.
     *
     * @param list<string> $capabilities What the source declares by the time of the return
     * @param PlacementRefusalCode $code What it refuses the agent for
     */
    #[TestWith([['slots=10'], PlacementRefusalCode::MissingCapabilities])]
    #[TestWith([['gpu', 'slots=0'], PlacementRefusalCode::InsufficientCapacity])]
    public function testAClosedSourceStillChecksTheTagsAndTheRoomOfItsReturn(array $capabilities, PlacementRefusalCode $code): void
    {
        [$source, $mesh, $executor] = $this->source();
        $stopped = new PlacementId(self::SELF, self::TERM, 1);
        $this->stop($mesh, $source, $stopped);
        $mesh->placementReadings[self::HOST] = NodePlacementReading::Blocked;
        $mesh->capabilities[self::HOST] = $capabilities;

        $mesh->receivePlaceRequest($source, self::SELF,
            new PeerPlaceAgentDTO('plain', null, new PlacementId(self::SELF, self::TERM, 3), $stopped));

        self::assertCount(1, $executor->executed);
        self::assertSame([$code], $this->refusalCodes($mesh));
    }

    /** The leader and the source are two coordinators here, and each passes its own closed gate. */
    public function testAClosedSourceRunsTheAgentAgainAfterTheMoveFailed(): void
    {
        [$source, $sourceMesh] = $this->source();
        $leader = $this->leader();
        $this->confirm($leader);
        self::assertTrue($this->move($leader)->isAllowed());
        $sourceMesh->placementReadings[self::HOST] = $this->mesh->placementReadings[self::HOST] = NodePlacementReading::Blocked;
        $stop = $this->mesh->sent[0][1];
        self::assertInstanceOf(PeerStopAgentDTO::class, $stop);
        $sourceMesh->receiveStopRequest($source, self::SELF, $stop);
        self::assertNull($source->localPlacementId('plain'));
        $this->topics->hosted(self::HOST, $source->hostedAgentsPicture());
        $this->mesh->completeRequest($stop, $sourceMesh->outcomes[0][1]);
        $start = $this->onlyStart(self::OTHER);
        $this->mesh->completeRequest($start, $this->failure($start, 'boom'));
        $back = $this->orderBack(2);

        $sourceMesh->receivePlaceRequest($source, self::SELF, $back);
        $this->mesh->completeRequest($back, $sourceMesh->placeOutcomes[0][1]);
        self::assertSame([], $this->ends);
        $source->noteAgentStarted('plain', null, placementId: $back->placementId);
        $this->topics->hosted(self::HOST, $source->hostedAgentsPicture());
        $this->settle($leader);

        self::assertEquals([new MoveEnd(MoveOutcome::Returned, self::HOST, reason: 'boom')], $this->ends);
        self::assertEquals($back->placementId, $source->localPlacementId('plain'));
    }

    /** The next leader knows nothing of the return: it restores no order on anybody. */
    public function testALostTermEndsTheReturnAndTheNextLeaderRestoresNothing(): void
    {
        [$leader, $back] = $this->returningMove();

        $leader->onLostLeadership();
        self::assertEquals([$this->interrupted('leadership changed during the move')], $this->ends);
        $this->mesh->completeRequest($back, $this->failure($back, 'late'));
        $this->settle($leader);
        self::assertCount(1, $this->ends, 'Late answers end nothing twice');

        [$next, $mesh] = $this->nextLeader($leader->hostedAgentsPicture());
        $next->placeAgentOnBestNode('plain', null);
        $this->settle($next, 1020.0);
        $orders = array_values(array_filter($mesh->sent, static fn (array $sent): bool => $sent[1] instanceof PeerPlaceAgentDTO));
        self::assertCount(1, $orders);
        self::assertNull($orders[0][1]->restores);
    }

    /**
     * Nobody declares this agent and nobody asks for it, so the next leader knows of it only from the last published view.
     *
     * @param string $held What the ended term was holding when it published that view
     */
    #[TestWith(['move'])]
    #[TestWith(['return'])]
    #[TestWith(['return after another copy'])]
    #[TestWith(['move whose order was taken back'])]
    public function testTheNextLeaderPlacesTheAgentOfAHeldMoveByItself(string $held): void
    {
        $leader = match ($held) {
            'move' => $this->heldMove(),
            'move whose order was taken back' => $this->orderTakenBack(),
            'return' => $this->heldReturn(),
            'return after another copy' => $this->heldReturnAfterAnotherCopy(),
        };
        $orders = count($this->starts());
        $this->settle($leader);

        $leader->onLostLeadership();
        self::assertEquals([$this->interrupted('leadership changed during the move')], $this->ends);

        [$next, $mesh, $executor] = $this->nextLeader($leader->hostedAgentsPicture());
        $this->settle($next, self::MUCH_LATER);
        self::assertSame([self::OTHER], array_column($mesh->sent, 0));
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $mesh->sent[0][1]);
        self::assertNull($mesh->sent[0][1]->restores);
        self::assertSame([], $executor->executed);
        self::assertCount($orders, $this->starts());
        self::assertCount(1, $this->ends);
    }

    /** The order went out after the last view the next leader has, so the waiting agent of that view already runs. */
    public function testTheNextLeaderAdoptsTheCopyAHeldMoveHasStartedSince(): void
    {
        $leader = $this->heldMove();
        $this->settle($leader);
        $published = $this->topics->original->snapshot()->picture;
        self::assertInstanceOf(PlacementViewPicture::class, $published);
        self::assertSame(PlacementState::Unplaced, $published->view?->placementSnapshot->record('plain')?->state);
        $this->reports($leader, self::JOINED, []);
        $start = $this->onlyStart(self::OTHER);

        [$next, $mesh, $executor] = $this->nextLeader(
            new HostedAgentsPicture([], $published->view->placementSnapshot), [self::OTHER => [$this->entry('plain', $start->placementId)]],
        );
        $this->settle($next, self::MUCH_LATER);

        self::assertSame([], $mesh->sent);
        self::assertSame([], $executor->executed);
        self::assertSame(self::OTHER, $next->registry()->get('plain')?->nodeId);
        self::assertSame(PlacementState::Started, $next->registry()->get('plain')?->state);
    }

    /** Retries and freed room find a waiting agent, and leave it to the move that holds it. */
    public function testTheRetryLeavesTheAgentToAHeldMove(): void
    {
        $leader = $this->heldMove();

        $this->settle($leader, self::MUCH_LATER);
        self::assertSame([], $this->starts());
        self::assertSame([], $this->executor->executed);
        self::assertSame(self::HELD, $leader->registry()->get('plain')?->reason);
        self::assertSame([], $this->ends);

        $this->reports($leader, self::JOINED, []);
        $start = $this->onlyStart(self::OTHER);
        $this->reports($leader, self::OTHER, [$this->entry('plain', $start->placementId)]);
        self::assertEquals([new MoveEnd(MoveOutcome::Moved, self::OTHER)], $this->ends);
    }

    /** The record belongs to a planned move: an operator's restart held at the same point keeps its own rules. */
    public function testAHeldRestartOfAnOperatorLeavesNoRecordOfAMove(): void
    {
        $leader = $this->leader();
        $this->confirm($leader);
        $leader->noteNodeOnline(self::JOINED, 1000.1);
        $this->settle($leader);
        $leader->restartElsewhere('plain', null, self::HOST, self::OTHER, reply: static function (): void {});

        $this->stopSource($leader);
        self::assertNull($leader->registry()->get('plain'));
        self::assertSame([], $this->starts());

        $this->reports($leader, self::JOINED, []);
        $this->onlyStart(self::OTHER);
    }

    /** The other node lost the ordered copy and still runs an older one: that one is stopped before the agent goes back. */
    public function testAnotherCopyOnTheTargetIsStoppedBeforeTheAgentGoesBack(): void
    {
        [$leader, $stop] = $this->anotherCopy();
        $this->settle($leader, self::MUCH_LATER);
        self::assertCount(1, $this->starts(), 'Nothing is started while the older copy may run');
        self::assertSame([], $this->executor->executed);
        self::assertSame([], $this->ends);

        $this->reports($leader, self::OTHER, []);
        $this->mesh->answerStopRequest($stop);
        $this->settle($leader, self::MUCH_LATER);

        $back = $this->orderBack(2);
        $this->reports($leader, self::HOST, [$this->entry('plain', $back->placementId)]);
        self::assertEquals([new MoveEnd(MoveOutcome::Returned, self::HOST, reason: 'its worker was lost')], $this->ends);
        self::assertCount(2, $this->starts());
    }

    /** The node answers the order itself with the end of its worker, so there is no failure text to go by. */
    public function testATargetWhoseWorkerDiedBeforeItsFirstAnswerSendsTheAgentBack(): void
    {
        $leader = $this->orderedMove();
        $start = $this->onlyStart(self::OTHER);

        $this->mesh->completeRequest($start, new PeerRequestOutcome(DeliveryOutcome::Done,
            reply: PeerAgentStatusDTO::stopped('plain', null, $start->placementId, self::TERM)));

        $back = $this->orderBack(2);
        $this->reports($leader, self::HOST, [$this->entry('plain', $back->placementId)]);
        self::assertEquals([new MoveEnd(MoveOutcome::Returned, self::HOST, reason: 'its worker was lost')], $this->ends);
    }

    /**
     * The leader picked itself, and its own worker died with the agent.
     *
     * @param bool $confirmed Whether the worker had confirmed the agent, which ends the move
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testALeaderWhoseWorkerDiedSendsTheAgentBackOnlyBeforeTheMoveIsDone(bool $confirmed): void
    {
        $leader = $this->leader();
        $this->confirm($leader);
        $this->mesh->placementReadings[self::OTHER] = NodePlacementReading::Blocked;
        self::assertTrue($this->move($leader)->isAllowed());
        $this->stopSource($leader);
        self::assertSame([['plain', null]], $this->executor->executed);
        if ($confirmed) {
            $this->confirmLocal($leader);
        }
        $done = [new MoveEnd(MoveOutcome::Moved, self::SELF)];
        self::assertEquals($confirmed ? $done : [], $this->ends);

        $leader->noteAgentStopped('plain', null);
        $this->settle($leader);

        if ($confirmed) {
            self::assertEquals($done, $this->ends);
            self::assertSame([], $this->starts());
            self::assertNull($leader->registry()->get('plain'), 'An agent that stops on its own is forgotten as any other');
            return;
        }
        $back = $this->onlyStart(self::HOST);
        self::assertEquals(new PlacementId(self::SELF, self::TERM, 1), $back->restores);
        $this->reports($leader, self::HOST, [$this->entry('plain', $back->placementId)]);
        self::assertEquals([new MoveEnd(MoveOutcome::Returned, self::HOST, reason: 'its worker was lost')], $this->ends);
        self::assertCount(1, $this->executor->executed);
    }

    /**
     * Whoever asked for the agent hears where it runs in the end, and nothing before that.
     *
     * @param string $asked When the request came
     * @param string $failure How the start elsewhere failed
     */
    #[TestWith(['before the failure', 'failed'])]
    #[TestWith(['before the failure', 'worker lost'])]
    #[TestWith(['before the failure', 'not accepted'])]
    #[TestWith(['before the failure', 'handler failed'])]
    #[TestWith(['while the return is held', 'failed'])]
    public function testARequestDuringAFailedMoveIsAnsweredOnceTheAgentIsBack(string $asked, string $failure): void
    {
        $leader = $this->failedMoveWithRequest($asked, $failure);
        $this->settle($leader, self::MUCH_LATER);
        self::assertSame([], $this->mesh->outcomes, 'The agent is on its way back');

        $this->reports($leader, self::JOINED, []);
        $starts = $this->starts();
        $back = $this->orderBack(count($starts));
        self::assertSame([], $this->mesh->outcomes);
        $this->reports($leader, self::HOST, [$this->entry('plain', $back->placementId)]);

        self::assertSame(MoveOutcome::Returned, $this->ends[0]->outcome);
        $answer = $this->onlyAnswer();
        self::assertSame(PlacementState::Started, $answer->state);
        self::assertSame(self::HOST, $answer->nodeId);
    }

    /**
     * The agent was asked for while the older copy was being stopped, before the return could be held.
     *
     * @param bool $asked Whether a node asks for the agent at all
     * @param bool $due Whether freed room makes the agent's retry due while the return is held
     */
    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function testARequestLeavesAReturnHeldAfterAnotherCopyToTheMove(bool $asked, bool $due): void
    {
        $leader = $this->heldReturnAfterAnotherCopy($asked);
        if ($due) {
            $leader->notePlacementOpen(self::OTHER, 1000.1);
        }
        self::assertSame([], $this->ends);
        self::assertSame([], $this->mesh->outcomes);

        $this->reports($leader, self::JOINED, []);
        $back = $this->orderBack(2);
        self::assertSame([], $this->mesh->outcomes);
        $this->reports($leader, self::HOST, [$this->entry('plain', $back->placementId)]);

        self::assertEquals([new MoveEnd(MoveOutcome::Returned, self::HOST, reason: 'its worker was lost')], $this->ends);
        self::assertCount(2, $this->starts());
        self::assertSame([], $this->executor->executed);
        if (!$asked) {
            self::assertSame([], $this->mesh->outcomes);
            return;
        }
        $answer = $this->onlyAnswer();
        self::assertSame(PlacementState::Started, $answer->state);
        self::assertSame(self::HOST, $answer->nodeId);
    }

    /** The return came to nothing, so whoever asked hears why the agent waits, once and with the reason of the move's end. */
    public function testARequestDuringAFailedMoveIsAnsweredWhenTheReturnFails(): void
    {
        $leader = $this->failedMoveWithRequest('while the return is held', 'failed');
        $this->mesh->online = [self::SELF, self::OTHER];

        $leader->noteNodeOffline(self::HOST, 1000.2);
        $this->settle($leader);

        self::assertSame(MoveOutcome::Waiting, $this->ends[0]->outcome);
        $answer = $this->onlyAnswer();
        self::assertSame(PlacementState::Failed, $answer->state);
        self::assertSame($this->ends[0]->reason, $answer->reason);
    }

    /**
     * The order was taken back before its node had it, so the move picks again, and never the source.
     *
     * @param string $event What happened while the order waited for its turn in the node's session
     * @param ?string $nodeId Peer the move orders next, or null when the leader starts the agent itself
     */
    #[TestWith(['nothing', self::OTHER])]
    #[TestWith(['a node joined', self::OTHER])]
    #[TestWith(['a node joined and the picked one closed', null])]
    #[TestWith(['the picked node left', null])]
    public function testAnOrderTakenBackBeforeItsNodeHadItLeavesTheMoveItsNextPick(string $event, ?string $nodeId): void
    {
        if ($event === 'nothing') {
            $leader = $this->unsentOrder();
            $this->mesh->releasePlaceAdmissions();
        } elseif ($event === 'the picked node left') {
            $leader = $this->unsentOrder();
            $this->mesh->online = [self::SELF, self::HOST];
            $leader->noteNodeOffline(self::OTHER, 1000.2);
            $this->mesh->releasePlaceAdmissions();
            $this->settle($leader, 1008.3);
        } else {
            $leader = $this->orderTakenBack();
            if ($nodeId === null) {
                $this->mesh->placementReadings[self::OTHER] = NodePlacementReading::Blocked;
            }
            $this->reports($leader, self::JOINED, []);
        }

        self::assertSame([], $this->ends);
        if ($nodeId === null) {
            self::assertSame([['plain', null]], $this->executor->executed);
            self::assertSame([], $this->starts());
            $this->confirmLocal($leader);
            self::assertEquals([new MoveEnd(MoveOutcome::Moved, self::SELF)], $this->ends);
            return;
        }
        $start = $this->onlyStart($nodeId);
        $this->reports($leader, $nodeId, [$this->entry('plain', $start->placementId)]);
        self::assertEquals([new MoveEnd(MoveOutcome::Moved, $nodeId)], $this->ends);
    }

    /** The order was taken back, and the policy got the free address before the move looked at it again. */
    public function testAPlacementThatTakesTheAddressOfAnOrderTakenBackEndsTheMove(): void
    {
        $leader = $this->orderTakenBack();
        $this->settle($leader);
        $this->onNextFactOf($leader, 'owner', static function () use ($leader): void {
            self::assertSame(self::OTHER, $leader->placeAgentOnBestNode('plain', null));
        });

        $this->reports($leader, self::JOINED, [$this->entry('owner', new PlacementId(self::SELF, self::TERM, 7))]);

        self::assertEquals([$this->interrupted(self::SUPERSEDED)], $this->ends);
        self::assertSame([self::OTHER], $this->nodesAtEnd, 'The caller hears of it after the placement that took over');
        $start = $this->onlyStart(self::OTHER);
        $this->reports($leader, self::OTHER, [$this->entry('plain', $start->placementId)]);
        self::assertCount(1, $this->ends);
        self::assertEquals(new PlacementRecord('plain', null, self::OTHER, PlacementState::Started, placementId: $start->placementId,
            workerStarted: true), $leader->registry()->get('plain'), 'The copy that took the address is left where it is');
        self::assertCount(1, array_filter($this->mesh->sent, static fn (array $sent): bool => $sent[1] instanceof PeerStopAgentDTO),
            'Only the source was ever stopped');
    }

    /**
     * No node had the order, and the move waits to pick again when the node picked first is lost.
     *
     * @param bool $leaves Whether the picked node goes offline; otherwise a joined node has told nothing yet
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testAPickedNodeLostAfterAnOrderNobodyAcceptedIsReplacedByAnother(bool $leaves): void
    {
        $leader = $this->orderedMove();
        $start = $this->onlyStart(self::OTHER);
        if ($leaves) {
            $this->mesh->online = [self::SELF, self::HOST];
            $leader->noteNodeOffline(self::OTHER, 1000.2);
        } else {
            $leader->noteNodeOnline(self::JOINED, 1000.1);
            $this->settle($leader);
        }

        $this->mesh->completeRequest($start, new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
        $this->settle($leader);
        self::assertSame([], $this->ends);
        self::assertCount(1, $this->starts());

        if (!$leaves) {
            $this->reports($leader, self::JOINED, []);
            self::assertSame([self::OTHER, self::OTHER], array_column($this->starts(), 0));
            $this->reports($leader, self::OTHER, [$this->entry('plain', $this->starts()[1][1]->placementId)]);
            self::assertEquals([new MoveEnd(MoveOutcome::Moved, self::OTHER)], $this->ends);
            return;
        }
        $this->settle($leader, 1008.3);
        self::assertSame([], $this->ends);
        self::assertSame([['plain', null]], $this->executor->executed);
        $this->confirmLocal($leader);
        self::assertEquals([new MoveEnd(MoveOutcome::Moved, self::SELF)], $this->ends);
    }

    /**
     * The source is stopped and gone: the move goes on to the node it picked once the grace of the source is over.
     *
     * @param bool $held Whether the source left after its stop was confirmed; otherwise it confirmed the stop as it was leaving
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testASourceLostAfterItsStopLeavesTheMoveItsPick(bool $held): void
    {
        if ($held) {
            $leader = $this->heldMove();
            $this->mesh->online = [self::SELF, self::OTHER];
            $leader->noteNodeOffline(self::HOST, 1000.2);
            $this->reports($leader, self::JOINED, []);
        } else {
            $leader = $this->leader();
            $this->confirm($leader);
            self::assertTrue($this->move($leader)->isAllowed());
            $this->mesh->online = [self::SELF, self::OTHER];
            $leader->noteNodeOffline(self::HOST, 1000.2);
            $stop = $this->mesh->sent[0][1];
            self::assertInstanceOf(PeerStopAgentDTO::class, $stop);
            $this->mesh->answerStopRequest($stop);
            $this->settle($leader);
        }

        $this->settle($leader, 1008.3);

        self::assertSame([], $this->ends);
        $start = $this->onlyStart(self::OTHER);
        $this->reports($leader, self::OTHER, [$this->entry('plain', $start->placementId)]);
        self::assertEquals([new MoveEnd(MoveOutcome::Moved, self::OTHER)], $this->ends);
    }

    /**
     * The source lost its link while it was stopping the agent, and no other node can take the agent.
     *
     * @param bool $asked Whether a node asks for the agent before the source is back
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testARequestOpenBeforeTheStopIsConfirmedLeavesTheAgentToTheMove(bool $asked): void
    {
        $leader = $this->leader();
        $this->confirm($leader);
        self::assertTrue($this->move($leader)->isAllowed());
        $leader->noteNodeOffline(self::HOST, 1000.2);
        if ($asked) {
            $this->mesh->receivePlacementRequest($leader, self::OTHER, new PeerPlacementRequestDTO('plain', null, self::TERM));
        }
        $leader->noteNodeOnline(self::HOST, 1000.3);
        $this->topics->reconnect(self::HOST);
        $this->mesh->placementReadings[self::OTHER] = $this->mesh->placementReadings[self::SELF] = NodePlacementReading::Blocked;

        $this->reports($leader, self::HOST, []);

        $back = $this->orderBack(1);
        self::assertSame([], $this->ends);
        self::assertSame([], $this->mesh->outcomes);
        $this->reports($leader, self::HOST, [$this->entry('plain', $back->placementId)]);
        self::assertEquals([new MoveEnd(MoveOutcome::Returned, self::HOST, reason: self::NO_NODE)], $this->ends);
        if ($asked) {
            $answer = $this->onlyAnswer();
            self::assertSame(PlacementState::Started, $answer->state);
            self::assertSame(self::HOST, $answer->nodeId);
        }
    }

    /**
     * The order back was taken back before the source had it, so the move gives it again.
     *
     * @param bool $asked Whether the other node asked for the agent before its older copy was stopped
     * @param string $event What happened while the order waited for its turn in the source's session
     */
    #[TestWith([false, 'a node joined'])]
    #[TestWith([true, 'a node joined'])]
    #[TestWith([true, 'nothing'])]
    #[TestWith([true, 'the request was withdrawn'])]
    public function testAnOrderBackTakenBackBeforeTheSourceHadItIsGivenAgain(bool $asked, string $event): void
    {
        [$leader, $stop] = $this->anotherCopy();
        $session = $asked ? $this->openRequest($leader) : null;
        $this->mesh->holdPlaceAdmission = true;
        $this->reports($leader, self::OTHER, []);
        $this->mesh->answerStopRequest($stop);
        self::assertSame(self::HOST, $leader->registry()->get('plain')?->nodeId, 'The order back waits for its turn in the session');
        if ($event === 'a node joined') {
            $leader->noteNodeOnline(self::JOINED, 1000.4);
            $this->settle($leader);
        } elseif ($event === 'the request was withdrawn') {
            $session?->releaseDeferredReplies();
        }

        $this->mesh->releasePlaceAdmissions();
        $this->settle($leader);
        if ($event === 'a node joined') {
            self::assertCount(1, $this->starts());
            $this->reports($leader, self::JOINED, []);
        }

        $back = $this->orderBack(2);
        self::assertSame([], $this->ends);
        self::assertSame([], $this->mesh->outcomes);
        $this->reports($leader, self::HOST, [$this->entry('plain', $back->placementId)]);
        self::assertEquals([new MoveEnd(MoveOutcome::Returned, self::HOST, reason: 'its worker was lost')], $this->ends);
        self::assertSame([], $this->executor->executed);
        if (!$asked || $event === 'the request was withdrawn') {
            self::assertSame([], $this->mesh->outcomes);
            return;
        }
        $answer = $this->onlyAnswer();
        self::assertSame(PlacementState::Started, $answer->state);
        self::assertSame(self::HOST, $answer->nodeId);
    }

    /**
     * The order back was taken back because the request it went out with is gone, and no other fact follows:
     * the move wakes itself on the master's event loop and gives the order again.
     */
    public function testAnOrderBackTakenBackIsGivenAgainWithoutAnyOtherFact(): void
    {
        [$leader, $stop] = $this->anotherCopy();
        $request = $this->openRequest($leader);
        $this->mesh->holdPlaceAdmission = true;
        $this->reports($leader, self::OTHER, []);
        $this->mesh->answerStopRequest($stop);
        $loop = new EventLoop();
        try {
            new ReflectionProperty($leader, 'tickNow')->setValue($leader, 1000.5);
            $leader->attachEventLoop($loop);
            for ($pass = 0; $leader->hasReadyWork(); ++$pass) {
                self::assertLessThan(10, $pass, 'The leader comes to rest');
                $leader->dispatchReady();
            }
            $request->releaseDeferredReplies();
            self::assertFalse($leader->hasReadyWork());

            $this->mesh->releasePlaceAdmissions();

            self::assertSame([], array_slice($this->starts(), 1), 'The order was taken back');
            self::assertTrue($leader->hasReadyWork());
            $leader->dispatchReady();
            $this->orderBack(2);
            self::assertSame([], $this->ends);
        } finally {
            $leader->detachEventLoop();
            $loop->close();
        }
    }

    /**
     * The source blinked before the move looked at its address again. That was the end of the move, and the policy
     * has placed the agent since, so the wake the move has left behind has nothing more to tell.
     */
    public function testAWakeLeftByAnEndedMoveTellsItsCallerNothing(): void
    {
        [$leader, $stop] = $this->anotherCopy();
        $this->mesh->holdPlaceAdmission = true;
        $this->reports($leader, self::OTHER, []);
        $this->mesh->answerStopRequest($stop);
        $leader->noteNodeOnline(self::JOINED, 1000.4);
        $this->settle($leader);
        $this->mesh->releasePlaceAdmissions();
        self::assertCount(1, $this->starts(), 'The order back was taken back');
        $leader->noteNodeOffline(self::HOST, 1000.5);
        $told = [new MoveEnd(MoveOutcome::Waiting, reason: "its source node 'node-b' is offline")];
        self::assertEquals($told, $this->ends);
        $leader->noteNodeOnline(self::HOST, 1000.6);
        $this->topics->reconnect(self::HOST);
        foreach ([self::HOST, self::JOINED] as $nodeId) {
            $this->topics->hosted($nodeId, new HostedAgentsPicture([], null));
        }
        self::assertSame(self::OTHER, $leader->placeAgentOnBestNode('plain', null));

        $this->settle($leader, 1000.7);

        self::assertEquals($told, $this->ends);
        self::assertSame([self::OTHER, self::OTHER], array_column($this->starts(), 0));
        $placed = $this->starts()[1][1];
        self::assertEquals(new PlacementRecord('plain', null, self::OTHER, PlacementState::Placing, placementId: $placed->placementId),
            $leader->registry()->get('plain'));
    }

    /** The master moved to another event loop as the held move was giving its order: the move goes on there. */
    public function testAHeldMoveGivesItsOrderAcrossAChangeOfTheEventLoop(): void
    {
        $leader = $this->heldMove();
        $loop = new EventLoop();
        try {
            $leader->setHoldWake(static function (?string $agentId) use ($leader, $loop): void {
                if ($agentId === 'plain' && $leader->registry()->get('plain')?->state === PlacementState::Placing) {
                    $leader->setHoldWake(null);
                    $leader->attachEventLoop($loop);
                }
            });

            $this->reports($leader, self::JOINED, []);

            $start = $this->onlyStart(self::OTHER);
            self::assertSame([], $this->ends);
            $this->reports($leader, self::OTHER, [$this->entry('plain', $start->placementId)]);
            self::assertEquals([new MoveEnd(MoveOutcome::Moved, self::OTHER)], $this->ends);
        } finally {
            $leader->detachEventLoop();
            $loop->close();
        }
    }

    /**
     * The order back has not entered the source's session when the source goes offline.
     *
     * @param bool $leaves Whether the source goes offline at all
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testASourceLostBeforeItHadTheOrderBackLeavesTheAgentToTheRetry(bool $leaves): void
    {
        $leader = $this->orderedMove();
        $start = $this->onlyStart(self::OTHER);
        $this->mesh->holdPlaceAdmission = true;
        $this->mesh->completeRequest($start, $this->failure($start, 'boom'));
        self::assertSame(self::HOST, $leader->registry()->get('plain')?->nodeId, 'The order back waits for its turn in the session');
        if ($leaves) {
            $this->mesh->online = [self::SELF, self::OTHER];
            $leader->noteNodeOffline(self::HOST, 1000.2);
        }

        $this->mesh->releasePlaceAdmissions();
        $this->settle($leader);

        if (!$leaves) {
            $back = $this->orderBack(2);
            $this->reports($leader, self::HOST, [$this->entry('plain', $back->placementId)]);
            self::assertEquals([new MoveEnd(MoveOutcome::Returned, self::HOST, reason: 'boom')], $this->ends);
            return;
        }
        $offline = "its source node 'node-b' is offline";
        self::assertEquals([new MoveEnd(MoveOutcome::Waiting, reason: $offline)], $this->ends);
        self::assertSame([$offline], $this->reasonsAtEnd);
        $this->settle($leader, self::MUCH_LATER);
        self::assertSame([self::OTHER, self::OTHER], array_column($this->starts(), 0), 'The ordinary retry places the agent by policy');
        self::assertCount(1, $this->ends);
    }

    /**
     * The other node went silent with its older copy still to be stopped. Once its grace is over it has fenced
     * itself, so no copy is left there and the agent goes back to its source.
     *
     * @param string $event What the other node did before the order back entered the source's session
     */
    #[TestWith(['stayed away'])]
    #[TestWith(['came back'])]
    #[TestWith(['came back and left again'])]
    public function testATargetLostWithItsOlderCopyLeavesTheOrderBackToTheEndOfItsGrace(string $event): void
    {
        [$leader] = $this->anotherCopy();
        $this->mesh->online = [self::SELF, self::HOST];
        $leader->noteNodeOffline(self::OTHER, 1000.5);
        $this->settle($leader, 1008.4);
        self::assertSame(self::OTHER, $leader->registry()->get('plain')?->nodeId, 'The older copy may still run');
        $this->mesh->holdPlaceAdmission = true;
        $this->settle($leader, 1008.6);
        self::assertSame(self::HOST, $leader->registry()->get('plain')?->nodeId, 'The order back waits for its turn in the session');
        self::assertCount(1, $this->starts());
        if ($event !== 'stayed away') {
            $leader->noteNodeOnline(self::OTHER, 1008.7);
        }
        if ($event === 'came back and left again') {
            $leader->noteNodeOffline(self::OTHER, 1008.8);
        }

        $this->mesh->releasePlaceAdmissions();
        $this->settle($leader, 1008.9);
        if ($event !== 'stayed away') {
            self::assertCount(1, $this->starts(), 'Nobody knows again what the other node hosts');
            self::assertSame([], $this->ends);
        }
        if ($event === 'came back') {
            $this->mesh->online = [self::SELF, self::HOST, self::OTHER];
            $this->topics->reconnect(self::OTHER);
            $this->topics->hosted(self::OTHER, new HostedAgentsPicture([], null));
        }
        $this->settle($leader, 1016.9);

        $back = $this->orderBack(2);
        self::assertSame([], $this->ends);
        $this->topics->hosted(self::HOST, new HostedAgentsPicture([$this->entry('plain', $back->placementId)], null));
        $this->settle($leader, 1017.0);
        self::assertEquals([new MoveEnd(MoveOutcome::Returned, self::HOST, reason: 'its worker was lost')], $this->ends);
        $this->settle($leader, self::MUCH_LATER);
        self::assertCount(1, $this->ends);
        self::assertCount(2, $this->starts());
        self::assertSame([], $this->executor->executed);
    }

    /** The grace of the other node is over, and its source has no room for the agent any more: the move ends with the agent waiting. */
    public function testASourceFullWhenTheGraceOfTheTargetIsOverLeavesTheAgentToTheRetry(): void
    {
        [$leader] = $this->anotherCopy();
        $this->mesh->online = [self::SELF, self::HOST];
        $this->mesh->capabilities[self::HOST] = [];
        $leader->noteNodeOffline(self::OTHER, 1000.5);
        $this->settle($leader, 1008.4);
        self::assertSame([], $this->ends);

        $this->settle($leader, 1008.6);

        self::assertCount(1, $this->ends);
        self::assertSame(MoveOutcome::Waiting, $this->ends[0]->outcome);
        self::assertSame($leader->registry()->get('plain')?->reason, $this->ends[0]->reason);
        self::assertCount(1, $this->starts());
        self::assertSame([], $this->executor->executed);
        $this->settle($leader, self::MUCH_LATER);
        self::assertSame([['plain', null]], $this->executor->executed, 'The ordinary retry places the agent by policy');
        self::assertCount(1, $this->ends);
    }

    /**
     * @param bool $hosts Whether it already runs the agent under the leader's first order
     * @return array{ClusterPlacement, FakePlacementMesh, FakePlacementExecutor} Source of the move with its own ports
     */
    private function source(bool $hosts = true): array
    {
        $mesh = new FakePlacementMesh([self::HOST => ['gpu', 'slots=10']],
            linked: [self::SELF, self::OTHER], online: [self::SELF, self::HOST, self::OTHER]);
        $executor = new FakePlacementExecutor(['gpu']);
        $source = new ClusterPlacement(self::HOST, $mesh, $executor);
        PlacementTopicsFixture::recognize($source, self::SELF, self::TERM);
        if ($hosts) {
            $order = new PlacementId(self::SELF, self::TERM, 1);
            PlaceRequestFixture::receive($source, self::SELF, new PeerPlaceAgentDTO('plain', null, $order));
            $source->noteAgentStarted('plain', null, placementId: $order);
            self::assertEquals($order, $source->localPlacementId('plain'));
        }

        return [$source, $mesh, $executor];
    }

    /** The leader stops the copy on the source, for a move unless said otherwise. */
    private function stop(FakePlacementMesh $mesh, ClusterPlacement $source, PlacementId $order, bool $planned = true): void
    {
        $mesh->receiveStopRequest($source, self::SELF,
            new PeerStopAgentDTO('plain', null, self::TERM, "stop-{$order->sequence}", $order, $planned));
        self::assertNull($source->localPlacementId('plain'));
    }

    /** @return list<PlacementRefusalCode> Why the node refused the one order it has answered */
    private function refusalCodes(FakePlacementMesh $mesh): array
    {
        self::assertCount(1, $mesh->placeOutcomes);
        $reply = $mesh->placeOutcomes[0][1]->reply;
        self::assertInstanceOf(PeerAgentStatusDTO::class, $reply);
        self::assertSame(PlacementState::Failed, $reply->state);

        return array_map(static fn (PlacementRefusal $refusal): PlacementRefusalCode => $refusal->reasonCode, $reply->refusals);
    }

    /**
     * @param HostedAgentsPicture $previous What the previous leader hosts, with the last view it has published
     * @param array<string, list<PeerPlacedAgentEntry>> $copies Copies of the agent that peers run, by node id
     * @return array{ClusterPlacement, FakePlacementMesh, FakePlacementExecutor} Leader of the next term, on the joined node
     */
    private function nextLeader(HostedAgentsPicture $previous, array $copies = []): array
    {
        $mesh = new FakePlacementMesh([self::JOINED => ['slots=50'], self::OTHER => ['slots=100']],
            linked: [self::SELF, self::HOST, self::OTHER], online: [self::SELF, self::HOST, self::OTHER, self::JOINED]);
        $executor = new FakePlacementExecutor();
        $next = new ClusterPlacement(self::JOINED, $mesh, $executor);
        $topics = new PlacementTopicsFixture(self::JOINED, $next, rejoinStops: true);
        $next->onBecameLeader(1001.0, self::TERM + 1);
        $topics->hosted(self::SELF, $previous);
        foreach ([self::HOST, self::OTHER] as $peer) {
            $topics->hosted($peer, new HostedAgentsPicture($copies[$peer] ?? [], null));
        }
        $this->settle($next, 1001.1);

        return [$next, $mesh, $executor];
    }

    /**
     * A move is listed from the stop of the old copy to the worker of the new one.
     *
     * @param bool $held Whether a node that has not told what it hosts holds the choice after the stop
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testAMoveIsListedByItsStageUntilTheNewWorkerConfirms(bool $held): void
    {
        $leader = $this->leader();
        $this->confirm($leader);
        self::assertSame([], $leader->pendingMoves());
        if ($held) {
            $leader->noteNodeOnline(self::JOINED, 1000.1);
            $this->settle($leader);
        }
        self::assertTrue($this->move($leader)->isAllowed());
        $this->assertListed($leader, self::OTHER, 'stopping');

        $this->stopSource($leader);
        if ($held) {
            $this->assertListed($leader, self::OTHER, 'choosing');
            $this->mesh->capabilities[self::JOINED] = [];
            $this->reports($leader, self::JOINED, []);
        }
        $start = $this->onlyStart(self::OTHER);
        $this->assertListed($leader, self::OTHER, 'starting');

        $this->reports($leader, self::OTHER, [$this->entry('plain', $start->placementId)]);
        self::assertSame([], $leader->pendingMoves());
        self::assertEquals([new MoveEnd(MoveOutcome::Moved, self::OTHER)], $this->ends);
    }

    /** A move whose start failed says why, all the way until the source has the agent again. */
    public function testAFailedMoveIsListedAsReturningWithItsReason(): void
    {
        [$leader, $back] = $this->returningMove();
        $this->assertListed($leader, self::HOST, 'returning', 'boom');

        $this->reports($leader, self::HOST, [$this->entry('plain', $back->placementId)]);
        self::assertSame([], $leader->pendingMoves());
    }

    /**
     * The only pending move, as the row an inspection shows.
     *
     * @param ClusterPlacement $leader Leader that keeps the move
     * @param string $toNodeId Node the agent is to run on at this stage
     * @param string $stage Stage word of the row
     * @param ?string $reason Why the start elsewhere failed
     */
    private function assertListed(ClusterPlacement $leader, string $toNodeId, string $stage, ?string $reason = null): void
    {
        self::assertSame([[
            'agentType' => 'plain', 'agentIndex' => null, 'agentId' => 'plain',
            'fromNodeId' => self::HOST, 'toNodeId' => $toNodeId, 'stage' => $stage, 'reason' => $reason,
        ]], array_map(static fn ($move): array => $move->toArray(), $leader->pendingMoves()));
    }

    /** @return array{ClusterPlacement, PeerPlaceAgentDTO} Leader whose move failed on the other node, and its order back to the source */
    private function returningMove(): array
    {
        $leader = $this->orderedMove();
        $start = $this->onlyStart(self::OTHER);
        $this->mesh->completeRequest($start, $this->failure($start, 'boom'));

        return [$leader, $this->orderBack(2)];
    }

    /** @param int $orders How many orders the leader has sent by now, the one back to the source last */
    private function orderBack(int $orders): PeerPlaceAgentDTO
    {
        $starts = $this->starts();
        self::assertCount($orders, $starts);
        [$nodeId, $back] = $starts[$orders - 1];
        self::assertSame(self::HOST, $nodeId);
        self::assertNotNull($back->restores);

        return $back;
    }

    /** @return PeerRequestOutcome The node's answer that this exact order failed */
    private function failure(PeerPlaceAgentDTO $start, string $error): PeerRequestOutcome
    {
        return new PeerRequestOutcome(DeliveryOutcome::Done, reply: PeerAgentStatusDTO::failed(
            'plain', null, $error, placementId: $start->placementId, authorityTerm: self::TERM,
        ));
    }

    /** @return ClusterPlacement Leader whose move has stopped the source and waits to learn what a joined node hosts */
    private function heldMove(): ClusterPlacement
    {
        $leader = $this->leader();
        $this->confirm($leader);
        $leader->noteNodeOnline(self::JOINED, 1000.1);
        $this->settle($leader);
        self::assertTrue($this->move($leader)->isAllowed());
        $this->stopSource($leader);
        self::assertEquals(new PlacementRecord('plain', null, null, PlacementState::Unplaced, self::HELD), $leader->registry()->get('plain'));
        self::assertSame([], $leader->placementRefusals(), 'Nobody has refused the agent');
        self::assertSame([], $this->starts());

        return $leader;
    }

    /** @return ClusterPlacement Leader whose move failed on the other node and waits to learn what a joined node hosts */
    private function heldReturn(): ClusterPlacement
    {
        $leader = $this->orderedMove();
        $start = $this->onlyStart(self::OTHER);
        $leader->noteNodeOnline(self::JOINED, 1000.1);
        $this->settle($leader);
        $this->mesh->completeRequest($start, $this->failure($start, 'boom'));
        self::assertCount(1, $this->starts());
        self::assertSame('boom', $leader->registry()->get('plain')?->reason, 'The record of the failed start stays');

        return $leader;
    }

    /**
     * @param bool $asked Whether the other node asks for the agent before its older copy is stopped
     * @return ClusterPlacement The same, where the other node lost the ordered copy and has just stopped an older one
     */
    private function heldReturnAfterAnotherCopy(bool $asked = false): ClusterPlacement
    {
        [$leader, $stop] = $this->anotherCopy();
        if ($asked) {
            $this->mesh->receivePlacementRequest($leader, self::OTHER, new PeerPlacementRequestDTO('plain', null, self::TERM));
        }
        $leader->noteNodeOnline(self::JOINED, 1000.4);
        $this->settle($leader);
        $this->reports($leader, self::OTHER, []);
        $this->mesh->answerStopRequest($stop);
        self::assertCount(1, $this->starts());

        return $leader;
    }

    /**
     * The other node restarted: it came back without the ordered copy and with an older one, left from before the move.
     *
     * @return array{ClusterPlacement, PeerStopAgentDTO} Leader, and the stop it owes to the older copy
     */
    private function anotherCopy(): array
    {
        $leader = $this->orderedMove();
        $older = new PlacementId(self::OTHER, self::TERM - 1, 5);
        $leader->noteNodeOffline(self::OTHER, 1000.2);
        $leader->noteNodeOnline(self::OTHER, 1000.3);
        $this->topics->reconnect(self::OTHER);
        $this->reports($leader, self::OTHER, [$this->entry('plain', $older)]);
        [$nodeId, $stop] = $this->mesh->sent[2];
        self::assertSame(self::OTHER, $nodeId);
        self::assertInstanceOf(PeerStopAgentDTO::class, $stop);
        self::assertEquals($older, $stop->placementId);

        return [$leader, $stop];
    }

    /**
     * @param string $asked When another node asks for the agent
     * @param string $failure How the start elsewhere failed
     * @return ClusterPlacement Leader whose return waits to learn what a joined node hosts, with the request still open
     */
    private function failedMoveWithRequest(string $asked, string $failure): ClusterPlacement
    {
        $leader = $this->orderedMove();
        $start = $this->onlyStart(self::OTHER);
        $request = new PeerPlacementRequestDTO('plain', null, self::TERM);
        if ($asked === 'before the failure') {
            $this->mesh->receivePlacementRequest($leader, self::OTHER, $request);
        }
        $leader->noteNodeOnline(self::JOINED, 1000.1);
        $this->settle($leader);
        if ($failure === 'not accepted') {
            $this->mesh->placementReadings[self::OTHER] = $this->mesh->placementReadings[self::SELF] = NodePlacementReading::Blocked;
        }
        $this->mesh->completeRequest($start, match ($failure) {
            'failed' => $this->failure($start, 'boom'),
            'worker lost' => new PeerRequestOutcome(DeliveryOutcome::Done,
                reply: PeerAgentStatusDTO::stopped('plain', null, $start->placementId, self::TERM)),
            'not accepted' => new PeerRequestOutcome(DeliveryOutcome::NotDelivered),
            'handler failed' => new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed),
        });
        if ($failure === 'handler failed') {
            $stop = $this->mesh->sent[2][1];
            self::assertInstanceOf(PeerStopAgentDTO::class, $stop);
            $this->settle($leader);
            self::assertSame([], $this->mesh->outcomes, 'The failed order is still being stopped');
            $this->mesh->answerStopRequest($stop);
        }
        if ($asked === 'while the return is held') {
            $this->mesh->receivePlacementRequest($leader, self::OTHER, $request);
        }
        self::assertCount(1, $this->starts());
        self::assertSame([], $this->ends);

        return $leader;
    }

    /** @return PeerNodeSession Session of the other node, which has just asked for the agent and may take the request back */
    private function openRequest(ClusterPlacement $leader): PeerNodeSession
    {
        $session = new PeerNodeSession(
            new PeerServer('127.0.0.1', 0, NodeIdentity::of(self::SELF, self::SELF, NodeRole::Master, []), [],
                PeerTestTls::unread(), PeerTestMarkers::shared()),
            self::OTHER, self::OTHER, self::OTHER, static function (): void {},
        );
        $reply = new PeerRequestReply(function (PeerRequestOutcome $outcome): void {
            $this->mesh->outcomes[] = [self::OTHER, $outcome];
        }, $session->deferredReplies);
        $leader->onPlacementRequest(self::OTHER, new PeerPlacementRequestDTO('plain', null, self::TERM), $reply);
        $reply->returned();

        return $session;
    }

    /** @return PeerPlacementVerdictDTO The one answer to the node that asked for the agent */
    private function onlyAnswer(): PeerPlacementVerdictDTO
    {
        self::assertCount(1, $this->mesh->outcomes);
        [$asker, $answer] = $this->mesh->outcomes[0];
        self::assertSame(self::OTHER, $asker);
        self::assertInstanceOf(PeerPlacementVerdictDTO::class, $answer->reply);

        return $answer->reply;
    }

    /** @return ClusterPlacement Leader whose move has stopped the source and ordered the start on the other node */
    private function orderedMove(): ClusterPlacement
    {
        $leader = $this->leader();
        $this->confirm($leader);
        self::assertTrue($this->move($leader)->isAllowed());
        $this->stopSource($leader);
        $this->onlyStart(self::OTHER);

        return $leader;
    }

    /** @return ClusterPlacement Leader whose move has stopped the source, with its order waiting for a turn in the other node's session */
    private function unsentOrder(): ClusterPlacement
    {
        $leader = $this->leader();
        $this->confirm($leader);
        $this->mesh->holdPlaceAdmission = true;
        self::assertTrue($this->move($leader)->isAllowed());
        $this->stopSource($leader);
        self::assertSame(self::OTHER, $leader->registry()->get('plain')?->nodeId);
        self::assertSame([], $this->starts());

        return $leader;
    }

    /** @return ClusterPlacement The same, where a node joined meanwhile and the order was taken back until it tells what it hosts */
    private function orderTakenBack(): ClusterPlacement
    {
        $leader = $this->unsentOrder();
        $leader->noteNodeOnline(self::JOINED, 1000.1);
        $this->settle($leader);
        $this->mesh->releasePlaceAdmissions();
        self::assertSame([], $this->starts());
        self::assertSame([], $this->ends);
        self::assertEquals(new PlacementRecord('plain', null, null, PlacementState::Unplaced, self::HELD), $leader->registry()->get('plain'),
            'The next leader finds the agent from the moment the order is gone');

        return $leader;
    }

    /** @return ClusterPlacement Leader that has heard both peers, each hosting nothing */
    private function leader(): ClusterPlacement
    {
        // The other node has the most room and the first host the least: the policy never returns an agent there.
        $this->mesh = new FakePlacementMesh(
            [self::SELF => ['slots=50'], self::HOST => ['slots=10'], self::OTHER => ['slots=100']],
            linked: [self::HOST, self::OTHER], online: [self::SELF, self::HOST, self::OTHER],
        );
        $this->executor = new FakePlacementExecutor();
        $leader = new ClusterPlacement(self::SELF, $this->mesh, $this->executor);
        $this->topics = new PlacementTopicsFixture(self::SELF, $leader, rejoinStops: true);
        $leader->onBecameLeader(1000.0, self::TERM);
        $this->reports($leader, self::HOST, []);
        $this->reports($leader, self::OTHER, []);

        return $leader;
    }

    private function move(ClusterPlacement $leader): MoveVerdict
    {
        return $leader->movePlanned('plain', null, function (MoveEnd $end) use ($leader): void {
            $this->ends[] = $end;
            $this->nodesAtEnd[] = $leader->registry()->get('plain')?->nodeId;
            $this->reasonsAtEnd[] = $leader->registry()->get('plain')?->reason;
            if ($this->raisedAtEnd !== null) {
                throw $this->raisedAtEnd;
            }
        });
    }

    /** The source reports the agent gone and answers the Stop. */
    private function stopSource(ClusterPlacement $leader): void
    {
        [$nodeId, $stop] = $this->mesh->sent[0];
        self::assertSame(self::HOST, $nodeId);
        self::assertInstanceOf(PeerStopAgentDTO::class, $stop);
        $this->reports($leader, self::HOST, []);
        $this->mesh->answerStopRequest($stop);
    }

    private function interrupted(string $reason): MoveEnd
    {
        return new MoveEnd(MoveOutcome::Interrupted, reason: $reason);
    }

    /** @return list<array{string, PeerPlaceAgentDTO}> Orders sent to peers */
    private function starts(): array
    {
        return array_values(array_filter($this->mesh->sent, static fn (array $sent): bool => $sent[1] instanceof PeerPlaceAgentDTO));
    }

    /** @param string $nodeId Peer the one order went to */
    private function onlyStart(string $nodeId): PeerPlaceAgentDTO
    {
        self::assertSame([$nodeId], array_column($this->starts(), 0));

        return $this->starts()[0][1];
    }

    /** Runs the action once, while the leader takes in a fact about another agent. */
    private function onNextFactOf(ClusterPlacement $leader, string $agentType, callable $action): void
    {
        $leader->setHoldWake(static function (?string $agentId) use ($leader, $agentType, $action): void {
            if ($agentId === $agentType) {
                $leader->setHoldWake(null);
                $action();
            }
        });
    }

    /** The host's worker has the agent under the leader's first order. */
    private function confirm(ClusterPlacement $leader): void
    {
        $this->reports($leader, self::HOST, [$this->entry('plain', new PlacementId(self::SELF, self::TERM, 1))]);
    }

    /** The leader's own worker has the agent. */
    private function confirmLocal(ClusterPlacement $leader): void
    {
        $leader->noteAgentStarted('plain', null, placementId: $leader->localPlacementId('plain'));
        $this->settle($leader);
    }

    /** @param list<PeerPlacedAgentEntry> $entries Copies the peer hosts */
    private function reports(ClusterPlacement $leader, string $nodeId, array $entries): void
    {
        $this->topics->hosted($nodeId, new HostedAgentsPicture($entries, null));
        $this->settle($leader);
    }

    /** Applying a fact queues the same address once more, so one pass does not empty the queue. */
    private function settle(ClusterPlacement $leader, float $now = 1000.1): void
    {
        for ($pass = 0; $pass < 3; ++$pass) {
            $leader->tick($now);
        }
    }

    private function entry(string $agentType, PlacementId $order): PeerPlacedAgentEntry
    {
        return new PeerPlacedAgentEntry($agentType, null, $order, PlacementState::Started, workerStarted: true);
    }
}
