<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Placement;

use Hilos\Cluster\Placement\NodePlacementReading;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Core\Agent\Daemon\AgentStartSink;
use Closure;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\Topic\PlacementView;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\Topic\HostedAgentRemoval;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Placement\AgentLocationKind;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementExecutor;
use Hilos\Cluster\Placement\PlacementMesh;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementRegistry;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Cluster\Placement\PlacementSnapshot;
use Hilos\Cluster\Placement\ResourceProfile;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Hilos;
use Hilos\Tests\Unit\Cluster\Peer\MembershipLeadershipFixture;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The leader's picture of where every agent runs, handed down to the nodes that do not lead
 * (HIL-668).
 *
 * The defect this closes is quiet and total: placement is leader-owned soft state, so every
 * other node answered "I do not know where that agent is" for the whole cluster — and a signal
 * to an agent, asked that question, was delivered locally, to a worker not running it. A
 * browser attached to a non-leader therefore reached nobody, which no error anywhere reports.
 *
 * Two moments carry the picture, and the pair is the same shape the connection index uses: the
 * whole thing to a node the moment it links, and a fresh copy whenever it changes. The change
 * is found by COMPARING rather than by a call at each write — the registry is written from
 * eight places, and one missed call would leave every other node wrong forever with nothing to
 * correct it.
 */
final class ClusterPlacementViewTest extends TestCase
{
    use MembershipLeadershipFixture;

    private const string SELF = 'node-a';

    /** @var class-string<Hilos> App class bound before this test touched it */
    private string $boundAppClass;

    private ?ClusterContext $previousCluster;

    private int $viewRevision = 0;

    /** @var array<int, PlacementTopicsFixture> Topic publishers and copies used by this case */
    private array $topics = [];

