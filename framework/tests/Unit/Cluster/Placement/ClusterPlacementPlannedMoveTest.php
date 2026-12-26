<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Placement;

use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerPlacementRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementVerdictDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\MoveEnd;
use Hilos\Cluster\Placement\MoveObstacle;
use Hilos\Cluster\Placement\MoveOutcome;
use Hilos\Cluster\Placement\MoveVerdict;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Hilos;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/** A planned move asks the host about its worker and leaves a busy one alone (HIL-2775). */
final class ClusterPlacementPlannedMoveTest extends TestCase
{
    private const string SELF = 'node-a';
    private const string HOST = 'node-b';
    private const string OTHER = 'node-c';
    private const int TERM = 2;
    private const int BUSY_UNTIL_MS = 1_800_000_000_000;

    /** @var class-string<Hilos> App class bound before this test touched it */
    private string $boundAppClass;

    private FakePlacementMesh $mesh;

    private FakePlacementExecutor $executor;

    private PlacementTopicsFixture $topics;

    /** @var list<MoveEnd> Ends told to the moves' caller */
    private array $ends = [];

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

    public function testAnObstacleStartsNothing(): void
    {
        $leader = $this->leader();
        $this->confirm($leader, 'pinned');

        self::assertSame(MoveObstacle::Pinned, $this->move($leader, 'pinned')->obstacle);
        self::assertSame(MoveObstacle::StateUnknown, $this->move($leader)->obstacle);

        self::assertSame([], $this->mesh->sent);
        self::assertSame([], $this->executor->revoked);
        self::assertSame([], $this->ends);
    }

    /** The leader reads its own worker, so nothing has to be called off. */
    public function testABusyLeaderRefusesTheMoveOfItsOwnAgent(): void
    {
        $leader = $this->leader();
        $leader->placeAgentOnNode('plain', null, self::SELF);
        $order = $leader->localPlacementId('plain');
        self::assertNotNull($order);
        $leader->noteAgentStarted('plain', null, placementId: $order);
        $this->settle($leader);
        $this->executor->busyUntilMs = self::BUSY_UNTIL_MS;

        $refused = $this->move($leader);
        self::assertSame(MoveObstacle::Busy, $refused->obstacle);
        self::assertSame(self::BUSY_UNTIL_MS, $refused->busyUntilMs);
        self::assertSame([], $this->executor->revoked);
        self::assertTrue($leader->moveVerdict('plain', null)->isAllowed());

        $this->executor->busyUntilMs = null;
        self::assertTrue($this->move($leader)->isAllowed());
        self::assertSame([['plain', null]], $this->executor->revoked);
        self::assertSame(self::OTHER, $leader->registry()->get('plain')?->nodeId);
        self::assertSame([], $this->ends, 'The new worker has not confirmed the agent yet');
    }

    /** The host declares the operation after the leader's verdict, and only the host knows of it. */
    public function testABusyHostCallsTheMoveOffAndKeepsTheAgent(): void
    {
        $leader = $this->leader();
        $this->confirm($leader);
        $running = $leader->registry()->get('plain');
        [$host, $hostMesh, $hostExecutor] = $this->host($running->placementId);
        self::assertTrue($leader->moveVerdict('plain', null)->isAllowed());
        $hostExecutor->busyUntilMs = self::BUSY_UNTIL_MS;

        self::assertTrue($this->move($leader)->isAllowed());
        $stop = $this->stopSent(0);
        self::assertTrue($stop->planned);
        self::assertSame(MoveObstacle::StateUnknown, $leader->moveVerdict('plain', null)->obstacle);
        $hostMesh->receiveStopRequest($host, self::SELF, $stop);
        $refusal = $hostMesh->outcomes[0][1];
        self::assertEquals(new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::Busy, until: self::BUSY_UNTIL_MS), $refusal);
        $this->mesh->completeRequest($stop, $refusal);
        $this->mesh->completeRequest($stop, $refusal);

