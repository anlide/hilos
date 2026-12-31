<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\Consensus\ClusterConsensusConfig;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\Consensus\ConsensusRole;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerVisitClaimDTO;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerOrderGroup;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Cluster\Peer\Topic\MembershipLeadership;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Analytics\AnalyticsVisitsAgent;
use Hilos\Core\Analytics\VisitClaimData;
use Hilos\Hilos;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Tests\Unit\Cluster\Placement\NativePlacementExecutor;
use Hilos\Utils\Helpers\TimeHelper;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/** The session, authority and claim can change within one stand tick. Drive real ordered peer frames one direction at a time. */
final class PeerVisitClaimTest extends TestCase
{
    private const string AGENT = AnalyticsVisitsAgent::AGENT_TYPE;
    private const string LEADER = 'leader';
    private const string HOST = 'host';

    private ScriptedPeerNetwork $network;
    private ScriptedPeerPipe $pipe;
    private ClusterCoordinator $coordinator;
    private ClusterPlacement $leader;
    private ClusterPlacement $host;
    private int $deadline;
    private ?int $leaderNow = null;
    private bool $connected = true;

    /** @var list<DeliveryOutcome> Answers at the IPC admission turn */
    private array $answers = [];

    protected function setUp(): void
    {
        $this->network = new ScriptedPeerNetwork();
        $this->leader = $this->node(self::LEADER, NodeRole::Master);
        $this->host = $this->node(self::HOST, NodeRole::Slave);
        $this->network->within(self::LEADER, function (): void {
            $server = $this->network->server(self::LEADER);
            $events = new PlacementEvents($this->leader);
            $this->coordinator = PeerTestVoting::coordinator(
                new ClusterConsensusConfig(self::LEADER, [self::LEADER], 1, 1000, 1000, 100),
                $server,
                $events,
            );
            new ReflectionProperty(PeerServer::class, 'coordinator')->setValue($server, $this->coordinator);
            Hilos::$cluster->registerLeadership($this->coordinator);
            Hilos::$cluster->registerMembershipObserver($events);
            $this->coordinator->tick(1000.0);
            $this->coordinator->tick(1002.0);
            self::assertTrue($this->coordinator->amLeader());
        });
        $this->pipe = $this->network->link(self::HOST, self::LEADER);
        $this->settle();
    }

    protected function tearDown(): void
    {
        $this->network->close();
    }

    public function testTheLocalLeaderChecksItsOwnPlaceAndQuorumWithoutSending(): void
    {
        $order = $this->place(self::LEADER);
        $this->ask(self::LEADER, $order);
        self::assertSame([DeliveryOutcome::Done], $this->answers);
        new ReflectionProperty(ClusterCoordinator::class, 'lastQuorum')->setValue($this->coordinator, false);
        self::assertSame(ConsensusRole::Leader, $this->coordinator->consensusRole());
        self::assertFalse($this->coordinator->amLeader());
        self::assertNull($this->network->within(self::LEADER,
            fn (): ?PlacementId => $this->leader->confirmedLocalWorkerOrder(self::AGENT)));
        $this->ask(self::LEADER, $order);
        self::assertSame([DeliveryOutcome::Done, DeliveryOutcome::Refused], $this->answers);
        self::assertSame([], $this->claimLines());
    }

    public function testTheRemoteLeaderConfirmsTheActualPlaceOnTheHostSessionAndOriginalDeadline(): void
    {
        $order = $this->place(self::HOST);
        $this->ask(self::HOST, $order);
        self::assertSame([], $this->answers);
        $this->network->run();
        self::assertSame([DeliveryOutcome::Done], $this->answers);
        $lines = $this->claimLines();
        self::assertCount(1, $lines);
        $wire = json_decode($lines[0], true, flags: JSON_THROW_ON_ERROR);
        $envelope = PeerRequestWire::envelopeOf($wire);
        self::assertGreaterThan(0, $envelope->requestId);
        self::assertSame($this->deadline, $envelope->deadlineAtMs);
        $frame = PeerDTO::fromWire($lines[0]);
        self::assertInstanceOf(PeerVisitClaimDTO::class, $frame);
        self::assertSame($this->coordinator->term(), $frame->authorityTerm);
        self::assertSame($this->network->server(self::HOST)->localStart(), $frame->claim->masterStart);
        self::assertTrue($order->equals($frame->claim->placementId));
        self::assertTrue($frame->claim->requireNewPlace);
        self::assertEquals(
            new PeerFrameDelivery(DeliveryClass::Request, PeerLane::Control, false, [PeerOrderGroup::Agent], 5000), $frame->frameDelivery(),
        );
    }

