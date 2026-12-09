<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Placement;

use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Leadership;
use Hilos\Cluster\LeadershipTerm;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\Topic\PlacementView;
use Hilos\Cluster\Placement\AgentLocationKind;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Cluster\Placement\PlacementSnapshot;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Hilos;
use Hilos\Tests\Unit\Cluster\Peer\MembershipLeadershipFixture;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Where an agent runs, answered in three cases instead of two (HIL-670).
 *
 * The defect this closes is that "the agent is here" and "nobody has told me where the agent
 * is" were one answer — null — so a signal to an agent placed elsewhere was delivered into the
 * local workers, which run no such agent. Nothing reports that: the send succeeds and the agent
 * never hears it.
 *
 * Which case applies is read off the agent's own declaration rather than off the presence of a
 * placement record, because the absence of a record means a different thing per cell: an
 * every-node replica never has one, a leader-hosted singleton is not placed through placement at
 * all, and only for a policy-placed one does a missing entry honestly mean "unknown".
 */
final class ClusterPlacementLocateTest extends TestCase
{
    use MembershipLeadershipFixture;

    private const string SELF = 'node-a';

    /** @var string Capacity tag this node declares so a place frame passes its own gate (HIL-447) */
    private const string SLOTS = 'slots=10';

    /** @var class-string<Hilos> App class bound before this test touched it */
    private string $boundAppClass;

    protected function setUp(): void
    {
        $this->boundAppClass = Hilos::appClass();
        $this->bindAppClass(LocateTestHilos::class);
    }

    protected function tearDown(): void
    {
        $this->bindAppClass($this->boundAppClass);
        Hilos::$cluster = null;

        parent::tearDown();
    }

    /**
     * An every-node replica runs on every node, so it runs on this one. Nothing places it and no
     * view names it, which under the old lookup was indistinguishable from an unplaced agent.
     */
    public function testAnEveryNodeReplicaIsAlwaysHere(): void
    {
        $placement = $this->follower(leaderId: 'node-b');

        $location = $placement->locate('presence', null);

        $this->assertSame(AgentLocationKind::Here, $location->kind);
        $this->assertNull($location->nodeId);
    }

    /**
     * A leader-hosted singleton runs wherever leadership sits, and leadership is asked directly:
     * such an agent never appears in the placement view, because it does not start through
     * placement.
     */
    public function testALeaderHostedSingletonIsOnTheLeaderNode(): void
    {
        $placement = $this->follower(leaderId: 'node-b');

        $location = $placement->locate('chat', null);

        $this->assertSame(AgentLocationKind::Node, $location->kind);
        $this->assertSame('node-b', $location->nodeId);
    }

    public function testALeaderHostedSingletonIsHereOnTheLeaderItself(): void
    {
        $placement = $this->follower(leaderId: self::SELF);

        $this->assertSame(AgentLocationKind::Here, $placement->locate('chat', null)->kind);
    }

    /** A slave routes a leader singleton using the master's own membership claim. */
    public function testASlaveRoutesToItsMembershipLeader(): void
    {
        $placement = $this->follower(leaderId: null);
        $this->assertSame(AgentLocationKind::Unknown, $placement->locate('chat', null)->kind);

        PlaceRequestFixture::receive($placement, 'node-b', new PeerPlaceAgentDTO('library', null, new PlacementId('node-b', 0, 1)));

        $this->assertSame(AgentLocationKind::Unknown, $placement->locate('chat', null)->kind);
        $this->observeMaster('node-c', 1);
        $this->assertSame('node-c', $placement->locate('chat', null)->nodeId);
    }

