<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Placement;

use Closure;
use Hilos\Cluster\Admission\NodeWorkReadiness;
use Hilos\Cluster\BrowserEntranceState;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Connections\ClusterClientLocation;
use Hilos\Cluster\Leadership;
use Hilos\Cluster\LeadershipTerm;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerNodeDrainDTO;
use Hilos\Cluster\Peer\DTO\PeerNodeDrainStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementModeDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementModeStatusDTO;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\NodeDrainControl;
use Hilos\Cluster\Placement\NodeDrainEntry;
use Hilos\Cluster\Placement\NodeDrainMesh;
use Hilos\Cluster\Placement\NodeDrainReport;
use Hilos\Cluster\Placement\NodeDrainState;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeControl;
use Hilos\Cluster\Placement\NodePlacementModeMesh;
use Hilos\Cluster\Placement\NodePlacementModeOutcome;
use Hilos\Cluster\Placement\NodePlacementModeRefusal;
use Hilos\Cluster\Placement\NodePlacementModeResult;
use Hilos\Cluster\Placement\NodePlacementModeState;
use Hilos\Cluster\Placement\NodeUncordonOutcome;
use Hilos\Cluster\Placement\PlacementExecutor;
use Hilos\Cluster\Placement\PlacementMesh;
use Hilos\Constants\EnvConstants;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Random\RandomException;

/** Hold each answer separately while changing only the fact under test. */
final class NodeDrainControlTest extends TestCase
{
    private ?ClusterContext $previousCluster;
    private ?EnvAccessor $previousEnv;
    private NodeDrainControl $control;
    private NodePlacementModeControl $modes;
    private NodePlacementModeMesh&NodeDrainMesh $mesh;
    private bool $leads = true;
    private bool $quorum = true;
    private int $term = 7;
    private string $start = 'first';

    /** @var list<PeerPlacementModeDTO> Mode requests */
    private array $orders = [];

    /** @var list<PeerNodeDrainDTO> Drain operations */
    private array $requests = [];

    /** @var list<NodeDrainReport> Results returned to the callers */
    private array $reports = [];

    /** @var list<NodeUncordonOutcome> Ends of the commands to lift a block */
    private array $openings = [];

    /** @var bool Whether the mesh takes a request and then cannot obtain entropy */
    private bool $entropyRefused = false;

    /** @var list<string> Nodes the mesh may be asked to reach */
    private array $reachable = ['s'];

    /** @var array<string, ?string> Start on the link with a node, null while the link is cut; other nodes answer the common start */
    private array $links = [];

    private Closure $mayAdmit;
    private Closure $answer;

    protected function setUp(): void
    {
        $this->previousEnv = Hilos::$env;
        $this->previousCluster = Hilos::$cluster;
        Hilos::$env = new EnvAccessor();
        foreach ([
            EnvConstants::CLUSTER_ENABLED->name => 'true',
            EnvConstants::CLUSTER_NODE_ID->name => 'a',
            EnvConstants::CLUSTER_NODE_NAME->name => 'Node a',
            EnvConstants::CLUSTER_NODE_ROLE->name => NodeRole::Master->value,
            EnvConstants::CLUSTER_NODE_CAPABILITIES->name => '',
            EnvConstants::CLUSTER_PEER_ADVERTISE->name => '',
            EnvConstants::CLUSTER_PEER_HOST->name => '127.0.0.1',
            EnvConstants::CLUSTER_PEER_PORT->name => '0',
        ] as $key => $value) {
            putenv($key . '=' . $value);
        }
        Hilos::$cluster = new ClusterContext();
        $leader = $this->createStubForIntersectionOfInterfaces([Leadership::class, LeadershipTerm::class]);
        $leader->method('amLeader')->willReturnCallback(fn (): bool => $this->leads);
        $leader->method('leaderId')->willReturn('a');
        $leader->method('hasQuorum')->willReturnCallback(fn (): bool => $this->quorum);
        $leader->method('term')->willReturnCallback(fn (): int => $this->term);
        Hilos::$cluster->registerLeadership($leader);
        $this->recordPeer();
        Hilos::$cluster->registry()->notePlacementMode('s', NodePlacementMode::Open, 2, 1.0);

        $mesh = $this->createStubForIntersectionOfInterfaces([NodePlacementModeMesh::class, NodeDrainMesh::class]);
        $mesh->method('drainStart')->willReturnCallback(
            fn (string $nodeId): ?string => array_key_exists($nodeId, $this->links) ? $this->links[$nodeId] : $this->start,
        );
        $mesh->method('orderPlacementMode')->willReturnCallback(
            function (string $nodeId, PeerPlacementModeDTO $order, Closure $answer, Closure $mayAdmit): void {
                self::assertContains($nodeId, $this->reachable);
                $this->orders[] = $order;
                $this->answer = $answer;
                $this->mayAdmit = $mayAdmit;
                $this->requireEntropy();
            },
        );
        $mesh->method('requestDrain')->willReturnCallback(
            function (string $nodeId, PeerNodeDrainDTO $request, Closure $answer, Closure $mayAdmit): void {
                self::assertContains($nodeId, $this->reachable);
                $this->requests[] = $request;
                $this->answer = $answer;
                $this->mayAdmit = $mayAdmit;
                $this->requireEntropy();
            },
        );
        $mesh->method('applyPlacementModeOrder')->willReturnCallback(
            function (PeerPlacementModeDTO $order, Closure $answer): void {
                $this->orders[] = $order;
                $this->answer = $answer;
            },
        );
        $this->mesh = $mesh;
        $this->modes = new NodePlacementModeControl('a', $mesh);
        $this->control = new NodeDrainControl('a', $this->modes, $mesh, new NodeDrainState('a', []));
    }

    protected function tearDown(): void
    {
        Hilos::$cluster = $this->previousCluster;
        Hilos::$env = $this->previousEnv;
    }

