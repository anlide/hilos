<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Placement;

use Closure;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\ClusterRegistry;
use Hilos\Cluster\Leadership;
use Hilos\Cluster\LeadershipTerm;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerPlacementModeDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementModeStatusDTO;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeControl;
use Hilos\Cluster\Placement\NodePlacementModeMesh;
use Hilos\Cluster\Placement\NodePlacementModeOutcome;
use Hilos\Cluster\Placement\NodePlacementModeRefusal;
use Hilos\Cluster\Placement\NodePlacementModeResult;
use Hilos\Cluster\Placement\NodePlacementModeState;
use Hilos\Constants\EnvConstants;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * The checks the leader 'a' makes before it orders node 'b' into a placement mode, and what it tells the caller.
 *
 * The transport is a fake here: an order is kept as it was handed over, and the test answers it.
 */
final class NodePlacementModeControlTest extends TestCase
{
    /** Revision node 'b' states before the command */
    private const int REVISION = 3;

    /** Term node 'a' leads */
    private const int TERM = 7;

    /** Revision at which the leader remembers a node that lost its file */
    private const int REMEMBERED = self::REVISION + 1;

    /** @var array<string, string|false> Process values displaced by this test */
    private array $previousSettings = [];

    private ?EnvAccessor $previousEnv = null;

    private ?ClusterContext $previousCluster = null;

    private ControlTestLeadership $leadership;

    private ControlTestMesh $mesh;

    private NodePlacementModeControl $control;

    private string $log = '';

    /** @var list<NodePlacementModeOutcome> Every answer the caller was told, in order */
    private array $told = [];