    /**
     * A restarted idle slave missed the leader's election query and receives no new placement.
     * Its handshake must still teach it where leader-hosted agents run (HIL-1367).
     */
    public function testARejoiningIdleSlaveLearnsTheLeaderWithoutBeingPlacedWork(): void
    {
        $leaderMesh = new FakePlacementMesh([], linked: [self::SELF], online: ['node-b', self::SELF]);
        $leader = new ClusterPlacement('node-b', $leaderMesh, new FakePlacementExecutor());
        $original = new PlacementTopicsFixture('node-b', $leader);
        $leader->onBecameLeader(1000.0, 1);
        $original->hosted(self::SELF, new HostedAgentsPicture([], null));
        $leader->tick(1000.0);

        $slave = $this->follower(leaderId: null);
        $mirror = new PlacementTopicsFixture(self::SELF, $slave);
        $this->assertSame(AgentLocationKind::Unknown, $slave->locate('chat', null)->kind);

        $frames = $original->subscribe(self::SELF);
        $this->assertCount(2, $frames);
        $this->assertInstanceOf(PeerTopicSnapshotDTO::class, $frames[0]);
        $this->assertSame(PeerTopicName::HostedAgents, $frames[0]->topic);
        $this->assertInstanceOf(PeerTopicSnapshotDTO::class, $frames[1]);
        $this->assertSame(PeerTopicName::PlacementView, $frames[1]->topic);
        $mirror->view('node-b', $frames[1]->picture->view);
        $slave->tick(1000.0);
        $this->assertSame([], $leaderMesh->sent, 'An idle handshake must not place work');
        $this->assertNull($slave->knownLeaderId());
        $this->observeMaster('node-b', 1);
        $slave->tick(1000.1);
        $this->assertSame('node-b', $slave->knownLeaderId());
        $this->assertSame(AgentLocationKind::Node, $slave->locate('chat', null)->kind);
        $this->assertSame('node-b', $slave->locate('chat', null)->nodeId);
    }

    /**
     * The master's withdrawal leaves the slave without a route until another master leads.
     */
    public function testASlaveReleasedByItsLeaderNoLongerRoutesToIt(): void
    {
        $placement = $this->follower(leaderId: null);
        $this->observeMaster('node-b', 0);
        PlaceRequestFixture::receive($placement, 'node-b', new PeerPlaceAgentDTO('library', null, new PlacementId('node-b', 0, 1)));

        $this->observeMaster('node-b', 0, false);
        $placement->onPlacementRelease('node-b', 1000.0);

        $this->assertSame(AgentLocationKind::Unknown, $placement->locate('chat', null)->kind);
    }

    public function testAReleaseFromAnotherNodeKeepsTheRoute(): void
    {
        $placement = $this->follower(leaderId: null);
        $this->observeMaster('node-b', 0);
        PlaceRequestFixture::receive($placement, 'node-b', new PeerPlaceAgentDTO('library', null, new PlacementId('node-b', 0, 1)));

        $placement->onPlacementRelease('node-c', 1000.0);

        $this->assertSame('node-b', $placement->locate('chat', null)->nodeId);
    }

    /**
     * A cluster between terms knows no leader, so it cannot name the node hosting a leader-hosted
     * agent. That is the answer to give: delivering locally would hand the signal to workers that
     * are not running it, and the node cannot know it is not the leader-to-be either.
     */
    public function testALeaderHostedSingletonIsUnknownWhileNobodyLeads(): void
    {
        $placement = $this->follower(leaderId: null);

        $location = $placement->locate('chat', null);

        $this->assertSame(AgentLocationKind::Unknown, $location->kind);
        $this->assertNull($location->nodeId);
    }

    /**
     * A policy-placed singleton is answered from the placement view, which is the only cell where
     * that view is the source at all.
     */
    public function testAPolicyPlacedSingletonComesFromThePlacementView(): void
    {
        $placement = $this->follower(leaderId: 'node-b');
        PlacementTopicsFixture::receiveView($placement, 'node-b', $this->view(['node-c' => [['library', null]]]));

        $location = $placement->locate('library', null);

        $this->assertSame(AgentLocationKind::Node, $location->kind);
        $this->assertSame('node-c', $location->nodeId);
    }

    public function testAPolicyPlacedSingletonThisNodeHostsIsHere(): void
    {
        $placement = $this->follower(leaderId: 'node-b');
        PlacementTopicsFixture::receiveView($placement, 'node-b', $this->view([self::SELF => [['library', null]]]));

        $this->assertSame(AgentLocationKind::Here, $placement->locate('library', null)->kind);
    }

    /**
     * The case the whole enum exists for: a follower whose view has not arrived yet, or an agent
     * the policy has not placed anywhere. Before this, both delivered locally.
     */
    public function testAPolicyPlacedSingletonNobodyPlacedIsUnknown(): void
    {
        $placement = $this->follower(leaderId: 'node-b');

        $location = $placement->locate('library', null);

        $this->assertSame(AgentLocationKind::Unknown, $location->kind);
        $this->assertNull($location->nodeId);
    }