        self::assertEquals([$this->calledOff()], $this->ends);
        self::assertSame($running, $leader->registry()->get('plain'));
        $this->settle($leader);
        self::assertSame($running, $leader->registry()->get('plain'));
        self::assertCount(1, $this->mesh->sent, 'Nothing was started on the target');
        self::assertTrue($leader->moveVerdict('plain', null)->isAllowed());
        self::assertSame([], $hostExecutor->revoked);
        self::assertTrue($host->localPlacementId('plain')?->equals($running->placementId));
    }

    /** An address on its way out is not offered, so the caller waits for whichever end the move has. */
    public function testDemandHeldByTheStopIsAnsweredWithTheOldHost(): void
    {
        $leader = $this->leader();
        $this->confirm($leader);
        $this->move($leader);
        $this->mesh->receivePlacementRequest($leader, self::OTHER, new PeerPlacementRequestDTO('plain', null, self::TERM));
        $this->settle($leader);
        self::assertSame([], $this->mesh->outcomes);

        $this->refuseBusy($this->stopSent(0));

        self::assertCount(1, $this->mesh->outcomes);
        [$asker, $answer] = $this->mesh->outcomes[0];
        self::assertSame(self::OTHER, $asker);
        self::assertInstanceOf(PeerPlacementVerdictDTO::class, $answer->reply);
        self::assertSame(PlacementState::Started, $answer->reply->state);
        self::assertSame(self::HOST, $answer->reply->nodeId);
    }

    /** The move belongs to its caller, so nobody who restarts agents hears how it ended. */
    public function testAPlannedMoveStartsTheAgentOnTheNodeThePolicyPicks(): void
    {
        $sink = new RestartTestSink();
        $leader = $this->leader($sink);
        $this->mesh->capabilities[self::HOST] = ['slots=1000'];
        $this->confirm($leader);
        self::assertSame(self::HOST, $leader->bestNodeFor('plain', null), 'The policy alone would pick the host itself');

        self::assertTrue($this->move($leader)->isAllowed());
        $this->reports($leader, self::HOST, []);
        $this->mesh->answerStopRequest($this->stopSent(0));

        [$target, $start] = $this->mesh->sent[1];
        self::assertSame(self::OTHER, $target);
        self::assertInstanceOf(PeerPlaceAgentDTO::class, $start);
        self::assertSame([], $this->ends);
        $this->reports($leader, self::OTHER, [$this->entry('plain', $start->placementId)]);
        self::assertSame(self::OTHER, $leader->registry()->get('plain')?->nodeId);
        self::assertTrue($leader->moveVerdict('plain', null)->isAllowed());
        self::assertEquals([new MoveEnd(MoveOutcome::Moved, self::OTHER)], $this->ends);
        self::assertSame([], $sink->placed);
        self::assertSame([], $sink->notPlaced);
    }

    /**
     * Whoever has to stop the agent now cannot be refused for a planned Stop that is still out.
     *
     * @param string $reason Who takes the address over
     * @param string $told What the move's caller hears
     */
    #[TestWith(['restart', 'another placement superseded the restart'])]
    #[TestWith(['cancellation', 'placement canceled'])]
    #[TestWith(['truth-source refusal', 'placement refused by the truth-source guard'])]
    public function testAnyOtherStopReplacesAPlannedOneStillOut(string $reason, string $told): void
    {
        $leader = $this->leader();
        $this->confirm($leader);
        $this->move($leader);
        $planned = $this->stopSent(0);

        match ($reason) {
            'restart' => $leader->restartElsewhere('plain', null, self::HOST, self::SELF),
            'cancellation' => $leader->stopAgentOnNode('plain', null, self::HOST),
            'truth-source refusal' => $leader->refusePlacement('plain', null, self::HOST,
                sendRefusedStop: fn (PeerStopAgentDTO $stop) => $this->mesh->sent[] = [self::HOST, $stop]),
        };
        self::assertCount(2, $this->mesh->sent);
        $stop = $this->stopSent(1);
        self::assertFalse($stop->planned);
        self::assertNotSame($planned->stopId, $stop->stopId);
        self::assertTrue($planned->placementId->equals($stop->placementId));

        $before = $leader->registry()->get('plain');
        $this->refuseBusy($planned);
        self::assertSame($before, $leader->registry()->get('plain'));
        self::assertSame(MoveObstacle::StateUnknown, $leader->moveVerdict('plain', null)->obstacle);
        $this->mesh->answerStopRequest($stop);
        self::assertEquals([new MoveEnd(MoveOutcome::Interrupted, reason: $told)], $this->ends);
        if ($reason !== 'restart') {
            return;
        }
        self::assertSame(self::SELF, $leader->registry()->get('plain')?->nodeId, 'The restart still ends where it was sent');
    }

    /** Only a planned Stop can be refused as busy; the answer means nothing to another one. */
    public function testAnOrdinaryStopIsNotCalledOffByABusyAnswer(): void
    {
        $leader = $this->leader();
        $this->confirm($leader);
        $leader->restartElsewhere('plain', null, self::HOST, self::OTHER);

        $this->refuseBusy($this->stopSent(0));
        $this->settle($leader);

        self::assertSame(MoveObstacle::StateUnknown, $leader->moveVerdict('plain', null)->obstacle);
        $this->topics->reconnect(self::HOST);
        $this->mesh->completeRequest($this->stopSent(1),
            new PeerRequestOutcome(DeliveryOutcome::Done, reply: $this->stopSent(1)->stoppedStatus()), 1);
        $this->reports($leader, self::HOST, []);
        $moved = $leader->registry()->get('plain');
        self::assertNotNull($moved);
        self::assertNotSame(self::HOST, $moved->nodeId, 'The Stop was still owed');
    }

    /** The host's new session gets the same command again, and only its own answer counts there. */
    public function testAReturningHostGetsTheSamePlannedStop(): void
    {
        $leader = $this->leader();
        $order = $this->confirm($leader);
        $this->move($leader);
        $stop = $this->stopSent(0);
        $leader->noteNodeOffline(self::HOST, 1000.2);
        $leader->noteNodeOnline(self::HOST, 1000.3);
        $this->topics->reconnect(self::HOST);
        self::assertSame($stop, $this->stopSent(1));

        $this->refuseBusy($stop);
        self::assertSame([], $this->ends);
        $this->refuseBusy($stop, 1);
        self::assertEquals([$this->calledOff()], $this->ends);

        $this->confirm($leader, order: $order);
        self::assertTrue($leader->moveVerdict('plain', null)->isAllowed());
        $this->settle($leader, 1100.0);
        self::assertSame(self::HOST, $leader->registry()->get('plain')?->nodeId, 'No failover is left behind');
        self::assertCount(1, $this->ends);
    }

    /** @param bool $planned Whether the leader marked the Stop; the other half of the condition is missing */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testAHostStopsAnAgentUnlessAPlannedStopMeetsABusyWorker(bool $planned): void
    {
        $order = new PlacementId(self::SELF, self::TERM, 1);
        [$host, $mesh, $executor] = $this->host($order);
        $executor->busyUntilMs = $planned ? null : self::BUSY_UNTIL_MS;
        $stop = new PeerStopAgentDTO('plain', null, self::TERM, 'stop', $order, $planned);

        $mesh->receiveStopRequest($host, self::SELF, $stop);

        self::assertSame([['plain', null]], $executor->revoked);
        self::assertEquals([[self::SELF, new PeerRequestOutcome(DeliveryOutcome::Done, reply: $stop->stoppedStatus())]], $mesh->outcomes);
        self::assertNull($host->localPlacementId('plain'));
    }

    /** The operation starts once the Stop has already gone to the worker, which reads it afterwards. */
    public function testAnAcceptedPlannedStopIsNotTakenBack(): void
    {
        $order = new PlacementId(self::SELF, self::TERM, 1);
        [$host, $mesh, $executor] = $this->host($order);
        $executor->holdStopped = true;
        $stop = new PeerStopAgentDTO('plain', null, self::TERM, 'stop', $order, planned: true);
        $mesh->receiveStopRequest($host, self::SELF, $stop);
        $executor->busyUntilMs = self::BUSY_UNTIL_MS;

        $mesh->receiveStopRequest($host, self::SELF, $stop);
        self::assertSame([], $mesh->outcomes);
        $executor->releaseStopped();
        $done = [self::SELF, new PeerRequestOutcome(DeliveryOutcome::Done, reply: $stop->stoppedStatus())];
        self::assertEquals([$done, $done], $mesh->outcomes);

        $mesh->receiveStopRequest($host, self::SELF, $stop);
        self::assertEquals([$done, $done, $done], $mesh->outcomes);
        self::assertSame([['plain', null]], $executor->revoked);
    }

    /**
     * @param ?RestartTestSink $sink Listener of operators' restarts
     * @return ClusterPlacement Leader that has heard both peers, each hosting nothing
     */
    private function leader(?RestartTestSink $sink = null): ClusterPlacement
    {
        $this->mesh = $this->newMesh([self::HOST, self::OTHER]);
        $this->executor = new FakePlacementExecutor();
        $leader = new ClusterPlacement(self::SELF, $this->mesh, $this->executor, restartSink: $sink ?? new RestartTestSink());
        $this->topics = new PlacementTopicsFixture(self::SELF, $leader, rejoinStops: true);
        $leader->onBecameLeader(1000.0, self::TERM);
        $this->reports($leader, self::HOST, []);
        $this->reports($leader, self::OTHER, []);

        return $leader;
    }

    /**
     * @param PlacementId $order Leader's order for the agent running there
     * @return array{ClusterPlacement, FakePlacementMesh, FakePlacementExecutor} Host with its own ports
     */
    private function host(PlacementId $order): array
    {
        $mesh = $this->newMesh([self::SELF, self::OTHER]);
        $executor = new FakePlacementExecutor();
        $host = new ClusterPlacement(self::HOST, $mesh, $executor);
        PlacementTopicsFixture::recognize($host, self::SELF, self::TERM);
        PlaceRequestFixture::receive($host, self::SELF, new PeerPlaceAgentDTO('plain', null, $order));
        $host->noteAgentStarted('plain', null, placementId: $order);
        self::assertTrue($host->localPlacementId('plain')?->equals($order));

        return [$host, $mesh, $executor];
    }

    /** @param list<string> $linked Peers this node can send to */
    private function newMesh(array $linked): FakePlacementMesh
    {
        // The other node has the most room, so the policy picks it for every agent it does not host.
        return new FakePlacementMesh(
            [self::SELF => ['slots=10'], self::HOST => ['slots=10'], self::OTHER => ['slots=100']],
            linked: $linked, online: [self::SELF, self::HOST, self::OTHER],
        );
    }

    private function move(ClusterPlacement $leader, string $agentType = 'plain'): MoveVerdict
    {
        return $leader->movePlanned($agentType, null, function (MoveEnd $end): void {
            $this->ends[] = $end;
        });
    }

    private function calledOff(): MoveEnd
    {
        return new MoveEnd(MoveOutcome::CalledOff, self::HOST, MoveObstacle::Busy, self::BUSY_UNTIL_MS);
    }

    /** @param int $attempt Which sending of this Stop the host answers */
    private function refuseBusy(PeerStopAgentDTO $stop, int $attempt = 0): void
    {
        $this->mesh->completeRequest($stop,
            new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::Busy, until: self::BUSY_UNTIL_MS), $attempt);
    }

    /** @param int $position Place in the leader's sent frames */
    private function stopSent(int $position): PeerStopAgentDTO
    {
        self::assertArrayHasKey($position, $this->mesh->sent);
        [$nodeId, $stop] = $this->mesh->sent[$position];
        self::assertSame(self::HOST, $nodeId);
        self::assertInstanceOf(PeerStopAgentDTO::class, $stop);

        return $stop;
    }

    /** @return PlacementId Order of the running copy the host has now confirmed */
    private function confirm(ClusterPlacement $leader, string $agentType = 'plain', ?PlacementId $order = null): PlacementId
    {
        $order ??= new PlacementId(self::SELF, self::TERM, 1);
        $this->reports($leader, self::HOST, [$this->entry($agentType, $order)]);

        return $order;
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