    /** Delay only the request. The leader's own clock reaches the forwarded deadline. */
    public function testTheLeaderChecksExpiryBeforeAnyPlacementEffect(): void
    {
        $order = $this->place(self::HOST);
        $this->pipe->hold(self::HOST);
        $this->ask(self::HOST, $order);
        $this->network->run();
        self::assertSame([], $this->claimLines());
        $this->leaderNow = $this->deadline;
        $this->pipe->release(self::HOST);
        $this->network->run();
        self::assertCount(1, $this->claimLines());
        self::assertSame([DeliveryOutcome::Expired], $this->answers);
        self::assertTrue($order->equals($this->confirmed(self::HOST)));
    }

    /** The worker's node comes from its real session, including its launch label. */
    public function testALaunchFromTheWrongNodeCannotConfirmTheOrder(): void
    {
        $order = $this->place(self::HOST);
        $this->network->within(self::HOST, function () use ($order): void {
            $host = $this->network->server(self::HOST);
            $previous = $this->network->server(self::LEADER)->localStart();
            self::assertNotSame($host->localStart(), $previous);
            $data = new VisitClaimData(self::AGENT, $previous, 1, str_repeat('ac', 16), $order, false);
            $host->request(self::LEADER, new PeerVisitClaimDTO($data, $this->coordinator->term()),
                function (PeerRequestOutcome $outcome): void {
                    $this->answers[] = $outcome->outcome;
                });
        });
        $this->network->run();
        self::assertSame([DeliveryOutcome::Refused], $this->answers);
        self::assertTrue($order->equals($this->confirmed(self::HOST)));
    }

    /** @param string $loss Fact that changes after the leader answered */
    #[TestWith(['ipc'])]
    #[TestWith(['term'])]
    #[TestWith(['session'])]
    #[TestWith(['placement'])]
    public function testTheWaitingWorkerCannotInheritAnOldDone(string $loss): void
    {
        $order = $this->place(self::HOST);
        $this->pipe->hold(self::LEADER);
        $this->ask(self::HOST, $order);
        $this->network->run();
        self::assertCount(1, $this->claimLines());
        self::assertSame([], $this->answers);
        if ($loss === 'ipc') {
            $this->connected = false;
        } elseif ($loss === 'term') {
            $this->network->within(self::HOST, static fn () => Hilos::$cluster->registerLeadership(new MembershipLeadership()));
        } elseif ($loss === 'session') {
            $this->pipe->cut();
            $this->network->run();
            $this->network->outlast(self::HOST, self::LEADER);
        } else {
            $this->network->within(self::HOST, fn () => $this->host->suspendLocalPlacement(self::AGENT, $order));
        }
        $this->pipe->release(self::LEADER);
        $this->network->run();
        self::assertSame([DeliveryOutcome::Unknown], $this->answers);
    }

    /** A replay without a Place has a new worker number and cannot spend the original dispatch's evidence. */
    public function testALocalReplayRequiresAnotherPlaceEvenWhenTheFirstWorkerNeverClaimed(): void
    {
        $order = $this->place(self::LEADER);
        $this->network->within(self::LEADER, function () use ($order): void {
            $this->leader->suspendLocalPlacement(self::AGENT, $order);
            $this->leader->bindVisitDispatch($order, 2);
            $this->leader->noteAgentStarted(self::AGENT, null, placementId: $order);
        });
        $this->settle();
        self::assertTrue($order->equals($this->confirmed(self::LEADER)));
        $this->ask(self::LEADER, $order, sequence: 2);
        $this->settle();
        self::assertSame([DeliveryOutcome::Refused], $this->answers);
        $next = $this->started(self::LEADER);
        self::assertTrue($order->precedes($next));
    }

    public function testAdoptionKeepsTheWorkerButCannotConfirmFreshPlacement(): void
    {
        $order = $this->place(self::HOST);
        $this->network->within(self::LEADER, function (): void {
            $this->leader->onLostLeadership();
            $this->leader->onBecameLeader(self::now(), $this->coordinator->term());
        });
        $this->settle();
        self::assertTrue($order->equals($this->confirmed(self::HOST)));
        $this->ask(self::HOST, $order, false);
        $this->settle();
        self::assertSame([DeliveryOutcome::Done], $this->answers);
        $this->ask(self::HOST, $order);
        $this->settle();
        self::assertSame([DeliveryOutcome::Done, DeliveryOutcome::Refused], $this->answers);
        $next = $this->started(self::HOST);
        self::assertTrue($order->precedes($next));
        $this->ask(self::HOST, $next);
        $this->settle();
        self::assertSame([DeliveryOutcome::Done, DeliveryOutcome::Refused, DeliveryOutcome::Done], $this->answers);
    }