    public function testAdmissionRefusalsAndQuorumAtBothSteps(): void
    {
        $this->leads = false;
        $this->request();
        $this->leads = true;
        $this->quorum = false;
        $this->request();
        $this->quorum = true;
        $this->control->request('missing', $this->record(...));
        Hilos::$cluster->registry()->withdrawPlacementStatement('s');
        $this->request();
        self::assertSame(['not_leader', 'no_quorum', 'unknown_node', 'mode_unconfirmed'], array_column($this->reports, 'reason'));
        self::assertSame([], $this->orders);

        Hilos::$cluster->registry()->notePlacementMode('s', NodePlacementMode::Open, 2, 1.0);
        $this->modes->change('s', NodePlacementMode::Blocked, static function (): void {});
        $this->request();
        self::assertSame('busy', $this->reports[4]->reason);
        ($this->answer)(new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed));
        $this->request();
        self::assertTrue(($this->mayAdmit)());
        $this->start = 'next';
        self::assertFalse(($this->mayAdmit)(), 'The current route no longer leads to the process that confirmed the mode');
        $this->start = 'first';
        self::assertTrue(($this->mayAdmit)());
        $this->quorum = false;
        self::assertFalse(($this->mayAdmit)());
        $this->confirmBlock();
        self::assertSame('unknown', $this->reports[5]->status);
        self::assertSame('blocked', $this->reports[5]->mode);
        self::assertSame([], $this->requests);