    protected function setUp(): void
    {
        $this->previousEnv = isset(Hilos::$env) ? Hilos::$env : null;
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
            $this->previousSettings[$key] = getenv($key);
            putenv($key . '=' . $value);
        }
        Hilos::$cluster = new ClusterContext();
        $this->leadership = new ControlTestLeadership(self::TERM);
        Hilos::$cluster->registerLeadership($this->leadership);
        $this->registry()->recordPeer(NodeIdentity::of('b', 'Node b', NodeRole::Slave, []), 1.0);
        $this->registry()->notePlacementMode('b', NodePlacementMode::Open, self::REVISION, 1.0);
        $this->mesh = new ControlTestMesh();
        $this->mesh->sessions['b'] = new stdClass();
        $this->control = new NodePlacementModeControl('a', $this->mesh);
        $this->log = (string)tempnam(sys_get_temp_dir(), 'hilos-placement-mode-control');
        Logger::setLogFile($this->log);
    }

    protected function tearDown(): void
    {
        Logger::resetLogFile();
        unlink($this->log);
        Hilos::$cluster = $this->previousCluster;
        Hilos::$env = $this->previousEnv;
        foreach ($this->previousSettings as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
    }

    public function testAFollowerRefusesAndOrdersNothing(): void
    {
        $this->leadership->leads = false;

        $this->change('b', NodePlacementMode::Blocked);

        $this->assertRefused(NodePlacementModeRefusal::NotLeader);
        self::assertSame([], $this->mesh->orders);
        self::assertSame(NodePlacementMode::Open, $this->told[0]->mode, 'The caller still learns what this node knows of the target');
        self::assertSame(self::REVISION, $this->told[0]->revision);
        self::assertStringContainsString(
            "WARNING: Placement mode: the change of node 'b' to blocked is refused: not_leader",
            $this->writtenLog(),
        );
    }

    public function testALeaderWithoutAQuorumRefuses(): void
    {
        $this->leadership->quorum = false;

        $this->change('b', NodePlacementMode::Blocked);

        $this->assertRefused(NodePlacementModeRefusal::NoQuorum);
        self::assertSame([], $this->mesh->orders);
    }

    public function testANodeTheRegistryHasNoRecordOfIsRefused(): void
    {
        $this->change('nobody', NodePlacementMode::Blocked);

        $this->assertRefused(NodePlacementModeRefusal::UnknownNode);
        self::assertSame([], $this->mesh->orders);
        self::assertNull($this->told[0]->mode);
        self::assertNull($this->told[0]->revision);
        self::assertFalse($this->told[0]->confirmed);
    }

    public function testANodeThatStatesNoModeOnItsSessionIsRefused(): void
    {
        $this->registry()->withdrawPlacementStatement('b');

        $this->change('b', NodePlacementMode::Blocked);

        $this->assertRefused(NodePlacementModeRefusal::ModeUnconfirmed);
        self::assertSame([], $this->mesh->orders);
        self::assertFalse($this->told[0]->confirmed);
    }

    public function testASecondCommandWhileAnOrderTravelsIsBusyAndTheFirstStillEnds(): void
    {
        $this->change('b', NodePlacementMode::Blocked);
        self::assertSame([], $this->told, 'An order to another node is answered on a later turn');

        $this->change('b', NodePlacementMode::Blocked);

        $this->assertRefused(NodePlacementModeRefusal::Busy);
        self::assertCount(1, $this->mesh->orders);

        $this->mesh->answer(0, self::answered(NodePlacementMode::Blocked, self::REVISION + 1));

        self::assertSame(NodePlacementModeResult::Applied, $this->told[1]->result);
    }

    public function testAModeTheNodeAlreadyConfirmsIsAppliedWithNoOrderAndNoLine(): void
    {
        $this->change('b', NodePlacementMode::Open);

        self::assertSame([], $this->mesh->orders);
        self::assertEquals(
            [new NodePlacementModeOutcome(NodePlacementModeResult::Applied, null, NodePlacementMode::Open, self::REVISION, true)],
            $this->told,
        );
        self::assertSame('', $this->writtenLog());
    }

    public function testTheOrderCarriesTheNextRevisionAndTheLeadersTermAndItsAnswerIsRead(): void
    {
        $this->change('b', NodePlacementMode::Blocked);

        self::assertEquals(['b' => new PeerPlacementModeDTO(NodePlacementMode::Blocked, self::REVISION + 1, self::TERM)], $this->mesh->sentTo());
        // The node announces its mode ahead of its answer, so the registry knows it by the time the answer is read.
        $this->registry()->notePlacementMode('b', NodePlacementMode::Blocked, self::REVISION + 1, 2.0);
        $this->mesh->answer(0, self::answered(NodePlacementMode::Blocked, self::REVISION + 1));

        self::assertEquals(
            [new NodePlacementModeOutcome(NodePlacementModeResult::Applied, null, NodePlacementMode::Blocked, self::REVISION + 1, true)],
            $this->told,
        );
        self::assertStringContainsString(
            "Z] Placement mode: node 'b' took the order of blocked, revision 4, term 7",
            $this->writtenLog(),
        );
    }

    /** The node came up without its file: it states revision 0, and the leader remembers the block at revision 3. */
    public function testANodeThatStatesALowerRevisionThanItOnceDidIsOrderedPastTheRememberedOne(): void
    {
        $this->registry()->notePlacementMode('b', NodePlacementMode::Blocked, self::REVISION, 1.0);
        $this->registry()->notePlacementMode('b', NodePlacementMode::Open, 0, 2.0);
        self::assertFalse($this->registry()->node('b')?->placementConfirmed());

        $this->change('b', NodePlacementMode::Blocked);

        self::assertEquals(['b' => new PeerPlacementModeDTO(NodePlacementMode::Blocked, self::REVISION + 1, self::TERM)], $this->mesh->sentTo());
    }

    /** The picture of the node went stale while the order travelled: its word is applied and nobody may rely on it yet. */
    public function testAnAppliedOrderOfANodeWhoseStatementWentAwayIsNotConfirmed(): void
    {
        $this->change('b', NodePlacementMode::Blocked);
        $this->registry()->withdrawPlacementStatement('b');

        $this->mesh->answer(0, self::answered(NodePlacementMode::Blocked, self::REVISION + 1));

        self::assertEquals(
            [new NodePlacementModeOutcome(NodePlacementModeResult::Applied, null, NodePlacementMode::Open, self::REVISION, false)],
            $this->told,
        );
    }

    /**
     * @param DeliveryOutcome $delivery How the request ended
     * @param ?DeliveryRefusalReason $reason Reason of the node, when it refused
     * @param ?NodePlacementMode $mode Mode the node answered with, null for no state in the answer
     * @param NodePlacementModeResult $result What the caller is told
     * @param string $line What the leader writes
     */
    #[TestWith(
        [DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed, null, NodePlacementModeResult::Refused,
            "WARNING: Placement mode: node 'b' refused the order of blocked, revision 4, term 7: handler_failed"],
        'the node could not write the mode down',
    )]
    #[TestWith(
        [DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader, null, NodePlacementModeResult::Refused,
            "WARNING: Placement mode: node 'b' refused the order of blocked, revision 4, term 7: not_leader"],
        'the node follows another leader',
    )]
    #[TestWith(
        [DeliveryOutcome::Done, null, NodePlacementMode::Open, NodePlacementModeResult::Refused,
            "WARNING: Placement mode: node 'b' refused the order of blocked, revision 4, term 7: it is open, revision 9"],
        'the node is past the ordered revision',
    )]
    #[TestWith(
        [DeliveryOutcome::Done, null, null, NodePlacementModeResult::Unknown,
            "WARNING: Placement mode: the order of blocked, revision 4, term 7 to node 'b' ended without placement status, its result is unknown"],
        'the answer names no state',
    )]
    #[TestWith(
        [DeliveryOutcome::Unknown, null, null, NodePlacementModeResult::Unknown,
            "WARNING: Placement mode: the order of blocked, revision 4, term 7 to node 'b' ended unknown, its result is unknown"],
        'the answer was lost',
    )]
    #[TestWith(
        [DeliveryOutcome::NotDelivered, null, null, NodePlacementModeResult::Unknown,
            "WARNING: Placement mode: the order of blocked, revision 4, term 7 to node 'b' ended not_delivered, its result is unknown"],
        'the order never left',
    )]
    #[TestWith(
        [DeliveryOutcome::Expired, null, null, NodePlacementModeResult::Unknown,
            "WARNING: Placement mode: the order of blocked, revision 4, term 7 to node 'b' ended expired, its result is unknown"],
        'the order ran out of time',
    )]
    public function testAnOrderThatDidNotBringTheNodeIntoTheModeIsToldAsItEnded(
        DeliveryOutcome $delivery, ?DeliveryRefusalReason $reason, ?NodePlacementMode $mode, NodePlacementModeResult $result, string $line,
    ): void {
        $this->change('b', NodePlacementMode::Blocked);

        $this->mesh->answer(0, new PeerRequestOutcome($delivery, $reason, $mode === null ? null : new PeerPlacementModeStatusDTO($mode, 9)));

        $refusal = $result === NodePlacementModeResult::Refused ? NodePlacementModeRefusal::NodeRefused : null;
        $orderNotHandled = in_array($delivery, [DeliveryOutcome::NotDelivered, DeliveryOutcome::Expired], true);
        self::assertEquals(
            [new NodePlacementModeOutcome($result, $refusal, NodePlacementMode::Open, self::REVISION, true, $orderNotHandled)],
            $this->told,
        );
        self::assertStringContainsString($line, $this->writtenLog());
    }

    /** The mesh asks as the order takes its place in the session, where the leader of another term has no say. */
    public function testAnOrderMayLeaveOnlyWhileItsLeaderStillLeadsTheSameTerm(): void
    {
        $this->change('b', NodePlacementMode::Blocked);
        $mayAdmit = $this->mesh->orders[0][3];
        self::assertTrue($mayAdmit());

        $this->leadership->term = self::TERM + 1;
        self::assertFalse($mayAdmit(), 'The same node leads a later term');

        $this->leadership->term = self::TERM;
        $this->leadership->leads = false;
        self::assertFalse($mayAdmit(), 'The node stepped down');
    }

    /** A reload can leave the node with a cluster setting it cannot read: nobody can say then that it still leads. */
    public function testAnOrderStaysWhenTheAuthorityOfItsLeaderCannotBeRead(): void
    {
        $this->change('b', NodePlacementMode::Blocked);
        $mayAdmit = $this->mesh->orders[0][3];
        Hilos::$cluster = new ClusterContext();
        putenv(EnvConstants::CLUSTER_ENABLED->name . '=unreadable');

        self::assertFalse($mayAdmit());
        self::assertStringContainsString('WARNING: Placement mode: cannot read the authority of an order: ', $this->writtenLog());
    }

    public function testAnOrderOutlivesTheLeadershipAndIsToldOnce(): void
    {
        $this->change('b', NodePlacementMode::Blocked);
        $this->leadership->leads = false;

        $this->mesh->answer(0, self::answered(NodePlacementMode::Blocked, self::REVISION + 1));
        $this->mesh->answer(0, self::answered(NodePlacementMode::Blocked, self::REVISION + 1));

        self::assertCount(1, $this->told);
        self::assertSame(NodePlacementModeResult::Applied, $this->told[0]->result);

        $this->leadership->leads = true;
        $this->change('b', NodePlacementMode::Blocked);
        self::assertCount(2, $this->mesh->orders, 'The mark of the ended order is gone');
    }

    public function testTheCallerMaySendTheNextCommandFromInsideTheAnswer(): void
    {
        $inner = [];
        $this->control->change('b', NodePlacementMode::Blocked, function (NodePlacementModeOutcome $outcome) use (&$inner): void {
            $this->told[] = $outcome;
            $this->control->change('b', NodePlacementMode::Blocked, static function (NodePlacementModeOutcome $outcome) use (&$inner): void {
                $inner[] = $outcome;
            });
        });

        $this->mesh->answer(0, new PeerRequestOutcome(DeliveryOutcome::Unknown));

        self::assertSame([], $inner, 'The next command is not busy: it left as an order of its own');
        self::assertCount(2, $this->mesh->orders);
    }

    public function testTheLeaderChangesItsOwnNodeWithNoFrameAndAnswersAtOnce(): void
    {
        $this->mesh->local = static function (PeerPlacementModeDTO $order): PeerRequestOutcome {
            Hilos::$cluster->registerLocalPlacementMode(new NodePlacementModeState($order->mode, $order->revision));
            return self::answered($order->mode, $order->revision);
        };

        $this->change('a', NodePlacementMode::Blocked);

        self::assertSame([], $this->mesh->orders);
        self::assertEquals([new PeerPlacementModeDTO(NodePlacementMode::Blocked, 1, self::TERM)], $this->mesh->applied);
        self::assertEquals(
            [new NodePlacementModeOutcome(NodePlacementModeResult::Applied, null, NodePlacementMode::Blocked, 1, true)],
            $this->told,
        );
    }

    /** A leader that prepares to stop refuses the order for itself as any node would. */
    public function testTheLeadersOwnNodeMayRefuse(): void
    {
        $this->mesh->local = static fn (): PeerRequestOutcome => new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader);

        $this->change('a', NodePlacementMode::Blocked);

        self::assertEquals(
            [new NodePlacementModeOutcome(
                NodePlacementModeResult::Refused, NodePlacementModeRefusal::NodeRefused, NodePlacementMode::Open, 0, true,
            )],
            $this->told,
        );
        $this->change('a', NodePlacementMode::Blocked);
        self::assertCount(2, $this->mesh->applied, 'A refused change of the own node leaves no order behind');
    }

    public function testALostBlockIsOrderedBackOnceForASessionOfTheNode(): void
    {
        $this->forget(NodePlacementMode::Blocked);

        $this->control->restoreLostModes();
        $this->control->restoreLostModes();

        self::assertCount(1, $this->mesh->orders);
        self::assertEquals(['b' => new PeerPlacementModeDTO(NodePlacementMode::Blocked, self::REMEMBERED, self::TERM)], $this->mesh->sentTo());
        self::assertStringContainsString(
            "WARNING: Placement mode: node 'b' states open, revision 0, and this leader remembers blocked, revision 4: "
            . "ordering it back to blocked, revision 4\n",
            $this->writtenLog(),
        );

        $this->mesh->answer(0, new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader));
        $this->restate();
        $this->control->restoreLostModes();

        self::assertStringContainsString("refused the order of blocked, revision 4, term 7: not_leader", $this->writtenLog());
        self::assertCount(1, $this->mesh->orders, 'The one restoring of the session is spent, whatever the node answered');
        self::assertFalse($this->registry()->node('b')?->placementConfirmed());

        $this->mesh->sessions['b'] = new stdClass();
        $this->restate();
        $this->control->restoreLostModes();

        self::assertCount(2, $this->mesh->orders, 'A new session of the node is restored anew');
        self::assertSame(2, substr_count($this->writtenLog(), 'ordering it back'));
    }

    public function testARestoringWaitsForAQuorumAndForTheOrderOnItsWayAndAnOrderThatNeverLeftSpendsNothing(): void
    {
        $this->forget(NodePlacementMode::Blocked);
        $this->leadership->quorum = false;
        $this->control->restoreLostModes();
        self::assertSame([], $this->mesh->orders, 'A leader without a quorum restores nothing');

        $this->leadership->quorum = true;
        $this->change('b', NodePlacementMode::Blocked);
        $this->control->restoreLostModes();
        self::assertCount(1, $this->mesh->orders, 'The command is on its way: the restoring waits');

        $this->mesh->answer(0, new PeerRequestOutcome(DeliveryOutcome::Unknown));
        $this->control->restoreLostModes();
        self::assertEquals(new PeerPlacementModeDTO(NodePlacementMode::Blocked, self::REMEMBERED, self::TERM), $this->mesh->orders[1][1]);

        $this->change('b', NodePlacementMode::Open);
        $this->assertRefused(NodePlacementModeRefusal::Busy);

        $this->mesh->answer(1, new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
        $this->restate();
        $this->control->restoreLostModes();
        self::assertCount(3, $this->mesh->orders, 'The order never left: the restoring of the session is still owed');
    }

    /** By then the node may state the remembered mode itself, or a block that an open mode must not lift. */
    public function testARestoringMayLeaveOnlyWhileItsLeaderLeadsTheTermAndTheNodeStillStatesLess(): void
    {
        $this->forget(NodePlacementMode::Open);
        $this->control->restoreLostModes();
        $mayAdmit = $this->mesh->orders[0][3];
        self::assertTrue($mayAdmit());

        $this->leadership->term = self::TERM + 1;
        self::assertFalse($mayAdmit(), 'The same node leads a later term');

        $this->leadership->term = self::TERM;
        $this->registry()->notePlacementMode('b', NodePlacementMode::Blocked, 1, 4.0);
        self::assertFalse($mayAdmit(), 'The node states a block now');

        $this->registry()->notePlacementMode('b', NodePlacementMode::Open, self::REMEMBERED, 5.0);
        self::assertFalse($mayAdmit(), 'The node states the remembered mode itself');
    }

    /** Owner decision of 2026-12-24: only a command opens a node that says it is blocked. */
    public function testALeaderNeverOpensByItselfANodeThatStatesItIsBlocked(): void
    {
        $this->registry()->notePlacementMode('b', NodePlacementMode::Blocked, 1, 2.0);

        $this->control->restoreLostModes();
        $this->restate();
        $this->control->restoreLostModes();

        self::assertSame([], $this->mesh->orders);
        self::assertSame(1, substr_count(
            $this->writtenLog(),
            "WARNING: Placement mode: node 'b' states blocked, revision 1, and this leader remembers open, revision 3: "
            . "a node that states blocked is not opened, it stays unconfirmed until a command changes its mode\n",
        ), 'One line for a session of the node, however often its record changes');
        self::assertFalse($this->registry()->node('b')?->placementConfirmed());

        $this->change('b', NodePlacementMode::Open);

        self::assertEquals(['b' => new PeerPlacementModeDTO(NodePlacementMode::Open, self::REMEMBERED, self::TERM)], $this->mesh->sentTo());
    }

    /** The statement may be behind the node, so an open mode comes back by the revision after the stated one first. */
    public function testALostOpenModeIsOrderedBackInTwoOrders(): void
    {
        $this->forget(NodePlacementMode::Open);

        $this->control->restoreLostModes();

        self::assertEquals([['b', new PeerPlacementModeDTO(NodePlacementMode::Open, 1, self::TERM)]], $this->sent());
        self::assertStringContainsString(
            "this leader remembers open, revision 4: ordering it back to open, revision 1 and then revision 4\n",
            $this->writtenLog(),
        );

        $this->registry()->notePlacementMode('b', NodePlacementMode::Open, 1, 4.0);
        $this->mesh->answer(0, self::answered(NodePlacementMode::Open, 1));

        self::assertEquals(new PeerPlacementModeDTO(NodePlacementMode::Open, self::REMEMBERED, self::TERM), $this->mesh->orders[1][1]);
        $this->change('b', NodePlacementMode::Blocked);
        $this->assertRefused(NodePlacementModeRefusal::Busy);

        $this->registry()->notePlacementMode('b', NodePlacementMode::Open, self::REMEMBERED, 5.0);
        $this->mesh->answer(1, self::answered(NodePlacementMode::Open, self::REMEMBERED));
        $this->control->restoreLostModes();

        self::assertCount(2, $this->mesh->orders);
        self::assertTrue($this->registry()->node('b')?->placementConfirmed());
        self::assertSame(1, substr_count($this->writtenLog(), 'ordering it back'));
    }

    /** An earlier leader blocked the node, and its word had not reached this one when it decided to open. */
    public function testANodeBlockedBehindItsStatementAnswersTheFirstOrderWithItsBlockAndGetsNoSecond(): void
    {
        $this->forget(NodePlacementMode::Open);
        $this->control->restoreLostModes();

        $this->mesh->answer(0, self::answered(NodePlacementMode::Blocked, 1));
        $this->registry()->notePlacementMode('b', NodePlacementMode::Blocked, 1, 4.0);
        $this->control->restoreLostModes();

        self::assertCount(1, $this->mesh->orders);
        self::assertStringContainsString(
            "WARNING: Placement mode: node 'b' refused the order of open, revision 1, term 7: it is blocked, revision 1\n",
            $this->writtenLog(),
        );
        self::assertFalse($this->registry()->node('b')?->placementConfirmed());
    }

    public function testAnOpenModeOneRevisionAheadOfTheStatementComesBackInOneOrder(): void
    {
        $this->registry()->notePlacementMode('b', NodePlacementMode::Open, self::REVISION - 1, 2.0);

        $this->control->restoreLostModes();

        self::assertEquals([['b', new PeerPlacementModeDTO(NodePlacementMode::Open, self::REVISION, self::TERM)]], $this->sent());
        self::assertStringContainsString("ordering it back to open, revision 3\n", $this->writtenLog());
    }

    /** A master follows a leader, and takes its orders, only once it heard a heartbeat of it. */
    public function testAMasterIsOrderedBackOnlyAfterAHeartbeatThatFollowedItsStatement(): void
    {
        $this->forgetMaster();

        $this->control->restoreLostModes();
        $this->control->restoreLostModes();
        self::assertSame([], $this->mesh->orders, 'The heartbeats before the statement told this master nothing on its session');

        ++$this->mesh->heartbeats;
        $this->control->restoreLostModes();

        self::assertEquals(['m' => new PeerPlacementModeDTO(NodePlacementMode::Blocked, self::REMEMBERED, self::TERM)], $this->mesh->sentTo());
    }

    /** Any change of the registry has it looked through again, and that begins no new wait for a node noticed before. */
    public function testAMasterThatWaitsForAHeartbeatIsNotNoticedAnew(): void
    {
        $this->forgetMaster();
        $this->control->restoreLostModes();
        self::assertSame([], $this->mesh->orders);

        ++$this->mesh->heartbeats;
        $this->registry()->recordPeer(NodeIdentity::of('c', 'Node c', NodeRole::Slave, []), 4.0);
        $this->control->restoreLostModes();

        self::assertEquals(['m' => new PeerPlacementModeDTO(NodePlacementMode::Blocked, self::REMEMBERED, self::TERM)], $this->mesh->sentTo());
    }

    /** The last heartbeat of the former term followed the statement of the master and said nothing of the new term. */
    public function testAMasterNoticedInAFormerTermWaitsForAHeartbeatOfTheNewOne(): void
    {
        $this->forgetMaster();
        $this->control->restoreLostModes();

        ++$this->mesh->heartbeats;
        $this->leadership->term = self::TERM + 1;
        $this->control->restoreLostModes();
        self::assertSame([], $this->mesh->orders);

        ++$this->mesh->heartbeats;
        $this->control->restoreLostModes();

        self::assertEquals(
            ['m' => new PeerPlacementModeDTO(NodePlacementMode::Blocked, self::REMEMBERED, self::TERM + 1)], $this->mesh->sentTo(),
        );
    }

    /** The node stated less to a follower, which orders nothing; the term it wins looks through the registry again. */
    public function testALeaderOfANewTermRestoresANodeThatStatedLessWhileItFollowed(): void
    {
        $this->leadership->leads = false;
        $this->forget(NodePlacementMode::Blocked);
        $this->control->restoreLostModes();
        self::assertSame([], $this->mesh->orders);

        $this->leadership->leads = true;
        $this->leadership->term = self::TERM + 1;
        $this->control->restoreLostModes();

        self::assertEquals(
            ['b' => new PeerPlacementModeDTO(NodePlacementMode::Blocked, self::REMEMBERED, self::TERM + 1)], $this->mesh->sentTo(),
        );
    }

    /**
     * Node 'b' comes up without its file: the leader remembers it in a mode at a later revision, and it states open, 0.
     *
     * @param NodePlacementMode $remembered Mode the leader remembers
     */
    private function forget(NodePlacementMode $remembered): void
    {
        $this->registry()->notePlacementMode('b', $remembered, self::REMEMBERED, 2.0);
        $this->registry()->notePlacementMode('b', NodePlacementMode::Open, 0, 3.0);
    }

    /** Master 'm' comes up without its file: the leader remembers it blocked, and it states open, 0, after some heartbeats. */
    private function forgetMaster(): void
    {
        $this->registry()->recordPeer(NodeIdentity::of('m', 'Node m', NodeRole::Master, []), 1.0);
        $this->registry()->notePlacementMode('m', NodePlacementMode::Blocked, self::REMEMBERED, 2.0);
        $this->registry()->notePlacementMode('m', NodePlacementMode::Open, 0, 3.0);
        $this->mesh->sessions['m'] = new stdClass();
        $this->mesh->heartbeats = self::TERM;
    }

    /** The record of node 'b' changes and comes back to the same statement, as after a gap in its picture. */
    private function restate(): void
    {
        $stated = $this->registry()->node('b')?->placementStatement();
        self::assertNotNull($stated);
        $this->registry()->withdrawPlacementStatement('b');
        $this->registry()->notePlacementMode('b', $stated->mode, $stated->revision, 4.0);
    }

    /** @return list<array{string, PeerPlacementModeDTO}> Every order sent so far with the node it went to */
    private function sent(): array
    {
        return array_map(static fn (array $order): array => [$order[0], $order[1]], $this->mesh->orders);
    }

    /**
     * @param string $nodeId Node to change
     * @param NodePlacementMode $mode Mode to bring it into
     */
    private function change(string $nodeId, NodePlacementMode $mode): void
    {
        $this->control->change($nodeId, $mode, function (NodePlacementModeOutcome $outcome): void {
            $this->told[] = $outcome;
        });
    }

    /** @param NodePlacementModeRefusal $refusal The last refusal the caller was told, with nothing applied to the own node */
    private function assertRefused(NodePlacementModeRefusal $refusal): void
    {
        $last = $this->told[array_key_last($this->told)] ?? null;
        self::assertSame(NodePlacementModeResult::Refused, $last?->result);
        self::assertSame($refusal, $last->refusal);
        self::assertSame([], $this->mesh->applied);
        self::assertStringContainsString("is refused: {$refusal->value}", $this->writtenLog());
    }

    /**
     * @param NodePlacementMode $mode Mode the node answers with
     * @param int $revision Revision the node answers with
     * @return PeerRequestOutcome Answer of a node that carried an order out
     */
    private static function answered(NodePlacementMode $mode, int $revision): PeerRequestOutcome
    {
        return new PeerRequestOutcome(DeliveryOutcome::Done, reply: new PeerPlacementModeStatusDTO($mode, $revision));
    }

    /** @return ClusterRegistry Registry of the leader */
    private function registry(): ClusterRegistry
    {
        return Hilos::$cluster->registry();
    }

    /** @return string Everything the leader wrote to its log so far */
    private function writtenLog(): string
    {
        return (string)file_get_contents($this->log);
    }
}