    protected function setUp(): void
    {
        // Both types are declared policy-placed, because the published view is what the lookup
        // reads for that cell alone (HIL-670): an every-node replica is always here and a
        // leader-hosted singleton is wherever leadership sits, and no view carries either.
        $this->previousCluster = Hilos::$cluster;
        Hilos::$cluster = null;
        $this->boundAppClass = Hilos::appClass();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, PlacementViewTestHilos::class);
    }

    protected function tearDown(): void
    {
        Hilos::$cluster = $this->previousCluster;
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->boundAppClass);

        parent::tearDown();
    }

    public function testPlacementRevisionChangesOnlyWhenTheViewChanges(): void
    {
        $registry = new PlacementRegistry();
        $record = new PlacementRecord('render', '9', 'node-b', PlacementState::Unplaced);
        self::assertSame(0, $registry->revision());
        $registry->put($record);
        self::assertSame(1, $registry->revision());
        $registry->put(new PlacementRecord('render', '9', 'node-b', PlacementState::Unplaced));
        self::assertSame(1, $registry->revision());
        $registry->put($record->withState(PlacementState::Started));
        self::assertSame(2, $registry->revision());
        $registry->forget('missing');
        self::assertSame(2, $registry->revision());
        $registry->clear();
        self::assertSame(3, $registry->revision());
        $registry->clear();
        self::assertSame(3, $registry->revision());
    }

    public function testANonLeaderAnswersLookupsFromTheViewItWasHanded(): void
    {
        $placement = $this->follower();

        $this->observeView($placement, 'leader', $this->view(['node-b' => [['render', '9']]]));

        $this->assertSame('node-b', $placement->locate('render', '9')->nodeId);
    }

    /**
     * An agent the view places HERE is still answered null: null means "deliver locally", and
     * this node is where local is. Answering its own id would send the signal out onto the mesh
     * and back, which the receiving side would then have to recognize as its own.
     */
    public function testAnAgentTheViewPlacesOnThisNodeStaysLocal(): void
    {
        $placement = $this->follower();

        $this->observeView($placement, 'leader', $this->view([self::SELF => [['chat', null]]]));

        $this->assertSame(AgentLocationKind::Here, $placement->locate('chat', null)->kind);
    }

    /**
     * A node id that reads as a number arrives as an int, because on the wire it spends a leg
     * as an array KEY and PHP has no string key shaped like a decimal integer. What
     * {@see ClusterPlacement::locate()} answers names a node id or none, so the int has to become
     * a string again before it gets there — a cluster named 1/2/3 is an ordinary cluster.
     */
    public function testAViewNamingNodesWithNumbersAnswersWithTheirIds(): void
    {
        $placement = $this->follower();

        $this->observeView($placement, 'leader', $this->view([2 => [['render', '9']]]));

        $this->assertSame('2', $placement->locate('render', '9')->nodeId);
    }

    /**
     * Before any view arrives — a node that has just started, or one that has never seen a
     * leader — every lookup answers "I do not know". It used to answer null, which the router
     * read as local, and the signal went to workers running no such agent (HIL-670).
     */
    public function testANodeWithNoViewKnowsOfNoPlacementAtAll(): void
    {
        $this->assertSame(AgentLocationKind::Unknown, $this->follower()->locate('render', '9')->kind);
    }

    /**
     * A view REPLACES rather than merges: it is the leader's complete answer, so an agent it no
     * longer names is an agent that has stopped or moved. Merging would keep forwarding to the
     * node that used to host it.
     */
    public function testAFreshViewReplacesTheOneBefore(): void
    {
        $placement = $this->follower();
        $this->observeView($placement, 'leader', $this->view(['node-b' => [['render', '9']]]));

        $this->observeView($placement, 'leader', $this->view(['node-c' => [['chat', null]]]));

        $this->assertSame(AgentLocationKind::Unknown, $placement->locate('render', '9')->kind);
        $this->assertSame('node-c', $placement->locate('chat', null)->nodeId);
    }

    /**
     * A view is believed from the node that stamped it and nobody else. Only the leader
     * publishes one, so a mismatch means the frame was relayed — and a relayed picture is at
     * best one hop older than what its sender already holds.
     */
    public function testAViewRelayedBySomebodyElseIsDropped(): void
    {
        $placement = $this->follower();

        $this->observeView($placement, 'node-d', $this->view(['node-b' => [['render', '9']]]));

        $this->assertSame(AgentLocationKind::Unknown, $placement->locate('render', '9')->kind);
    }

    /**
     * The leader ignores a view sent to it: its own registry is the original this frame is a
     * copy of, and taking one back would let a deposed leader's picture overwrite the truth.
     */
    public function testTheLeaderIgnoresAViewSentToIt(): void
    {
        $mesh = new PlacementViewTestMesh();
        $placement = new ClusterPlacement(self::SELF, $mesh, new PlacementViewTestExecutor());
        $this->bindTopics($placement, self::SELF);
        $placement->onBecameLeader(1000.0);
        FakePlacementMesh::status($placement, 'node-b', PeerAgentStatusDTO::started('render', '9', 1));

        $this->observeView($placement, 'other', $this->view(['node-c' => [['render', '9']]], 'other'));

        $this->assertSame('node-b', $placement->locate('render', '9')->nodeId);
    }

    public function testTheLeaderPublishesTheViewOnceItChanges(): void
    {
        $mesh = new PlacementViewTestMesh();
        $placement = new ClusterPlacement(self::SELF, $mesh, new PlacementViewTestExecutor());
        $this->bindTopics($placement, self::SELF);
        $placement->onBecameLeader(1000.0);
        FakePlacementMesh::status($placement, 'node-b', PeerAgentStatusDTO::started('render', '9', 1));

        $placement->tick(1.0);

        $view = $this->lastView($placement);
        $this->assertSame(self::SELF, $view->leaderNodeId);
        $this->assertSame(['node-b'], array_keys($view->agents));
        $this->assertSame('render', $view->agents['node-b'][0]->agentType);
        $this->assertSame('9', $view->agents['node-b'][0]->agentIndex);
    }

    /** Publication, peer hand-over and local lookup all exclude records without a current host. */
    public function testRecordsWithoutHostsAreAbsentFromTheLiveViewAndEveryLookup(): void
    {
        $mesh = new PlacementViewTestMesh();
        $placement = new ClusterPlacement(self::SELF, $mesh, new PlacementViewTestExecutor());
        $this->bindTopics($placement, self::SELF);
        $placement->onBecameLeader(1000.0);
        FakePlacementMesh::status($placement, 'node-b', PeerAgentStatusDTO::started('render', 'running', 1));
        foreach ([PlacementState::Failed, PlacementState::Unplaced, PlacementState::Stopped] as $state) {
            $placement->registry()->put(new PlacementRecord('render', $state->value, null, $state));
            $placement->registry()->put(new PlacementRecord('render', $state->value . '-old', 'node-b', $state));
        }

        $placement->tick(1000.0);

        $view = $this->lastView($placement);
        $this->assertSame(['node-b'], array_keys($view->agents), 'No null or empty node key may enter the live map');
        $this->assertCount(1, $view->agents['node-b']);
        $this->assertCount(7, $view->placementSnapshot->records, 'Every hosted, waiting and canceled record survives the full projection');
        $this->assertSame('running', $view->agents['node-b'][0]->agentIndex);
        $follower = new ClusterPlacement('observer', new PlacementViewTestMesh(), new PlacementViewTestExecutor());
        $this->bindTopics($follower, 'observer');
        $this->observeMaster(self::SELF, 0);
        $this->observeView($follower, self::SELF, $view);
        $this->assertSame('node-b', $follower->locate('render', 'running')->nodeId);
        foreach ([PlacementState::Failed, PlacementState::Unplaced, PlacementState::Stopped] as $state) {
            foreach ([$state->value, $state->value . '-old'] as $index) {
                $this->assertSame(AgentLocationKind::Unknown, $placement->locate('render', $index)->kind);
                $this->assertSame(AgentLocationKind::Unknown, $follower->locate('render', $index)->kind);
            }
        }
        $handed = $this->topics[spl_object_id($placement)]->subscribe('node-c');
        $this->assertCount(2, $handed);
        $this->assertSame(PeerTopicName::PlacementView, $handed[1]->topic);
        $this->assertEquals($view, $handed[1]->picture->view);
    }

    /**
     * And it says nothing on the ticks in between, which is nearly all of them. A frame per tick
     * per node would be this mesh's loudest traffic by far, and it would say nothing new.
     */
    public function testTheLeaderIsSilentWhileNothingMoves(): void
    {
        $mesh = new PlacementViewTestMesh();
        $placement = new ClusterPlacement(self::SELF, $mesh, new PlacementViewTestExecutor());
        $this->bindTopics($placement, self::SELF);
        $placement->onBecameLeader(1000.0);
        FakePlacementMesh::status($placement, 'node-b', PeerAgentStatusDTO::started('render', '9', 1));
        $placement->tick(1.0);
        $published = $this->topics[spl_object_id($placement)]->original->snapshot()->version;

        $placement->tick(2.0);
        $placement->tick(3.0);

        $this->assertSame($published, $this->topics[spl_object_id($placement)]->original->snapshot()->version);
    }

    /**
     * A node that stops hosting an agent is news of the same kind as one that starts hosting it:
     * a copy that kept the departed agent would forward to a node that would drop the signal.
     */
    public function testThePublishedViewFollowsAgentsAway(): void
    {
        $mesh = new PlacementViewTestMesh([self::SELF, 'node-b']);
        $placement = new ClusterPlacement(self::SELF, $mesh, new PlacementViewTestExecutor());
        $this->bindTopics($placement, self::SELF);
        $placement->onBecameLeader(1000.0);
        $order = new PlacementId('node-b', 0, 1);
        $topics = $this->topics[spl_object_id($placement)];
        $topics->hosted('node-b', new HostedAgentsPicture([
            new PeerPlacedAgentEntry('render', '9', $order, PlacementState::Started, workerStarted: true),
        ], null));
        $placement->tick(1000.0);
        $this->assertSame('node-b', $placement->locate('render', '9')->nodeId);

        $topics->removed('node-b', new HostedAgentRemoval('render', '9', $order));
        $placement->tick(1001.0);

        $this->assertNull($placement->registry()->get('render:9'));
        $this->assertSame([], $this->lastView($placement)->agents);
    }

    /**
     * A node that has just linked holds no picture at all, and the per-tick comparison only
     * speaks when something CHANGES — so without this hand-over the newcomer would wait for the
     * next placement anywhere in the cluster to learn about all the others.
     */
    public function testAFreshlyLinkedNodeIsHandedTheWholeView(): void
    {
        $mesh = new PlacementViewTestMesh();
        $placement = new ClusterPlacement(self::SELF, $mesh, new PlacementViewTestExecutor());
        $this->bindTopics($placement, self::SELF);
        $placement->onBecameLeader(1000.0);
        FakePlacementMesh::status($placement, 'node-b', PeerAgentStatusDTO::started('render', '9', 1));


        $placement->tick(1000.0);
        $handed = $this->topics[spl_object_id($placement)]->subscribe('node-c');
        $this->assertCount(2, $handed);
        $this->assertSame(PeerTopicName::PlacementView, $handed[1]->topic);
        $this->assertSame(['node-b'], array_keys($handed[1]->picture->view->agents));
    }

    /**
     * A node that does not lead hands over no VIEW: the picture is not its to give, and a stale
     * copy passed on as fact is how two nodes end up forwarding to different places. What it does
     * hand over is its own placement report (HIL-719) — that one is its to give, being the list
     * of agents it hosts itself.
     */
    public function testANonLeaderHandsOverNoViewOnALink(): void
    {
        $mesh = new PlacementViewTestMesh();
        $placement = new ClusterPlacement(self::SELF, $mesh, new PlacementViewTestExecutor());
        $this->bindTopics($placement, self::SELF);
        $this->observeView($placement, 'leader', $this->view(['node-b' => [['render', '9']]]));


        $handed = $this->topics[spl_object_id($placement)]->subscribe('node-c');
        $this->assertCount(2, $handed);
        $this->assertSame(PeerTopicName::HostedAgents, $handed[0]->topic);
        $this->assertSame([], $handed[0]->picture->agents);
        $this->assertSame(PeerTopicName::PlacementView, $handed[1]->topic);
        $this->assertNull($handed[1]->picture->view);
    }

    /**
     * A node hosting an agent the leader's view gives to another node says so at once (HIL-976):
     * one report to the leader as soon as the view changes.
     */
    public function testTheHostedPictureKeepsAnInstanceTheViewPlacesElsewhere(): void
    {
        $mesh = new PlacementViewTestMesh();
        $placement = $this->hosting($mesh, ['render', '9']);

        $this->observeView($placement, 'leader', $this->view(['node-b' => [['render', '9']]]));

        $handed = $this->topics[spl_object_id($placement)]->subscribe('leader');
        $this->assertSame(PeerTopicName::HostedAgents, $handed[0]->topic);
        $this->assertSame(['render:9'], array_keys($handed[0]->picture->entriesByOrderKey()));
    }

    /**
     * The report is the node's COMPLETE hosted set, not just the disputed agent: the leader reads
     * a report in both directions and would re-place every agent of this node the frame left out.
     */
    public function testTheHostedPictureNamesEveryHostedAgent(): void
    {
        $mesh = new PlacementViewTestMesh();
        $placement = $this->hosting($mesh, ['render', '9'], ['chat', null]);

        $this->observeView($placement, 'leader', $this->view([
            'node-b' => [['render', '9']],
            self::SELF => [['chat', null]],
        ]));

        $handed = $this->topics[spl_object_id($placement)]->subscribe('leader');
        $this->assertSame(['render:9', 'chat'], array_keys($handed[0]->picture->entriesByOrderKey()));
    }

    /**
     * Three views give no cause: one naming this node, one not naming the agent at all (a fresh
     * leader publishes before the reports are in), and one relayed by a node that is not its
     * leader, which is dropped before it is taken.
     */
    public function testChangingOrUnconfirmedViewsDoNotWithdrawLocalHostedFacts(): void
    {
        $mesh = new PlacementViewTestMesh();
        $placement = $this->hosting($mesh, ['render', '9']);

        $this->observeView($placement, 'leader', $this->view([self::SELF => [['render', '9']]]));
        $this->observeView($placement, 'leader', $this->view(['node-b' => [['chat', null]]]));
        $this->observeView($placement, 'node-c', $this->view(['node-b' => [['render', '9']]]));

        $this->assertSame(['render:9'], array_keys($placement->hostedAgentsPicture()->entriesByOrderKey()));
    }

    /**
     * End to end: the node's report reaches a leader that placed the agent on node-b, the leader
     * tells this node to stop its copy, and once the node has done so the same view is quiet.
     */
    public function testTheLeaderStopsTheCopyTheNodeReported(): void
    {
        $leaderMesh = new PlacementViewTestMesh();
        $leader = new ClusterPlacement('leader', $leaderMesh, new PlacementViewTestExecutor());
        $this->bindTopics($leader, 'leader');
        $leader->onBecameLeader(1000.0, 1);
        FakePlacementMesh::status($leader, 'node-b', PeerAgentStatusDTO::started('render', '9', 1));
        $mesh = new PlacementViewTestMesh();
        $placement = $this->hosting($mesh, ['render', '9']);

        $this->observeView($placement, 'leader', $this->view(['node-b' => [['render', '9']]]));
        $this->topics[spl_object_id($leader)]->hosted(self::SELF, $placement->hostedAgentsPicture());
        $leader->tick(1000.0);

        $this->assertCount(1, $leaderMesh->sent);
        [$nodeId, $stop] = $leaderMesh->sent[0];
        $this->assertSame(self::SELF, $nodeId);
        $this->assertInstanceOf(PeerStopAgentDTO::class, $stop, 'The reported copy is told to stop');
        $this->assertSame('node-b', $leader->registry()->get('render:9')?->nodeId, 'The leader-owned placement is unchanged');

        $mesh->receiveStopRequest($placement, 'leader', $stop);
        $leaderMesh->completeRequest($stop, $mesh->outcomes[0][1]);
        $this->assertSame('node-b', $leader->registry()->get('render:9')?->nodeId);
        $mesh->sent = [];
        $this->observeView($placement, 'leader', $this->view(['node-b' => [['render', '9']]]));

        $this->assertSame([], $placement->hostedAgentsPicture()->agents, 'The stopped copy is withdrawn');
    }

    /**
     * A view one hop older than the registry does not cost the rightful copy: the leader, whose
     * registry puts the agent on this node, takes the report as the agent started here.
     */
    public function testAStaleViewDoesNotStopARightfullyPlacedAgent(): void
    {
        $leaderMesh = new PlacementViewTestMesh();
        $leader = new ClusterPlacement('leader', $leaderMesh, new PlacementViewTestExecutor());
        $this->bindTopics($leader, 'leader');
        $leader->onBecameLeader(1000.0, 1);
        $mesh = new PlacementViewTestMesh();
        $placement = $this->hosting($mesh, ['render', '9']);
        FakePlacementMesh::status($leader, self::SELF,
            PeerAgentStatusDTO::started('render', '9', 1, $placement->localPlacementId('render:9'), 1));

        $this->observeView($placement, 'leader', $this->view(['node-b' => [['render', '9']]]));
        $this->topics[spl_object_id($leader)]->hosted(self::SELF, $placement->hostedAgentsPicture());
        $leader->tick(1000.0);

        $stops = array_filter($leaderMesh->sent, static fn(array $sent): bool => $sent[1] instanceof PeerStopAgentDTO);
        $this->assertSame([], $stops, 'No stop for the copy the registry names');
        $this->assertSame(self::SELF, $leader->registry()->get('render:9')?->nodeId);
    }

    /**
     * Builds a coordinator on a node that has never taken a term.
     *
     * @return ClusterPlacement Placement coordinator with an empty registry
     */
    private function follower(): ClusterPlacement
    {
        $placement = new ClusterPlacement(self::SELF, new PlacementViewTestMesh(), new PlacementViewTestExecutor());
        $this->bindTopics($placement, self::SELF);
        $this->observeMaster('leader', 1);

        return $placement;
    }

    /**
     * Builds a coordinator on a node the leader has placed the given agents on, with the frames
     * those placements answered cleared from its mesh.
     *
     * @param PlacementViewTestMesh $mesh Mesh the coordinator sends through
     * @param array{0: string, 1: ?string} ...$agents Agent type and index per hosted agent
     * @return ClusterPlacement Placement coordinator hosting the agents
     */
    private function hosting(PlacementViewTestMesh $mesh, array ...$agents): ClusterPlacement
    {
        $placement = new ClusterPlacement(self::SELF, $mesh, new PlacementViewTestExecutor());
        $this->bindTopics($placement, self::SELF);
        $this->observeMaster('leader', 1);
        foreach ($agents as [$agentType, $agentIndex]) {
            $id = new PlacementId('leader', 1, count($mesh->sent) + 1);
            $mesh->receivePlaceRequest($placement, 'leader', new PeerPlaceAgentDTO($agentType, $agentIndex, $id));
        }
        $mesh->sent = [];

        return $placement;
    }

    private function bindTopics(ClusterPlacement $placement, string $node): void
    {
        $this->topics[spl_object_id($placement)] = new PlacementTopicsFixture($node, $placement);
    }

    private function observeView(ClusterPlacement $placement, string $node, PlacementView $view): void
    {
        $this->topics[spl_object_id($placement)]->view($node, $view);
        $placement->tick(0.0);
    }

    /**
     * Builds a placement-view frame from a plain node-to-agents map.
     *
     * @param array<string|int, list<array{0: string, 1: ?string}>> $agents Agent type and index per node
     * @param string $leaderNodeId Node that stamped the frame as its own picture
     * @return PlacementView View frame a leader would publish
     */
    private function view(array $agents, string $leaderNodeId = 'leader'): PlacementView
    {
        $entries = [];
        foreach ($agents as $nodeId => $placed) {
            $entries[$nodeId] = array_map(
                static fn(array $agent): PeerPlacedAgentEntry => new PeerPlacedAgentEntry($agent[0], $agent[1]),
                $placed,
            );
        }

        $records = [];
        foreach ($agents as $nodeId => $placed) {
            foreach ($placed as [$type, $index]) {
                $records[] = new PlacementRecord($type, $index, (string)$nodeId, PlacementState::Started);
            }
        }

        return new PlacementView($leaderNodeId, $entries, new PlacementSnapshot($leaderNodeId, 1, ++$this->viewRevision, $records));
    }

    private function lastView(ClusterPlacement $placement): PlacementView
    {
        $view = $this->topics[spl_object_id($placement)]->original->snapshot()->picture->view;
        $this->assertInstanceOf(PlacementView::class, $view);
        return $view;
    }
}