    /** A known no-host record takes precedence over an older published address. */
    public function testARecordWithoutAHostCannotFallBackToAnOlderAddress(): void
    {
        $placement = $this->follower(leaderId: 'node-b');
        PlacementTopicsFixture::receiveView($placement, 'node-b', $this->view(['node-c' => [['library', null]]]));
        foreach ([PlacementState::Failed, PlacementState::Unplaced, PlacementState::Stopped] as $state) {
            foreach ([null, 'node-c'] as $nodeId) {
                $placement->registry()->put(new PlacementRecord('library', null, $nodeId, $state));

                $location = $placement->locate('library', null);

                $this->assertSame(AgentLocationKind::Unknown, $location->kind);
                $this->assertNull($location->nodeId);
            }
        }
    }

    /**
     * An agent type the registry does not declare at all reads with the registry defaults —
     * cluster-wide and leader-hosted — rather than being treated as local. The default has to
     * err the same way the declared cell does, because an undeclared agent is exactly the one
     * nobody thought about.
     */
    public function testAnUndeclaredAgentTypeFollowsTheLeaderDefault(): void
    {
        $placement = $this->follower(leaderId: 'node-b');

        $this->assertSame('node-b', $placement->locate('never-declared', null)->nodeId);
    }

    /**
     * The leader answers a policy placement from the registry it owns, without a view: the view
     * is derived from that registry, and on the leader it is empty.
     */
    public function testTheLeaderAnswersAPolicyPlacementFromItsOwnRegistry(): void
    {
        $placement = $this->follower(leaderId: self::SELF);
        $placement->onBecameLeader(1000.0);
        FakePlacementMesh::status($placement, 'node-b', PeerAgentStatusDTO::started('library', null, 1));

        $this->assertSame('node-b', $placement->locate('library', null)->nodeId);
    }

    /**
     * Builds a coordinator on {@see SELF} over fake ports, with leadership answering a fixed id.
     *
     * @param ?string $leaderId Node id leadership reports, or null when nobody leads
     * @return ClusterPlacement Coordinator under test
     */
    private function follower(?string $leaderId): ClusterPlacement
    {
        $context = new ClusterContext();
        $context->registerLeadership(new LocateTestLeadership($leaderId, $leaderId === self::SELF));
        Hilos::$cluster = $context;

        return new ClusterPlacement(
            self::SELF,
            new FakePlacementMesh([self::SELF => [self::SLOTS]]),
            new FakePlacementExecutor(),
        );
    }

    /**
     * Builds a placement view frame stamped by the leader that publishes it.
     *
     * @param array<string, list<array{0: string, 1: ?string}>> $agents Hosted agents per node id
     * @return PlacementView View frame
     */
    private function view(array $agents): PlacementView
    {
        $entries = [];
        foreach ($agents as $nodeId => $hosted) {
            $entries[$nodeId] = array_map(
                static fn(array $agent): PeerPlacedAgentEntry => new PeerPlacedAgentEntry($agent[0], $agent[1]),
                $hosted,
            );
        }

        return new PlacementView('node-b', $entries, new PlacementSnapshot('node-b', 1, 1, []));
    }

    /**
     * @param class-string<Hilos> $hilosClass App class to bind as the topology source
     */
    private function bindAppClass(string $hilosClass): void
    {
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $hilosClass);
    }
}

/**
 * Leadership seam answering a fixed leader id, so a case can put the leader anywhere — including
 * nowhere, which is what a cluster between terms looks like.
 */
final class LocateTestLeadership implements Leadership, LeadershipTerm
{
    /**
     * @param ?string $leaderId Node id to report as the leader, or null when none is known
     * @param bool $amLeader Whether the local node is that leader
     */
    public function __construct(
        private readonly ?string $leaderId,
        private readonly bool $amLeader,
    ) {
    }

    public function term(): int
    {
        return 1;
    }

    public function amLeader(): bool
    {
        return $this->amLeader;
    }

    public function leaderId(): ?string
    {
        return $this->leaderId;
    }

    /** @return bool This placement stub does not model WebSocket readiness */
    public function leaderWebSocketOpen(): bool
    {
        return false;
    }

    public function hasQuorum(): bool
    {
        return $this->leaderId !== null;
    }
}

/**
 * Project facade declaring one agent per cell the lookup has to tell apart.
 *
 * Abstract because only its registry constant is read: nothing here builds a database.
 */
abstract class LocateTestHilos extends Hilos
{
    public const array AGENTS = [
        'chat' => [],
        'presence' => [AgentRegistryKey::SCOPE => AgentScope::NODE],
        'library' => [AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY],
    ];
}