/** Leadership the test sets by hand. */
final class ControlTestLeadership implements Leadership, LeadershipTerm
{
    public bool $leads = true;

    public bool $quorum = true;

    /** @param int $term Term this node leads */
    public function __construct(public int $term)
    {
    }

    public function amLeader(): bool
    {
        return $this->leads;
    }

    public function leaderId(): ?string
    {
        return $this->leads ? 'a' : null;
    }

    public function leaderWebSocketOpen(): bool
    {
        return false;
    }

    public function hasQuorum(): bool
    {
        return $this->quorum;
    }

    public function term(): int
    {
        return $this->term;
    }
}

/** Transport that keeps every order as it was handed over and lets the test answer it. */
final class ControlTestMesh implements NodePlacementModeMesh
{
    /** @var list<array{string, PeerPlacementModeDTO, Closure(PeerRequestOutcome): void, Closure(): bool}> Orders in the order they were sent */
    public array $orders = [];

    /** @var list<PeerPlacementModeDTO> Orders carried out on the local node */
    public array $applied = [];

    /** @var ?Closure(PeerPlacementModeDTO): PeerRequestOutcome What the local node answers */
    public ?Closure $local = null;

    /** @var array<string, object> Session held with each node, keyed by node id */
    public array $sessions = [];

    /** Heartbeats the leader has sent so far */
    public int $heartbeats = 0;

    public function orderPlacementMode(string $nodeId, PeerPlacementModeDTO $order, Closure $onOutcome, Closure $mayAdmit): void
    {
        $this->orders[] = [$nodeId, $order, $onOutcome, $mayAdmit];
    }

    public function applyPlacementModeOrder(PeerPlacementModeDTO $order, Closure $onOutcome): void
    {
        $this->applied[] = $order;
        $onOutcome(($this->local)($order));
    }

    public function placementModeSession(string $nodeId): ?object
    {
        return $this->sessions[$nodeId] ?? null;
    }

    public function leaderHeartbeatsSent(): int
    {
        return $this->heartbeats;
    }

    /**
     * @param int $number Position of the order among the sent ones
     * @param PeerRequestOutcome $outcome What the transport tells its sender
     */
    public function answer(int $number, PeerRequestOutcome $outcome): void
    {
        $this->orders[$number][2]($outcome);
    }

    /** @return array<string, PeerPlacementModeDTO> Last order sent to each node */
    public function sentTo(): array
    {
        $sent = [];
        foreach ($this->orders as [$nodeId, $order]) {
            $sent[$nodeId] = $order;
        }

        return $sent;
    }
}