/**
 * A mesh that keeps what it was told instead of sending it.
 */
final class PlacementViewTestMesh implements PlacementMesh
{
    use PlacementRequestFixture;

    /** @var string Capacity tag every node declares: room for the agents these cases host (HIL-447) */
    private const string SLOTS = 'slots=10';

    /** @var list<array{0: string, 1: PeerDTO}> Node-addressed frames, as [nodeId, frame] */
    public array $sent = [];

    /** @var list<PeerDTO> Broadcast frames, in order */
    public array $broadcast = [];

    /** @param list<string> $online Current online roster when the test supplies one */
    public function __construct(private readonly array $online = [])
    {
    }

    /**
     * @param string $nodeId Node the frame is addressed to
     * @param PeerDTO $frame Frame to deliver
     * @return bool True always; these cases need no unlinked node
     */
    public function sendToNode(string $nodeId, PeerDTO $frame): bool
    {
        $this->sent[] = [$nodeId, $frame];

        return true;
    }

    /**
     * @param PeerDTO $frame Frame to deliver to every node
     */
    public function broadcastToNodes(PeerDTO $frame): void
    {
        $this->broadcast[] = $frame;
    }

    /**
     * @param string $nodeId Node id to look up
     * @return ?list<string> Advertised capability tags; the slots a node needs to take a place frame
     */
    public function nodeCapabilities(string $nodeId): ?array
    {
        return [self::SLOTS];
    }

