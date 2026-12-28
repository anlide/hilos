<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Placement;

use Closure;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Leadership;
use Hilos\Cluster\LeadershipTerm;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerNodeDrainDTO;
use Hilos\Cluster\Peer\DTO\PeerNodeDrainStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementModeDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementModeStatusDTO;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Placement\NodeDrainControl;
use Hilos\Cluster\Placement\NodeDrainEntry;
use Hilos\Cluster\Placement\NodeDrainMesh;
use Hilos\Cluster\Placement\NodeDrainReport;
use Hilos\Cluster\Placement\NodeDrainState;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeControl;
use Hilos\Cluster\Placement\NodePlacementModeMesh;
use Hilos\Constants\EnvConstants;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use PHPUnit\Framework\TestCase;

/** Hold each answer separately while changing only the fact under test. */
final class NodeDrainControlTest extends TestCase
{
    private ?ClusterContext $previousCluster;
    private ?EnvAccessor $previousEnv;
    private NodeDrainControl $control;
    private NodePlacementModeControl $modes;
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
        $mesh->method('drainStart')->willReturnCallback(fn (): string => $this->start);
        $mesh->method('orderPlacementMode')->willReturnCallback(
            function (string $nodeId, PeerPlacementModeDTO $order, Closure $answer, Closure $mayAdmit): void {
                self::assertSame('s', $nodeId);
                $this->orders[] = $order;
                $this->answer = $answer;
                $this->mayAdmit = $mayAdmit;
            },
        );
        $mesh->method('requestDrain')->willReturnCallback(
            function (string $nodeId, PeerNodeDrainDTO $request, Closure $answer, Closure $mayAdmit): void {
                self::assertSame('s', $nodeId);
                $this->requests[] = $request;
                $this->answer = $answer;
                $this->mayAdmit = $mayAdmit;
            },
        );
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