    /**
     * @param string $id Node on the scripted network
     * @param NodeRole $role Master or slave
     * @return ClusterPlacement Coordinator on the node's real mesh
     */
    private function node(string $id, NodeRole $role): ClusterPlacement
    {
        $this->network->addNode($id, $role, ['slots=10'],
            requestNowMs: $role === NodeRole::Master ? fn (): int => $this->leaderNow ?? TimeHelper::nowMs() : null);
        return $this->network->within($id, function () use ($id, $role): ClusterPlacement {
            $server = $this->network->server($id);
            $placement = new ClusterPlacement($id, $server, new NativePlacementExecutor());
            new ReflectionProperty(PeerServer::class, 'placement')->setValue($server, $placement);
            if ($role === NodeRole::Slave) {
                $membership = new MembershipLeadership();
                new ReflectionProperty(PeerServer::class, 'membershipLeadership')->setValue($server, $membership);
                Hilos::$cluster->registerLeadership($membership);
            }
            Hilos::$cluster->registerLocalStart($server->localStart());
            Hilos::$cluster->registerPlacement($placement);
            $server->registerHostedAgentsTopic($placement, rejoinStops: true);
            $server->registerPlacementViewTopic($placement);
            return $placement;
        });
    }

    /**
     * @param string $node Host selected by the leader
     * @return PlacementId Actual started order
     */
    private function place(string $node): PlacementId
    {
        $this->network->within(self::LEADER, fn () => $this->leader->placeAgentOnNode(self::AGENT, null, $node));
        $this->settle();
        return $this->started($node);
    }

    /**
     * @param string $node Host whose worker starts
     * @return PlacementId Worker-confirmed order
     */
    private function started(string $node): PlacementId
    {
        $order = $this->network->within($node, static function (): PlacementId {
            $placement = Hilos::$cluster->placement();
            $order = $placement->localPlacementId(self::AGENT);
            self::assertNotNull($order);
            $placement->bindVisitDispatch($order, 1);
            $placement->noteAgentStarted(self::AGENT, null, placementId: $order);
            return $order;
        });
        $this->settle();
        self::assertTrue($order->equals($this->confirmed($node)));
        return $order;
    }

    /**
     * @param string $node Host to check
     * @return ?PlacementId Current order from the leader's own registry
     */
    private function confirmed(string $node): ?PlacementId
    {
        return $this->network->within(self::LEADER, fn () => $this->leader->confirmedWorkerOrder(self::AGENT, $node));
    }

    /**
     * @param string $node Host of the requesting worker
     * @param PlacementId $order Dispatch known to the requesting worker
     * @param bool $fresh Whether this claim requires proof of a new Place
     * @param int $sequence Actual host dispatch number
     */
    private function ask(string $node, PlacementId $order, bool $fresh = true, int $sequence = 1): void
    {
        $this->network->within($node, function () use ($order, $fresh, $sequence): void {
            $placement = Hilos::$cluster->placement();
            $data = new VisitClaimData(self::AGENT, Hilos::$cluster->localStart(), $sequence, str_repeat('af', 16), $order, $fresh);
            $this->deadline = TimeHelper::nowMs() + 4500;
            $reply = new PeerRequestReply(function (PeerRequestOutcome $outcome, ?Closure $permit = null): void {
                self::assertNull($outcome->reply);
                $this->answers[] = $permit !== null && !$permit() ? DeliveryOutcome::Unknown : $outcome->outcome;
            }, deadlineAtMs: $this->deadline);
            $reply->handle(fn () => $placement->requestVisitClaim($data, $reply, fn (): bool => $this->connected));
        });
    }

    private function settle(): void
    {
        $this->network->run();
        for ($pass = 0; $pass < 3; ++$pass) {
            $this->network->within(self::LEADER, fn () => $this->leader->tick(self::now()));
            $this->network->run();
        }
    }

    /** @return float Monotonic seconds on the placement clock */
    private static function now(): float
    {
        return hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
    }

    /** @return list<string> Claim frames that reached the leader */
    private function claimLines(): array
    {
        return array_values(array_filter($this->pipe->deliveredFrames(self::HOST),
            static fn (string $line): bool => PeerDTO::fromWire($line) instanceof PeerVisitClaimDTO));
    }
}