    /**
     * @param string $nodeId Node id to look up
     * @return NodePlacementReading Always open; these cases block no node
     */
    public function nodePlacementReading(string $nodeId): NodePlacementReading
    {
        return NodePlacementReading::Open;
    }

    /**
     * @return list<string> Currently-online node ids; none here
     */
    public function onlineNodeIds(): array
    {
        return $this->online;
    }

    public function afterRtWritesAnswered(Closure $then): void
    {
        $then();
    }
}

/**
 * An executor these cases never reach: the view is built from what nodes report, not from what
 * this one runs.
 */
final class PlacementViewTestExecutor implements PlacementExecutor
{
    /**
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @return list<string> Required capability tags; none here
     */
    public function requiredCapabilities(string $agentType, ?string $agentIndex): array
    {
        return [];
    }

    /**
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @return ResourceProfile Empty profile
     */
    public function placementProfile(string $agentType, ?string $agentIndex): ResourceProfile
    {
        return ResourceProfile::none();
    }

    /**
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param ?AgentStartSink $immediateStartSink Synchronous notification port for this call
     * @return int Worker id a placement would land on
     */
    public function executePlacement(string $agentType, ?string $agentIndex, ?AgentStartSink $immediateStartSink = null): int
    {
        return 1;
    }

    /**
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @return ?int Worker id a placement lands on; this fake never waits for a worker
     */
    public function placedWorkerId(string $agentType, ?string $agentIndex): ?int
    {
        return 1;
    }

    public function busyUntilMs(string $agentType, ?string $agentIndex): ?int
    {
        return null;
    }

    /**
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param ?Closure(): void $stopped Told at once: this fake runs nothing to wait for
     * @param ?AgentStartSink $immediateStartSink Synchronous notification port for this call
     */
    public function revokePlacement(
        string $agentType,
        ?string $agentIndex,
        ?Closure $stopped = null,
        ?AgentStartSink $immediateStartSink = null,
    ): void
    {
        $stopped?->__invoke();
    }
}

/**
 * Project facade declaring the two agent types these cases publish as policy-placed.
 *
 * Abstract because only its registry constant is read: nothing here builds a database.
 */
abstract class PlacementViewTestHilos extends Hilos
{
    public const array AGENTS = [
        'render' => [
            AgentRegistryKey::INDEXED => true,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        'chat' => [AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY],
    ];
}