        $this->quorum = true;
        $this->request();
        $this->respond('none', 0);
        self::assertSame('begin', $this->requests[1]->action);
        self::assertTrue(($this->mayAdmit)());
        $this->quorum = false;
        self::assertFalse(($this->mayAdmit)());
        $this->respond('in_progress', 1);
        self::assertSame('unknown', $this->reports[6]->status);
    }

    public function testABlockMustBeConfirmedAndAnExistingBlockStillNeedsBegin(): void
    {
        $this->request();
        self::assertEquals([new PeerPlacementModeDTO(NodePlacementMode::Blocked, 3, 7)], $this->orders);
        $this->confirmBlock(false);
        self::assertSame('unknown', $this->reports[0]->status);
        self::assertSame([], $this->requests);
        $this->request();
        $this->confirmBlock();
        self::assertEquals([new PeerNodeDrainDTO(7, 'first', 3, 'begin')], $this->requests);
        self::assertCount(1, $this->reports);
        ($this->answer)(new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader));
        self::assertSame('node_refused', $this->reports[1]->reason);
        self::assertSame('blocked', $this->reports[1]->mode);

        $this->request();
        $this->respond('none', 0);
        self::assertSame(['begin', 'read', 'begin'], array_column($this->requests, 'action'));
        $this->respond('in_progress', 1);
        self::assertSame('in_progress', $this->reports[2]->status);
        self::assertSame(['first', 'blocked', 3, true, 1], [
            $this->reports[2]->start, $this->reports[2]->mode, $this->reports[2]->revision, $this->reports[2]->confirmed, $this->reports[2]->version,
        ]);
        self::assertSame([null, null, null, null], [
            $this->reports[2]->total, $this->reports[2]->moved, $this->reports[2]->remaining, $this->reports[2]->withdrawn,
        ]);
        $this->control->status('s', $this->record(...), $this->reports[2]->start, $this->reports[2]->revision);
        $pending = new NodeDrainEntry('job', null, null, NodeDrainEntry::PENDING, 's');
        $this->respond('in_progress', 2, [$pending]);
        self::assertSame([1, 0, [$pending], []], [
            $this->reports[3]->total, $this->reports[3]->moved, $this->reports[3]->remaining, $this->reports[3]->withdrawn,
        ]);
        self::assertCount(2, $this->orders);
    }

    public function testQuorumLostAtAdmissionProvesRefusalForBothOrders(): void
    {
        $this->request();
        $this->quorum = false;
        self::assertFalse(($this->mayAdmit)());
        $this->quorum = true;
        ($this->answer)(new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
        self::assertSame(['refused', 'no_quorum', 'open', 2, true], [
            $this->reports[0]->status, $this->reports[0]->reason, $this->reports[0]->mode, $this->reports[0]->revision, $this->reports[0]->confirmed,
        ]);
        self::assertSame([], $this->requests);

        $this->request();
        $this->confirmBlock();
        self::assertSame(['begin'], array_column($this->requests, 'action'));
        $this->quorum = false;
        self::assertFalse(($this->mayAdmit)());
        $this->control->retire();
        ($this->answer)(new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
        self::assertSame(['refused', 'no_quorum', 'blocked', 3, true], [
            $this->reports[1]->status, $this->reports[1]->reason, $this->reports[1]->mode, $this->reports[1]->revision, $this->reports[1]->confirmed,
        ]);
        self::assertSame(['begin'], array_column($this->requests, 'action'));
    }

    public function testUncertainBlockAndBeginReadTheSameSourceWithoutRepeatingAnOrder(): void
    {
        $this->request();
        $this->block();
        ($this->answer)(new PeerRequestOutcome(DeliveryOutcome::Unknown));
        self::assertSame(['read'], array_column($this->requests, 'action'));
        $this->respond('none', 0);
        self::assertSame('none', $this->reports[0]->status);
        $this->request();
        $this->respond('none', 0);
        ($this->answer)(new PeerRequestOutcome(DeliveryOutcome::Unknown));
        self::assertSame(['read', 'read', 'begin', 'read'], array_column($this->requests, 'action'));
        self::assertSame(new PeerNodeDrainDTO(7, 'first', 3, 'read')->toArray(), $this->requests[3]->toArray());
        ($this->answer)(new PeerRequestOutcome(DeliveryOutcome::Unknown));
        ($this->answer)(new PeerRequestOutcome(DeliveryOutcome::Unknown));
        self::assertCount(2, $this->reports);
        self::assertSame('unknown', $this->reports[1]->status);
        self::assertSame('blocked', $this->reports[1]->mode);
        self::assertTrue($this->reports[1]->confirmed);
        self::assertNull($this->reports[1]->total);
        self::assertCount(1, $this->orders);
    }

    public function testSourceExpiryProvesNoAdmissionButHandlerFailureRequiresReadback(): void
    {
        $this->request();
        ($this->answer)(new PeerRequestOutcome(DeliveryOutcome::Expired));
        self::assertSame(['refused', 'node_refused', 'open'], [
            $this->reports[0]->status, $this->reports[0]->reason, $this->reports[0]->mode,
        ]);

        $this->request();
        $this->confirmBlock();
        ($this->answer)(new PeerRequestOutcome(DeliveryOutcome::Expired));
        self::assertSame(['refused', 'node_refused', 'blocked'], [
            $this->reports[1]->status, $this->reports[1]->reason, $this->reports[1]->mode,
        ]);

        $this->request();
        $this->respond('none', 0);
        ($this->answer)(new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed));
        self::assertCount(2, $this->reports);
        self::assertSame(['begin', 'read', 'begin', 'read'], array_column($this->requests, 'action'));
        $this->respond('in_progress', 1);
        self::assertSame(['in_progress', null, 'blocked', 1], [
            $this->reports[2]->status, $this->reports[2]->reason, $this->reports[2]->mode, $this->reports[2]->version,
        ]);
    }

    public function testConcurrentRequestsShareAdmissionAndACallbackCanReadTheFinalRecord(): void
    {
        $this->control->request('s', function (NodeDrainReport $report): void {
            $this->record($report);
            $this->request();
        });
        $this->request();
        $this->confirmBlock();
        $this->request();
        self::assertCount(1, $this->orders);
        self::assertCount(1, $this->requests);
        self::assertSame([], $this->reports);
        $this->respond('in_progress', 1);
        self::assertCount(3, $this->reports);
        self::assertSame($this->reports[0], $this->reports[1]);
        self::assertSame($this->reports[0], $this->reports[2]);
        $this->respond('complete', 2);
        $this->request();
        $this->respond('complete', 2);
        self::assertSame(['begin', 'read', 'read'], array_column($this->requests, 'action'));
        self::assertCount(5, $this->reports);
        self::assertSame('complete', $this->reports[3]->status);
        self::assertEquals($this->reports[3], $this->reports[4]);
    }

    public function testReadingNeverBeginsAndDiscardsAnIncompleteVersion(): void
    {
        $this->control->status('s', $this->record(...));
        self::assertSame('none', $this->reports[0]->status);
        self::assertSame([], $this->requests);
        $this->block();
        $this->control->status('s', $this->record(...), 'first', 3);
        $old = new NodeDrainEntry('job', null, null, NodeDrainEntry::PENDING, 's');
        $this->respond('in_progress', 3, [$old], 1);
        self::assertEquals(new PeerNodeDrainDTO(7, 'first', 3, 'read', 3, 1), $this->requests[1]);
        $moved = new NodeDrainEntry('job', null, null, NodeDrainEntry::MOVED, 't');
        $this->respond('in_progress', 4, [$moved]);
        self::assertEquals($this->requests[0], $this->requests[2]);
        self::assertCount(1, $this->reports);
        $this->respond('partial', 5, [$moved], 1);
        $pending = new NodeDrainEntry('job', '0', null, NodeDrainEntry::REMAINING, 's', NodeDrainEntry::PINNED);
        $this->respond('partial', 5, [$pending]);
        self::assertSame('partial', $this->reports[1]->status);
        self::assertSame(2, $this->reports[1]->total);
        self::assertSame(1, $this->reports[1]->moved);
        self::assertSame([$pending], $this->reports[1]->remaining);
        self::assertSame(['read', 'read', 'read', 'read'], array_column($this->requests, 'action'));
        self::assertSame([], $this->orders);
    }

    public function testStaleKeysAndLateTermsCannotAuthorizeAnotherStart(): void
    {
        $this->block();
        $this->control->status('s', $this->record(...), 'first', 1);
        $this->control->status('s', $this->record(...), 'old', 3);
        $this->control->status('s', $this->record(...), 'first');
        self::assertSame([], $this->requests);
        $this->request();
        $this->respond('none', 0);
        $this->term++;
        self::assertFalse(($this->mayAdmit)());
        $this->respond('in_progress', 1);
        $this->request();
        $this->start = 'next';
        $this->recordPeer();
        $this->respond('none', 0);
        self::assertSame(['unknown', 'unknown', 'unknown', 'unknown', 'unknown'], array_column($this->reports, 'status'));
        self::assertSame(['read', 'begin', 'read'], array_column($this->requests, 'action'));
        self::assertSame([], $this->orders);

        Hilos::$cluster->registry()->notePlacementMode('s', NodePlacementMode::Blocked, 3, 3.0);
        $this->control->status('s', $this->record(...));
        self::assertSame('next', $this->requests[3]->start);
        Hilos::$cluster->registry()->notePlacementMode('s', NodePlacementMode::Blocked, 4, 4.0);
        self::assertFalse(($this->mayAdmit)());
        ($this->answer)(new PeerRequestOutcome(DeliveryOutcome::Done, reply: new PeerNodeDrainStatusDTO('next', 3, 2, 'complete')));
        self::assertSame('unknown', $this->reports[5]->status);
        self::assertSame(4, $this->reports[5]->revision);
        self::assertNull($this->reports[5]->version);
    }

    /** Retiring a pass also separates concurrent admissions even when the term and source key are unchanged. */
    public function testAnOldReadCannotBeginOrAnswerTheNextAdmission(): void
    {
        $this->block();
        $this->request();
        $this->request();
        $oldReply = $this->answer;
        $oldPermission = $this->mayAdmit;
        $this->control->retire();
        $this->request();
        self::assertFalse($oldPermission());
        self::assertTrue(($this->mayAdmit)());
        $oldReply(new PeerRequestOutcome(DeliveryOutcome::Done, reply: new PeerNodeDrainStatusDTO('first', 3, 0, 'none')));
        self::assertSame(['unknown', 'unknown'], array_column($this->reports, 'status'));
        $this->respond('complete', 2);
        self::assertSame(['unknown', 'unknown', 'complete'], array_column($this->reports, 'status'));
        self::assertSame(['read', 'read'], array_column($this->requests, 'action'));
    }

    public function testTheLastBrowserEntranceIsRefusedWithoutAFrameToTheSource(): void
    {
        $registry = Hilos::$cluster->registry();
        $this->master('s', BrowserEntranceState::Starting);
        $this->master('m', BrowserEntranceState::Starting);
        $this->request();
        $this->links = ['m' => null];
        $registry->markOffline('m', 2.0);
        $registry->noteBrowserEntrance('m', BrowserEntranceState::Open);
        $this->request();
        $registry->recordPeer(NodeIdentity::of('w', 'Worker', NodeRole::Slave, []), 1.0, $this->start);
        $registry->noteBrowserEntrance('w', BrowserEntranceState::Open);
        $registry->noteBrowserEntrance('s', BrowserEntranceState::Open);
        $this->request();
        foreach ($this->reports as $report) {
            self::assertSame(['refused', 'no_browser_entrance', 'open', 2, true, null, null], [
                $report->status, $report->reason, $report->mode, $report->revision, $report->confirmed, $report->browserEntrance, $report->browsers,
            ]);
        }
        self::assertCount(3, $this->reports);
        self::assertSame([], $this->orders);

        $this->links = [];
        $this->master('m', BrowserEntranceState::Open);
        $this->request();
        self::assertCount(1, $this->orders);
        self::assertTrue(($this->mayAdmit)());
        $registry->noteBrowserEntrance('m', BrowserEntranceState::Leaving);
        self::assertFalse(($this->mayAdmit)(), 'The replacement closed its entrance before the block order left');
        ($this->answer)(new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
        self::assertSame(['refused', 'no_browser_entrance', 'open', 2], [
            $this->reports[3]->status, $this->reports[3]->reason, $this->reports[3]->mode, $this->reports[3]->revision,
        ]);
        self::assertSame([], $this->requests);
    }

    public function testASecondDrainAtOnceCannotTakeTheLastEntrance(): void
    {
        $this->reachable = ['s', 'm'];
        $this->master('s', BrowserEntranceState::Open);
        $this->master('m', BrowserEntranceState::Open);
        Hilos::$cluster->registry()->notePlacementMode('m', NodePlacementMode::Open, 1, 1.0);
        $this->request();
        $this->control->request('m', $this->record(...));
        self::assertSame(['m', 'refused', 'no_browser_entrance'], [$this->reports[0]->nodeId, $this->reports[0]->status, $this->reports[0]->reason]);
        self::assertCount(1, $this->orders);
        self::assertTrue(($this->mayAdmit)(), 'The refused request left the first drain its replacement');

        Hilos::$cluster->registerLocalStart($this->start);
        Hilos::$cluster->noteBrowserEntrance(BrowserEntranceState::Open);
        $this->control->request('m', $this->record(...));
        self::assertCount(1, $this->reports);
        self::assertEquals(
            [new PeerPlacementModeDTO(NodePlacementMode::Blocked, 3, 7), new PeerPlacementModeDTO(NodePlacementMode::Blocked, 2, 7)],
            $this->orders,
        );
        self::assertTrue(($this->mayAdmit)(), 'A third entrance lets two drains run at once');
    }

    /** The previous leader may have begun the other master's drain, with the word about its entrance still on its way here. */
    public function testAfterAnElectionABlockedMasterReplacesTheLeaderOnlyOnceItsRecordIsRead(): void
    {
        $this->reachable = ['a', 'm'];
        Hilos::$cluster->registerLocalStart($this->start);
        Hilos::$cluster->registerLocalPlacementMode(new NodePlacementModeState(NodePlacementMode::Open, 2));
        Hilos::$cluster->noteBrowserEntrance(BrowserEntranceState::Open);
        $this->master('m', BrowserEntranceState::Open);
        Hilos::$cluster->registry()->notePlacementMode('m', NodePlacementMode::Blocked, 3, 1.0);
        $this->elect();
        $this->control->request('a', $this->record(...));
        self::assertSame(['a', 'refused', 'no_browser_entrance'], [$this->reports[0]->nodeId, $this->reports[0]->status, $this->reports[0]->reason]);
        self::assertSame([], $this->orders);

        $this->control->advance($this->term, 10, static fn (): bool => true);
        self::assertSame(['read'], array_column($this->requests, 'action'));
        $this->respond('none', 0);
        $this->control->request('a', $this->record(...));
        self::assertEquals([new PeerPlacementModeDTO(NodePlacementMode::Blocked, 3, 7)], $this->orders);
        Hilos::$cluster->registerLocalPlacementMode(new NodePlacementModeState(NodePlacementMode::Blocked, 3));
        $this->confirmBlock(false);
        self::assertSame(['read', 'begin'], array_column($this->requests, 'action'));
        $this->respond('in_progress', 1);
        self::assertSame(['a', 'in_progress'], [$this->reports[1]->nodeId, $this->reports[1]->status]);
    }

    public function testAfterAnElectionAMasterThatIsNotBlockedReplacesTheLeaderAtOnce(): void
    {
        Hilos::$cluster->registerLocalStart($this->start);
        Hilos::$cluster->registerLocalPlacementMode(new NodePlacementModeState(NodePlacementMode::Open, 2));
        Hilos::$cluster->noteBrowserEntrance(BrowserEntranceState::Open);
        $this->master('m', BrowserEntranceState::Open);
        Hilos::$cluster->registry()->notePlacementMode('m', NodePlacementMode::Open, 3, 1.0);
        $this->elect();
        $this->control->request('a', $this->record(...));
        self::assertSame([], $this->reports);
        self::assertEquals([new PeerPlacementModeDTO(NodePlacementMode::Blocked, 3, 7)], $this->orders);
    }

    /** The walk passes a master it cannot reach, and what that master said after the cut is not here. */
    public function testABlockedMasterWithACutLinkReplacesTheLeaderOnlyOnceItIsBackAndRead(): void
    {
        $this->reachable = ['a', 'm'];
        $this->links = ['m' => null];
        Hilos::$cluster->registerLocalStart($this->start);
        Hilos::$cluster->registerLocalPlacementMode(new NodePlacementModeState(NodePlacementMode::Open, 2));
        Hilos::$cluster->noteBrowserEntrance(BrowserEntranceState::Open);
        $this->master('m', BrowserEntranceState::Open);
        Hilos::$cluster->registry()->notePlacementMode('m', NodePlacementMode::Blocked, 3, 1.0);
        $this->elect();
        $this->control->advance($this->term, 10, static fn (): bool => true);
        self::assertFalse($this->control->hasReadyWork(), 'The walk is over');
        $this->control->request('a', $this->record(...));
        self::assertSame(['a', 'refused', 'no_browser_entrance'], [$this->reports[0]->nodeId, $this->reports[0]->status, $this->reports[0]->reason]);
        self::assertSame([], $this->orders);
        self::assertSame([], $this->requests);

        $this->links = [];
        $this->control->sourceChanged('m');
        $this->control->request('a', $this->record(...));
        self::assertSame(['a', 'refused', 'no_browser_entrance'], [$this->reports[1]->nodeId, $this->reports[1]->status, $this->reports[1]->reason]);
        $this->control->advance($this->term, 10, static fn (): bool => true);
        self::assertSame(['read'], array_column($this->requests, 'action'));
        self::assertSame([], $this->orders);
        $this->respond('none', 0);
        $this->control->request('a', $this->record(...));
        self::assertCount(2, $this->reports);
        self::assertEquals([new PeerPlacementModeDTO(NodePlacementMode::Blocked, 3, 7)], $this->orders);
    }

    /** A block that followed the cut is not known here, so a master the registry holds open is no safer. */
    public function testAMasterThatIsNotBlockedReplacesTheLeaderOnlyOnAWorkingLinkWithTheKnownStart(): void
    {
        Hilos::$cluster->registerLocalStart($this->start);
        Hilos::$cluster->registerLocalPlacementMode(new NodePlacementModeState(NodePlacementMode::Open, 2));
        Hilos::$cluster->noteBrowserEntrance(BrowserEntranceState::Open);
        $this->master('m', BrowserEntranceState::Open);
        Hilos::$cluster->registry()->notePlacementMode('m', NodePlacementMode::Open, 3, 1.0);
        $this->elect();
        foreach ([null, 'second'] as $start) {
            $this->links = ['m' => $start];
            $this->control->request('a', $this->record(...));
        }
        foreach ($this->reports as $report) {
            self::assertSame(['a', 'refused', 'no_browser_entrance'], [$report->nodeId, $report->status, $report->reason]);
        }
        self::assertCount(2, $this->reports);
        self::assertSame([], $this->orders);
        self::assertSame([], $this->requests);

        $this->links = [];
        $this->control->request('a', $this->record(...));
        self::assertCount(2, $this->reports);
        self::assertEquals([new PeerPlacementModeDTO(NodePlacementMode::Blocked, 3, 7)], $this->orders);
    }

    public function testAWorkerNodeIsDrainedWithoutABrowserEntranceLeft(): void
    {
        $this->master('m', BrowserEntranceState::Closed);
        Hilos::$cluster->noteBrowserEntrance(BrowserEntranceState::Leaving);
        $this->request();
        self::assertTrue(($this->mayAdmit)());
        $this->confirmBlock();
        self::assertSame(['begin'], array_column($this->requests, 'action'));
        self::assertTrue(($this->mayAdmit)());
        $this->respond('in_progress', 1);
        self::assertSame(['in_progress', null, null], [$this->reports[0]->status, $this->reports[0]->browserEntrance, $this->reports[0]->browsers]);
    }

    public function testARepeatOfABegunDrainReadsItsRecordWithoutTheEntranceRule(): void
    {
        $registry = Hilos::$cluster->registry();
        $connections = new ClusterClientLocation('a');
        Hilos::$cluster->registerClientConnections($connections);
        $this->master('s', BrowserEntranceState::Open);
        $this->master('m', BrowserEntranceState::Open);
        $this->request();
        $this->confirmBlock();
        $this->respond('in_progress', 1);
        self::assertSame(['in_progress', 'open', 0], [$this->reports[0]->status, $this->reports[0]->browserEntrance, $this->reports[0]->browsers]);

        // The source has begun and its word about the closed entrance is still on its way.
        $registry->noteBrowserEntrance('m', BrowserEntranceState::Closed);
        $this->request();
        self::assertSame(['begin', 'read'], array_column($this->requests, 'action'));
        $connections->applySnapshot('s', ['first', 'second']);
        $registry->noteBrowserEntrance('s', BrowserEntranceState::Leaving);
        $this->respond('in_progress', 1);
        self::assertSame(['in_progress', null, 'leaving', 2], [
            $this->reports[1]->status, $this->reports[1]->reason, $this->reports[1]->browserEntrance, $this->reports[1]->browsers,
        ]);
        self::assertCount(1, $this->orders);

        $connections->applySnapshot('s', []);
        $registry->noteBrowserEntrance('s', BrowserEntranceState::Closed);
        $this->request();
        $this->respond('complete', 2);
        self::assertSame(['complete', 'closed', 0], [$this->reports[2]->status, $this->reports[2]->browserEntrance, $this->reports[2]->browsers]);
        self::assertSame(['begin', 'read', 'read'], array_column($this->requests, 'action'));
    }

    public function testAnEntranceLostAfterTheBlockKeepsTheBlockAndBeginsNothing(): void
    {
        $registry = Hilos::$cluster->registry();
        $this->master('s', BrowserEntranceState::Open);
        $this->master('m', BrowserEntranceState::Open);
        $this->request();
        $registry->noteBrowserEntrance('m', BrowserEntranceState::Leaving);
        $this->confirmBlock();
        self::assertSame([], $this->requests);

        $this->request();
        self::assertSame(['read'], array_column($this->requests, 'action'));
        $this->respond('none', 0);
        self::assertSame(['read'], array_column($this->requests, 'action'));

        $registry->noteBrowserEntrance('m', BrowserEntranceState::Open);
        $this->request();
        $this->respond('none', 0);
        self::assertSame(['read', 'read', 'begin'], array_column($this->requests, 'action'));
        self::assertTrue(($this->mayAdmit)());
        $registry->noteBrowserEntrance('m', BrowserEntranceState::Closed);
        self::assertFalse(($this->mayAdmit)(), 'The replacement closed its entrance before the begin left');
        ($this->answer)(new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
        foreach ($this->reports as $report) {
            self::assertSame(['refused', 'no_browser_entrance', 'blocked', 3, true], [
                $report->status, $report->reason, $report->mode, $report->revision, $report->confirmed,
            ]);
        }
        self::assertCount(3, $this->reports);
        self::assertCount(1, $this->orders);
    }

    public function testTheLeaderCountsItsOwnBrowsersFromWhatItAnnounced(): void
    {
        $connections = new ClusterClientLocation('a');
        Hilos::$cluster->registerClientConnections($connections);
        Hilos::$cluster->registerLocalStart('first');
        Hilos::$cluster->noteBrowserEntrance(BrowserEntranceState::Open);
        $connections->applySnapshot('s', ['remote']);
        $connections->diffLocal(['first', 'second', 'third']);
        $this->control->status('a', $this->record(...));
        self::assertSame(['none', 'open', 3], [$this->reports[0]->status, $this->reports[0]->browserEntrance, $this->reports[0]->browsers]);
    }

    /** The source knows its own entrance without a leader, and its record says so from the first word to the end of the drain. */
    public function testTheSourceNamesItsOwnBrowserEntranceInItsRecord(): void
    {
        $this->leads = false;
        $connections = new ClusterClientLocation('a');
        $connections->applySnapshot('s', ['remote']);
        Hilos::$cluster->registerClientConnections($connections);
        Hilos::$cluster->registerLocalStart('first');
        $mode = new NodePlacementModeState(NodePlacementMode::Blocked, 1);
        Hilos::$cluster->registerLocalPlacementMode($mode);
        $record = new NodeDrainState('a', []);
        $this->control = new NodeDrainControl('a', $this->modes, $this->mesh, $record);
        self::assertSame(['unknown', null, null], $this->localEntrance());

        $record->confirmLocalContext('first', $mode);
        self::assertSame(['none', null, null], $this->localEntrance());

        Hilos::$cluster->noteBrowserEntrance(BrowserEntranceState::Open);
        $connections->diffLocal(['one', 'two']);
        self::assertSame(['none', 'open', 2], $this->localEntrance());

        $version = $record->begin('a', 'first', 1, NodeDrainState::ABSENT_VERSION, false)->version;
        Hilos::$cluster->noteBrowserEntrance(BrowserEntranceState::Leaving);
        self::assertSame(['in_progress', 'leaving', 2], $this->localEntrance());

        $connections->diffLocal([]);
        Hilos::$cluster->noteBrowserEntrance(BrowserEntranceState::Closed);
        $record->finish('a', 'first', 1, $version, true, false);
        self::assertSame(['complete', 'closed', 0], $this->localEntrance());
    }

    /** @return array{string, ?string, ?int} Status, browser entrance and browsers in this node's own record */
    private function localEntrance(): array
    {
        $report = $this->control->localReport();
        return [$report->status, $report->browserEntrance, $report->browsers];
    }

    #[TestWith(['none', 0], 'cordoned by hand')]
    #[TestWith(['complete', 2], 'drained to the end')]
    public function testANodeWithNoDrainToLoseIsOpenedByOneOrder(string $drain, int $version): void
    {
        $registry = Hilos::$cluster->registry();
        $registry->recordPeer(NodeIdentity::of('s', 'Source', NodeRole::Master, ['slots=2']), 1.0, $this->start);
        $registry->noteBrowserEntrance('s', BrowserEntranceState::Closed);
        $this->block();
        $this->open();
        self::assertEquals([new PeerNodeDrainDTO(7, 'first', 3, 'read')], $this->requests);
        self::assertTrue(($this->mayAdmit)());
        self::assertSame([], $this->orders);
        $this->respond($drain, $version);
        self::assertEquals([new PeerPlacementModeDTO(NodePlacementMode::Open, 4, 7)], $this->orders);
        self::assertTrue(($this->mayAdmit)());
        self::assertSame([], $this->openings);

        // The words of the node about its mode and its entrance arrive ahead of its answer.
        $registry->noteBrowserEntrance('s', BrowserEntranceState::Open);
        $this->confirmOpen();
        $opened = new NodePlacementModeOutcome(NodePlacementModeResult::Applied, null, NodePlacementMode::Open, 4, true);
        self::assertEquals([new NodeUncordonOutcome($opened, $drain, NodeWorkReadiness::Ready, BrowserEntranceState::Open)], $this->openings);

        $registry->noteBrowserEntrance('s', BrowserEntranceState::Starting);
        $this->open();
        self::assertEquals(new NodeUncordonOutcome($opened, 'none', NodeWorkReadiness::Ready, BrowserEntranceState::Starting), $this->openings[1]);
        self::assertCount(1, $this->requests, 'An open node is not asked about a drain');
        self::assertCount(1, $this->orders, 'The repeat orders nothing');
    }

    #[TestWith(['in_progress'])]
    #[TestWith(['partial'])]
    public function testAnUnfinishedDrainIsGivenUpOnlyWithConsent(string $drain): void
    {
        $this->master('s', BrowserEntranceState::Leaving);
        $this->block();
        $moved = new NodeDrainEntry('job', null, null, NodeDrainEntry::MOVED, 't');
        $this->open();
        $this->respond($drain, 3, [$moved], 1);
        self::assertEquals([$this->refusedOpening(NodePlacementModeRefusal::DrainActive, 3, drain: $drain)], $this->openings);
        self::assertTrue($this->openings[0]->placement->refusedBeforeOrder());
        self::assertCount(1, $this->requests, 'The status stands on the first page');
        self::assertSame([], $this->orders);

        $this->open(true);
        $this->respond($drain, 3, [$moved], 1);
        self::assertCount(2, $this->requests);
        self::assertEquals([new PeerPlacementModeDTO(NodePlacementMode::Open, 4, 7)], $this->orders);
        $this->confirmOpen();
        self::assertSame(NodePlacementModeResult::Applied, $this->openings[1]->placement->result);
        self::assertSame($drain, $this->openings[1]->drain);
    }

    public function testARecordThatWasNotReadIsGivenUpOnlyWithConsent(): void
    {
        $this->block();
        $answers = [
            new PeerRequestOutcome(DeliveryOutcome::Unknown),
            new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed),
            new PeerRequestOutcome(DeliveryOutcome::Done),
            new PeerRequestOutcome(DeliveryOutcome::Done, reply: new PeerNodeDrainStatusDTO('next', 3, 0, 'none')),
        ];
        foreach ($answers as $position => $answer) {
            $this->open();
            ($this->answer)($answer);
            self::assertEquals($this->refusedOpening(NodePlacementModeRefusal::DrainUnconfirmed, 3), $this->openings[$position]);
        }
        self::assertCount(count($answers), $this->requests, 'One read per command, with no second attempt');
        self::assertSame([], $this->orders);

        $this->open(true);
        // The link that carried the read is cut, and the session of the same process goes on.
        $this->links = ['s' => null];
        ($this->answer)(new PeerRequestOutcome(DeliveryOutcome::Unknown));
        self::assertEquals([new PeerPlacementModeDTO(NodePlacementMode::Open, 4, 7)], $this->orders);
        self::assertTrue(($this->mayAdmit)());
        $this->confirmOpen();
        self::assertSame(NodePlacementModeResult::Applied, $this->openings[4]->placement->result);
        self::assertNull($this->openings[4]->drain);
    }

    #[TestWith(['forgot'], 'the node states less than it once did')]
    #[TestWith(['never changed'], 'a block at revision 0')]
    #[TestWith(['cut'], 'no live route')]
    #[TestWith(['no start'], 'a statement without a completed handshake')]
    public function testARecordThatCannotBeAddressedIsNotAskedFor(string $case): void
    {
        $registry = Hilos::$cluster->registry();
        $nodeId = $case === 'never changed' || $case === 'no start' ? 'n' : 's';
        $this->reachable = [$nodeId];
        $this->block();
        if ($case === 'forgot') {
            $registry->notePlacementMode('s', NodePlacementMode::Open, 1, 3.0);
        } elseif ($case === 'never changed') {
            $registry->recordPeer(NodeIdentity::of('n', 'New', NodeRole::Slave, []), 1.0, $this->start);
            $registry->notePlacementMode('n', NodePlacementMode::Blocked, 0, 1.0);
        } elseif ($case === 'cut') {
            $this->links = ['s' => null];
        } else {
            $registry->mergeMembership(NodeIdentity::of('n', 'New', NodeRole::Slave, []), 1.0);
            $registry->notePlacementMode('n', NodePlacementMode::Blocked, 2, 1.0);
            $this->links = ['n' => null];
        }
        $this->control->open($nodeId, false, $this->recordOpening(...));
        self::assertSame(NodePlacementModeRefusal::DrainUnconfirmed, $this->openings[0]->placement->refusal);
        self::assertSame([], $this->orders);

        $this->control->open($nodeId, true, $this->recordOpening(...));
        self::assertSame([], $this->requests);
        self::assertSame([$registry->node($nodeId)->placementRevision + 1], array_column($this->orders, 'revision'));
        self::assertTrue(($this->mayAdmit)(), 'Consent does not wait for a confirmed mode');
        ($this->answer)(new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
        self::assertSame(NodePlacementModeResult::Unknown, $this->openings[1]->placement->result, 'A lost link changes no fact');
        self::assertNull($this->openings[1]->workReadiness);
    }

    public function testAdmittingADrainAndLiftingTheBlockRefuseEachOther(): void
    {
        $this->request();
        $this->open();
        self::assertSame(NodePlacementModeResult::Applied, $this->openings[0]->placement->result, 'The node is open until the block lands');
        $this->confirmBlock();
        $this->open(true);
        self::assertEquals($this->refusedOpening(NodePlacementModeRefusal::Busy, 3), $this->openings[1]);
        self::assertSame(['begin'], array_column($this->requests, 'action'));
        $this->respond('in_progress', 1);
        self::assertSame(['in_progress'], array_column($this->reports, 'status'));

        $this->open(true);
        $this->request();
        $this->open(true);
        self::assertSame(['refused', 'busy'], [$this->reports[1]->status, $this->reports[1]->reason]);
        self::assertEquals($this->refusedOpening(NodePlacementModeRefusal::Busy, 3), $this->openings[2]);
        $this->respond('in_progress', 1);
        $this->request();
        self::assertSame('busy', $this->reports[2]->reason, 'The order is on its way');
        self::assertSame(['begin', 'read'], array_column($this->requests, 'action'));

        $this->control->open('s', true, function (NodeUncordonOutcome $outcome): void {
            self::assertSame(NodePlacementModeRefusal::Busy, $outcome->placement->refusal);
        });
        $this->confirmOpen();
        self::assertSame(NodePlacementModeResult::Applied, $this->openings[3]->placement->result);
        $this->request();
        self::assertCount(3, $this->reports, 'The next drain is admitted');
        self::assertEquals(new PeerPlacementModeDTO(NodePlacementMode::Blocked, 5, 7), $this->orders[2]);
    }

    /** Each fact is changed alone, with consent given, so only that fact can hold the order back. */
    #[TestWith(['term', 'not_leader'])]
    #[TestWith(['generation', 'not_leader'])]
    #[TestWith(['quorum', 'no_quorum'])]
    #[TestWith(['run', 'mode_unconfirmed'])]
    #[TestWith(['route', 'mode_unconfirmed'])]
    #[TestWith(['revision', 'mode_unconfirmed'])]
    public function testAFactChangedBeforeTheOrderRefusesTheCommand(string $fact, string $refusal): void
    {
        $this->block();
        $this->open(true);
        $this->change($fact);
        self::assertFalse(($this->mayAdmit)());
        $this->respond('none', 0);
        self::assertSame([], $this->orders);
        self::assertSame($refusal, $this->openings[0]->placement->refusal?->value);
        self::assertTrue($this->openings[0]->placement->refusedBeforeOrder());
        self::assertNull($this->openings[0]->drain);
    }

    #[TestWith(['term', 'not_leader'])]
    #[TestWith(['generation', 'not_leader'])]
    #[TestWith(['quorum', 'no_quorum'])]
    #[TestWith(['run', 'mode_unconfirmed'])]
    #[TestWith(['route', 'mode_unconfirmed'])]
    #[TestWith(['revision', 'mode_unconfirmed'])]
    public function testAnOrderThatNeverLeftIsRefusedForTheChangedFact(string $fact, string $refusal): void
    {
        $this->block();
        $this->open();
        $this->respond('complete', 2);
        self::assertTrue(($this->mayAdmit)());
        $this->change($fact);
        ($this->answer)(new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
        self::assertSame($refusal, $this->openings[0]->placement->refusal?->value);
        self::assertSame('complete', $this->openings[0]->drain);
        self::assertNull($this->openings[0]->workReadiness);
    }

    public function testTheReasonOfAVetoOutlivesTheFactThatCausedIt(): void
    {
        $this->block();
        $this->open();
        $this->respond('none', 0);
        $this->quorum = false;
        self::assertFalse(($this->mayAdmit)());
        $this->quorum = true;
        ($this->answer)(new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
        self::assertEquals($this->refusedOpening(NodePlacementModeRefusal::NoQuorum, 3, drain: 'none'), $this->openings[0]);
    }

    #[TestWith(['term'])]
    #[TestWith(['generation'])]
    public function testAuthorityLostAfterTheOrderLeavesItsResultUnknown(string $fact): void
    {
        $this->block();
        $this->open();
        $this->respond('none', 0);
        $this->change($fact);
        $this->confirmOpen();
        $unknown = new NodePlacementModeOutcome(NodePlacementModeResult::Unknown, null, NodePlacementMode::Open, 4, true);
        self::assertEquals([new NodeUncordonOutcome($unknown, 'none', null, null)], $this->openings);
    }

    public function testANodeThatRefusesTheOrderStaysBlockedAndALostAnswerIsUnknown(): void
    {
        $this->block();
        foreach ([DeliveryOutcome::Refused, DeliveryOutcome::Unknown] as $end) {
            $this->open();
            $this->respond('none', 0);
            ($this->answer)(new PeerRequestOutcome($end, $end === DeliveryOutcome::Refused ? DeliveryRefusalReason::NotLeader : null));
        }
        self::assertEquals($this->refusedOpening(NodePlacementModeRefusal::NodeRefused, 3, drain: 'none'), $this->openings[0]);
        self::assertSame(NodePlacementModeResult::Unknown, $this->openings[1]->placement->result);
        self::assertNull($this->openings[1]->placement->refusal);
    }

    public function testAnOldReadNeitherOpensTheNodeNorFreesTheNextCommand(): void
    {
        $this->block();
        $this->open();
        $oldReply = $this->answer;
        $this->control->retire();
        $this->open();
        $reply = $this->answer;
        $oldReply(new PeerRequestOutcome(DeliveryOutcome::Done, reply: new PeerNodeDrainStatusDTO('first', 3, 0, 'none')));
        self::assertEquals([$this->refusedOpening(NodePlacementModeRefusal::NotLeader, 3)], $this->openings);
        self::assertSame([], $this->orders);
        $this->open();
        self::assertSame(NodePlacementModeRefusal::Busy, $this->openings[1]->placement->refusal, 'The next command keeps its mark');
        $reply(new PeerRequestOutcome(DeliveryOutcome::Done, reply: new PeerNodeDrainStatusDTO('first', 3, 0, 'none')));
        $this->confirmOpen();
        self::assertCount(1, $this->orders);
        self::assertCount(3, $this->openings);
        self::assertSame(NodePlacementModeResult::Applied, $this->openings[2]->placement->result);
    }

    public function testAnEntropyRefusalEndsTheCommandOnceAndLeavesTheNodeFree(): void
    {
        $this->block();
        $this->entropyRefused = true;
        $this->assertEntropyRefusal(fn () => $this->open(true));
        self::assertSame(NodePlacementModeResult::Unknown, $this->openings[0]->placement->result);
        $this->entropyRefused = false;
        $this->respond('none', 0);
        self::assertSame([], $this->orders, 'The late end of the read orders nothing');

        $this->open();
        $this->entropyRefused = true;
        $this->assertEntropyRefusal(fn () => $this->respond('none', 0));
        self::assertSame(NodePlacementModeResult::Unknown, $this->openings[1]->placement->result);
        self::assertSame('none', $this->openings[1]->drain);
        $this->entropyRefused = false;
        ($this->answer)(new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
        self::assertCount(2, $this->openings, 'The late end of the order answers nobody twice');

        $this->open();
        $this->respond('none', 0);
        $this->confirmOpen();
        self::assertSame(NodePlacementModeResult::Applied, $this->openings[2]->placement->result);
    }

    public function testTheLeaderRefusesAnOpeningItCannotDecideWithoutAskingTheNode(): void
    {
        $this->block();
        $this->leads = false;
        $this->open(true);
        $this->leads = true;
        $this->quorum = false;
        $this->open(true);
        $this->quorum = true;
        $this->control->open('missing', true, $this->recordOpening(...));
        Hilos::$cluster->registry()->withdrawPlacementStatement('s');
        $this->open(true);
        self::assertSame(
            ['not_leader', 'no_quorum', 'unknown_node', 'mode_unconfirmed'],
            array_map(static fn (NodeUncordonOutcome $outcome): ?string => $outcome->placement->refusal?->value, $this->openings),
        );
        foreach ($this->openings as $outcome) {
            self::assertSame([null, null, null], [$outcome->drain, $outcome->workReadiness, $outcome->browserEntrance]);
        }
        self::assertSame([], $this->requests);
        self::assertSame([], $this->orders);
    }

    /**
     * @param string $id Master peer, recorded or already known
     * @param BrowserEntranceState $entrance State it names for its browser entrance
     */
    private function master(string $id, BrowserEntranceState $entrance): void
    {
        $registry = Hilos::$cluster->registry();
        $registry->recordPeer(NodeIdentity::of($id, 'Master ' . $id, NodeRole::Master, []), 1.0, $this->start);
        $registry->noteBrowserEntrance($id, $entrance);
    }

    /** Gives the control a placement and the term, as an election won by this node does, with no node read yet. */
    private function elect(): void
    {
        $this->control = new NodeDrainControl('a', $this->modes, $this->mesh, new NodeDrainState('a', []),
            new ClusterPlacement('a', $this->createStub(PlacementMesh::class), $this->createStub(PlacementExecutor::class)));
        $this->control->reconcile($this->term);
    }

    private function recordPeer(): void
    {
        Hilos::$cluster->registry()->recordPeer(NodeIdentity::of('s', 'Source', NodeRole::Slave, []), 1.0, $this->start);
    }

    private function request(): void
    {
        $this->control->request('s', $this->record(...));
    }

    private function record(NodeDrainReport $report): void
    {
        $this->reports[] = $report;
    }

    private function open(bool $cancelDrain = false): void
    {
        $this->control->open('s', $cancelDrain, $this->recordOpening(...));
    }

    private function recordOpening(NodeUncordonOutcome $outcome): void
    {
        $this->openings[] = $outcome;
    }

    /** @return NodeUncordonOutcome Refusal of a command for a node that confirms its block */
    private function refusedOpening(NodePlacementModeRefusal $refusal, int $revision, ?string $drain = null): NodeUncordonOutcome
    {
        $placement = new NodePlacementModeOutcome(NodePlacementModeResult::Refused, $refusal, NodePlacementMode::Blocked, $revision, true);
        return new NodeUncordonOutcome($placement, $drain, null, null);
    }

    /** @param string $fact Fact an opening was accepted with, changed here and no other with it */
    private function change(string $fact): void
    {
        match ($fact) {
            'term' => $this->term++,
            'generation' => $this->control->retire(),
            'quorum' => $this->quorum = false,
            'run' => Hilos::$cluster->registry()->recordPeer(NodeIdentity::of('s', 'Source', NodeRole::Slave, []), 3.0, 'next'),
            'route' => $this->links = ['s' => 'next'],
            'revision' => Hilos::$cluster->registry()->notePlacementMode('s', NodePlacementMode::Blocked, 4, 3.0),
        };
    }

    private function confirmOpen(): void
    {
        Hilos::$cluster->registry()->notePlacementMode('s', NodePlacementMode::Open, 4, 3.0);
        ($this->answer)(new PeerRequestOutcome(DeliveryOutcome::Done, reply: new PeerPlacementModeStatusDTO(NodePlacementMode::Open, 4)));
    }

    private function requireEntropy(): void
    {
        if ($this->entropyRefused) {
            throw new RandomException('No entropy');
        }
    }

    /** @param Closure(): void $command Step that meets the refusal */
    private function assertEntropyRefusal(Closure $command): void
    {
        try {
            $command();
        } catch (RandomException) {
            return;
        }
        self::fail('The entropy refusal was swallowed');
    }

    private function block(): void
    {
        Hilos::$cluster->registry()->notePlacementMode('s', NodePlacementMode::Blocked, 3, 2.0);
    }

    private function confirmBlock(bool $announce = true): void
    {
        if ($announce) {
            $this->block();
        }
        ($this->answer)(new PeerRequestOutcome(DeliveryOutcome::Done, reply: new PeerPlacementModeStatusDTO(NodePlacementMode::Blocked, 3)));
    }

    /** @param list<NodeDrainEntry> $entries Read page */
    private function respond(string $status, int $version, array $entries = [], ?int $next = null): void
    {
        $answer = new PeerNodeDrainStatusDTO('first', 3, $version, $status, $entries, $next);
        ($this->answer)(new PeerRequestOutcome(DeliveryOutcome::Done, reply: $answer));
    }
}
