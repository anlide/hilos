<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\ClusterNode;
use Hilos\Cluster\Consensus\ClusterConsensusConfig;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\BrowserEntranceState;
use Hilos\Cluster\Exception\ClusterException;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\NullLeadershipObserver;
use Hilos\Cluster\Peer\DTO\PeerPlacementModeDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementModeStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerPongDTO;
use Hilos\Cluster\Peer\PeerSendAdmission;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Peer\Topic\MembershipLeadership;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeControl;
use Hilos\Cluster\Placement\NodePlacementModeOutcome;
use Hilos\Cluster\Placement\NodePlacementModeRefusal;
use Hilos\Cluster\Placement\NodePlacementModeResult;
use Hilos\Cluster\Placement\NodePlacementModeState;
use Hilos\Cluster\Placement\NodePlacementModeStore;
use Hilos\Cluster\Placement\NodePlacementReading;
use Hilos\Hilos;
use Hilos\ProtectedMode\ProtectedModeCoordinator;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Tests\Unit\Cluster\Placement\NativePlacementExecutor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\RandomException;

/**
 * A placement block from the command of the leader to the file of the node, over real peer servers.
 *
 * Masters 'a' and 'b' each lead a master set of their own, so that 'b' can take the lead from 'a'
 * while 'a' still believes it leads; the slave 's' is the node whose mode is changed. Every node
 * keeps its daemon log and its placement mode in a directory of its own, which outlives a restart.
 */
final class NodePlacementModeNetworkTest extends TestCase
{
    private ScriptedPeerNetwork $network;

    private string $root = '';

    /** @var array<string, float> Explicit consensus clock of each master */
    private array $now = [];

    protected function setUp(): void
    {
        $this->root = (string)tempnam(sys_get_temp_dir(), 'hilos-placement-mode-network');
        unlink($this->root);
        $this->network = new ScriptedPeerNetwork();
        foreach (['a' => NodeRole::Master, 'b' => NodeRole::Master, 's' => NodeRole::Slave] as $nodeId => $role) {
            mkdir($this->directory($nodeId), recursive: true);
            file_put_contents($this->directory($nodeId) . '/daemon.log', '');
            $this->network->addNode(
                $nodeId, $role, logFile: $this->directory($nodeId) . '/daemon.log', stateDirectory: $this->directory($nodeId),
            );
        }
        $this->follow('s');
    }

    protected function tearDown(): void
    {
        try {
            $this->network->close();
        } finally {
            foreach (['a', 'b', 's'] as $nodeId) {
                $temp = $this->directory($nodeId) . '/' . NodePlacementModeStore::FILE_NAME . '.tmp';
                if (is_dir($temp)) {
                    rmdir($temp);
                }
                array_map(unlink(...), glob($this->directory($nodeId) . '/*') ?: []);
                rmdir($this->directory($nodeId));
            }
            rmdir($this->root);
        }
    }

    public function testABlockOutlivesALeaderChangeAndARestartUntilItIsLifted(): void
    {
        $this->lead('a');
        $this->network->link('s', 'a');
        $this->network->run();

        self::assertEquals($this->applied(NodePlacementMode::Blocked, 1), $this->change('a', NodePlacementMode::Blocked));
        self::assertEquals(new NodePlacementModeState(NodePlacementMode::Blocked, 1), $this->left());
        self::assertStringContainsString(
            "Z] Placement mode: this node went from open to blocked, revision 1, by order of leader 'a', term 1\n",
            $this->writtenLog('s'),
        );
        self::assertStringContainsString("Z] Placement mode: node 's' took the order of blocked, revision 1, term 1\n", $this->writtenLog('a'));

        self::assertEquals($this->applied(NodePlacementMode::Blocked, 1), $this->change('a', NodePlacementMode::Blocked));
        self::assertSame(1, $this->ordersDelivered(), 'A repeated block is no second order and no second revision');

        $this->lead('b');
        $this->network->link('s', 'b');
        $this->network->run();
        $this->elect('b');
        self::assertSame(2, $this->network->within('b', static fn (): int => Hilos::$cluster->leadership()->term()));
        self::assertSame(NodePlacementReading::Blocked, $this->reading('b'), 'The new leader has the mode from the node itself');

        $refused = $this->change('a', NodePlacementMode::Open);
        self::assertSame(NodePlacementModeRefusal::NodeRefused, $refused->refusal, 'The node follows the later leader');
        self::assertEquals(new NodePlacementModeState(NodePlacementMode::Blocked, 1), $this->left());
        self::assertStringContainsString(
            "WARNING: Placement mode: node 's' refused the order of open, revision 2, term 1: not_leader\n",
            $this->writtenLog('a'),
        );

        $this->network->restart('s');
        $this->follow('s');
        self::assertEquals(
            new NodePlacementModeState(NodePlacementMode::Blocked, 1),
            $this->network->within('s', static fn (): NodePlacementModeState => Hilos::$cluster->localPlacementMode()),
            'The node came back with the mode it was left with',
        );
        $this->network->link('s', 'b');
        $this->network->run();
        self::assertSame(NodePlacementReading::Blocked, $this->reading('b'));

        self::assertEquals($this->applied(NodePlacementMode::Open, 2), $this->change('b', NodePlacementMode::Open));
        self::assertEquals(new NodePlacementModeState(NodePlacementMode::Open, 2), $this->left());
        self::assertSame(NodePlacementReading::Open, $this->reading('b'));
        self::assertStringContainsString(
            "Z] Placement mode: this node went from blocked to open, revision 2, by order of leader 'b', term 2\n",
            $this->writtenLog('s'),
        );
    }

    /** The node carried the order out and its answer never reached the leader: the session ended first. */
    public function testALostAnswerIsUnknownAndTheNextSessionShowsTheAppliedMode(): void
    {
        $this->lead('a');
        $pipe = $this->network->link('s', 'a');
        $this->network->run();
        $pipe->hold('s');
        $told = [];

        $this->order('a', NodePlacementMode::Blocked, $told);
        self::assertSame([], $told);
        self::assertEquals(new NodePlacementModeState(NodePlacementMode::Blocked, 1), $this->left());

        $held = $this->session('a');
        $this->network->within('a', static fn () => $held->session->end(PeerSessionEndReason::PeerEnded));
        $this->network->run();

        self::assertCount(1, $told, 'The end of the session ends the request with no cleanup of its own');
        self::assertSame(NodePlacementModeResult::Unknown, $told[0]->result);
        self::assertFalse($told[0]->confirmed);
        self::assertSame(NodePlacementReading::Unknown, $this->reading('a'));

        $pipe->cut();
        $this->network->run();
        $this->network->link('s', 'a');
        $this->network->run();

        self::assertSame(NodePlacementReading::Blocked, $this->reading('a'));
        self::assertEquals($this->applied(NodePlacementMode::Blocked, 1), $this->change('a', NodePlacementMode::Blocked));
        self::assertSame(1, $this->ordersDelivered());
        self::assertEquals($this->applied(NodePlacementMode::Open, 2), $this->change('a', NodePlacementMode::Open), 'No order is left in flight');
        self::assertSame(2, $this->ordersDelivered());
    }

    /**
     * The end of one neighbor's session fails while the node announces its new mode. The mode is on disk by then.
     *
     * @param ClusterException|RandomException $failure What the end of that session raises
     */
    #[DataProvider('failuresOfTheAnnouncement')]
    public function testAnOrderedNodeThatCannotAnnounceItsModeStillAnswersWithIt(ClusterException|RandomException $failure): void
    {
        $this->lead('a');
        $this->network->link('s', 'a');
        $this->network->link('s', 'b');
        $this->network->run();
        $this->failAnnouncement('s', 'b', $failure);

        self::assertEquals($this->applied(NodePlacementMode::Blocked, 1), $this->change('a', NodePlacementMode::Blocked));

        self::assertEquals(new NodePlacementModeState(NodePlacementMode::Blocked, 1), $this->left());
        self::assertSame(NodePlacementReading::Blocked, $this->reading('a'), 'The other neighbor was told');
        self::assertSame(1, preg_match_all(
            "/WARNING: Placement mode: this node is blocked, revision 1, and could not announce it to its peers: .*{$failure->getMessage()}\n/",
            $this->writtenLog('s'),
        ));
    }

    /**
     * The caller hears first and once. A failure of the cluster ends there, and an entropy refusal goes on up,
     * where it stops the node.
     *
     * @param ClusterException|RandomException $failure What the end of a neighbor's session raises
     */
    #[DataProvider('failuresOfTheAnnouncement')]
    public function testALeaderThatCannotAnnounceItsOwnModeTellsTheCallerItIsApplied(ClusterException|RandomException $failure): void
    {
        $this->lead('a');
        $this->host('a');
        $this->network->link('s', 'a');
        $this->network->run();
        $this->failAnnouncement('a', 's', $failure);
        $told = [];
        $raised = null;

        try {
            $this->order('a', NodePlacementMode::Blocked, $told, 'a');
        } catch (RandomException $fatal) {
            $raised = $fatal;
        }
        $this->network->run();

        self::assertEquals([$this->applied(NodePlacementMode::Blocked, 1)], $told);
        self::assertSame($failure instanceof RandomException ? $failure : null, $raised);
        self::assertSame(1, preg_match_all(
            "/WARNING: Placement mode: this node is blocked, revision 1, and could not announce it to its peers: .*{$failure->getMessage()}\n/",
            $this->writtenLog('a'),
        ));
    }

    /**
     * The state of the browser entrance goes out the same way (HIL-2781): the node is in it whatever the peers heard.
     *
     * @param ClusterException|RandomException $failure What the end of a neighbor's session raises
     */
    #[DataProvider('failuresOfTheAnnouncement')]
    public function testANodeThatCannotAnnounceItsBrowserEntranceIsInItAllTheSame(ClusterException|RandomException $failure): void
    {
        $this->lead('a');
        $this->network->link('s', 'a');
        $this->network->run();
        $this->failAnnouncement('a', 's', $failure);
        $server = $this->network->server('a');
        $raised = null;

        try {
            $this->network->within('a', static function () use ($server): void {
                Hilos::$cluster->registerLocalAnnouncer($server);
                Hilos::$cluster->noteBrowserEntrance(BrowserEntranceState::Leaving);
            });
        } catch (RandomException $fatal) {
            $raised = $fatal;
        }

        self::assertSame($failure instanceof RandomException ? $failure : null, $raised);
        self::assertSame(
            BrowserEntranceState::Leaving,
            $this->network->within('a', static fn (): ?BrowserEntranceState => Hilos::$cluster->registry()->node('a')?->browserEntrance),
        );
        self::assertSame(1, preg_match_all(
            "/WARNING: Browser entrance: could not announce the state leaving to the peers: .*{$failure->getMessage()}\n/",
            $this->writtenLog('a'),
        ));
    }

    /** @return iterable<string, array{ClusterException|RandomException}> Failures a session of a neighbor can end with */
    public static function failuresOfTheAnnouncement(): iterable
    {
        yield 'a failure of the cluster' => [new ClusterException('Freeze view failed')];
        yield 'an entropy refusal' => [new RandomException('Entropy unavailable')];
    }

    public function testALateOrderWithAnEarlierRevisionChangesNothingAndIsAnsweredWithThePresentState(): void
    {
        $this->lead('a');
        $this->network->link('s', 'a');
        $this->network->run();
        $this->change('a', NodePlacementMode::Blocked);
        $this->change('a', NodePlacementMode::Open);
        $server = $this->network->server('a');
        $answers = [];

        $this->network->within('a', static function () use ($server, &$answers): void {
            $server->orderPlacementMode(
                's',
                new PeerPlacementModeDTO(NodePlacementMode::Blocked, 1, 1),
                static function (PeerRequestOutcome $outcome) use (&$answers): void {
                    $answers[] = $outcome;
                },
                static fn (): bool => true,
            );
        });
        $this->network->run();

        self::assertEquals(
            [new PeerRequestOutcome(DeliveryOutcome::Done, reply: new PeerPlacementModeStatusDTO(NodePlacementMode::Open, 2))],
            $answers,
        );
        self::assertEquals(new NodePlacementModeState(NodePlacementMode::Open, 2), $this->left());
        self::assertSame(2, substr_count($this->writtenLog('s'), 'Placement mode: this node went from'));
    }

    public function testANodeThatCannotWriteTheModeDownKeepsItAndRefuses(): void
    {
        $this->lead('a');
        $this->network->link('s', 'a');
        $this->network->run();
        // The file is published from a temp file beside it; a directory of that name cannot be written as a file.
        mkdir($this->directory('s') . '/' . NodePlacementModeStore::FILE_NAME . '.tmp');

        $told = $this->change('a', NodePlacementMode::Blocked);

        self::assertEquals(
            new NodePlacementModeOutcome(
                NodePlacementModeResult::Refused, NodePlacementModeRefusal::NodeRefused, NodePlacementMode::Open, 0, true,
            ),
            $told,
        );
        self::assertNull($this->left());
        self::assertEquals(
            NodePlacementModeState::initial(),
            $this->network->within('s', static fn (): NodePlacementModeState => Hilos::$cluster->localPlacementMode()),
        );
        self::assertStringContainsString(
            "WARNING: Placement mode: this node stays open, revision 0: blocked, revision 1, by order of leader 'a', term 1 "
            . 'could not be written down: ',
            $this->writtenLog('s'),
        );
        self::assertStringContainsString("refused the order of blocked, revision 1, term 1: handler_failed\n", $this->writtenLog('a'));
    }

    public function testANodeWhoseSessionEndedIsNotOrderedAndKeepsItsMode(): void
    {
        $this->lead('a');
        $this->network->link('s', 'a');
        $this->network->run();
        $this->change('a', NodePlacementMode::Blocked);
        $held = $this->session('a');
        $this->network->within('a', static fn () => $held->session->end(PeerSessionEndReason::PeerEnded));

        $told = $this->change('a', NodePlacementMode::Open);

        self::assertEquals(
            new NodePlacementModeOutcome(
                NodePlacementModeResult::Refused, NodePlacementModeRefusal::ModeUnconfirmed, NodePlacementMode::Blocked, 1, false,
            ),
            $told,
        );
        self::assertEquals(new NodePlacementModeState(NodePlacementMode::Blocked, 1), $this->left());
        self::assertSame(1, $this->ordersDelivered());
    }

    /** The node lost its file while it was down: it states revision 0, and the leader that remembers the block orders it back. */
    public function testANodeThatLostItsFileIsUnknownUntilTheLeaderOrdersItBackIntoTheRememberedBlock(): void
    {
        $this->lead('a');
        $this->network->link('s', 'a');
        $this->network->run();
        $this->change('a', NodePlacementMode::Blocked);
        $this->loseFile();
        self::assertNull($this->left());

        $this->network->link('s', 'a');
        $this->network->run();

        self::assertEquals(new NodePlacementModeState(NodePlacementMode::Blocked, 1), $this->left());
        self::assertSame(NodePlacementReading::Blocked, $this->reading('a'));
        $confirmed = array_map(
            static fn (ClusterNode $node): bool => $node->placementConfirmed(), $this->network->membership('a')->recordsChanged,
        );
        self::assertSame([false, true], array_slice($confirmed, -2), 'The node was not to be relied on until it took the order');
        self::assertSame(2, $this->ordersDelivered(), 'The node that came to a standing leader took the one order of its session');
        self::assertStringContainsString(
            "WARNING: Placement mode: node 's' states open, revision 0, and this leader remembers blocked, revision 1: "
            . "ordering it back to blocked, revision 1\n",
            $this->writtenLog('a'),
        );
        self::assertSame(2, substr_count($this->writtenLog('a'), "Placement mode: node 's' took the order of blocked, revision 1, term 1\n"));
        self::assertSame(2, substr_count(
            $this->writtenLog('s'),
            "Placement mode: this node went from open to blocked, revision 1, by order of leader 'a', term 1\n",
        ));
    }

    public function testANodeThatLostAnOpenModeIsOrderedBackInTwoOrdersAndConfirmsItAgain(): void
    {
        $this->lead('a');
        $this->network->link('s', 'a');
        $this->network->run();
        $this->change('a', NodePlacementMode::Blocked);
        $this->change('a', NodePlacementMode::Open);
        $this->loseFile();

        $this->network->link('s', 'a');
        $this->network->run();

        self::assertEquals(new NodePlacementModeState(NodePlacementMode::Open, 2), $this->left());
        self::assertSame(NodePlacementReading::Open, $this->reading('a'));
        self::assertSame(4, $this->ordersDelivered());
        self::assertStringContainsString(
            "this leader remembers open, revision 2: ordering it back to open, revision 1 and then revision 2\n", $this->writtenLog('a'),
        );
    }

    /**
     * Owner decision of 2026-12-24. Master 'a' remembers the node open at a later revision; the node loses its
     * disk, the leader 'b' that never knew that revision blocks it by a command, and then 'a' takes the lead.
     */
    public function testALeaderThatRemembersTheNodeOpenLeavesTheBlockOfALeaderThatDidNotRememberUntilACommand(): void
    {
        $this->lead('a');
        $this->network->link('s', 'a');
        $this->network->run();
        $this->change('a', NodePlacementMode::Blocked);
        $this->change('a', NodePlacementMode::Open);
        $this->hearOfTerm('a', 2);
        $this->loseFile();
        $this->lead('b');
        $this->hearOfTerm('b', 1);
        $this->elect('b');
        $this->network->link('s', 'a');
        $this->network->link('s', 'b');
        $this->network->run();
        self::assertSame(NodePlacementReading::Unknown, $this->reading('a'), 'A follower that remembers more orders nothing');
        self::assertEquals($this->applied(NodePlacementMode::Blocked, 1), $this->change('b', NodePlacementMode::Blocked));

        $this->campaign('a');
        $this->network->run();

        self::assertSame(3, $this->network->within('a', static fn (): int => Hilos::$cluster->leadership()->term()));
        self::assertSame(3, $this->ordersDelivered(), 'The new leader sent no order of its own');
        self::assertEquals(new NodePlacementModeState(NodePlacementMode::Blocked, 1), $this->left());
        self::assertSame(NodePlacementReading::Unknown, $this->reading('a'));
        self::assertSame(1, substr_count(
            $this->writtenLog('a'),
            "WARNING: Placement mode: node 's' states blocked, revision 1, and this leader remembers open, revision 2: "
            . "a node that states blocked is not opened, it stays unconfirmed until a command changes its mode\n",
        ));

        self::assertEquals($this->applied(NodePlacementMode::Open, 3), $this->change('a', NodePlacementMode::Open));
        self::assertEquals(new NodePlacementModeState(NodePlacementMode::Open, 3), $this->left());
        self::assertSame(NodePlacementReading::Open, $this->reading('a'));
    }

    /**
     * The registry of the new leader is behind the node: the earlier leader blocked it, and the word of the node
     * about that is still on the wire when 'a', which remembers it open, takes the lead and restores.
     */
    public function testANodeBlockedBehindTheStatementTheNewLeaderHoldsKeepsItsBlock(): void
    {
        $this->lead('a');
        $this->network->link('s', 'a');
        $this->network->run();
        $this->change('a', NodePlacementMode::Blocked);
        $this->change('a', NodePlacementMode::Open);
        $this->hearOfTerm('a', 2);
        $this->loseFile();
        $this->lead('b');
        $this->hearOfTerm('b', 1);
        $this->elect('b');
        $wire = $this->network->link('s', 'a');
        $this->network->link('s', 'b');
        $this->network->run();
        $wire->hold('s');
        $this->change('b', NodePlacementMode::Blocked);

        $this->campaign('a');

        self::assertSame(4, $this->ordersDelivered(), 'The leader ordered by the statement it holds: open, revision 0');
        self::assertEquals(new NodePlacementModeState(NodePlacementMode::Blocked, 1), $this->left(), 'The order did not pass the block');

        $wire->release('s');
        $this->network->run();

        self::assertSame(4, $this->ordersDelivered());
        self::assertSame(NodePlacementReading::Unknown, $this->reading('a'));
        self::assertStringContainsString(
            "WARNING: Placement mode: node 's' refused the order of open, revision 1, term 3: it is blocked, revision 1\n",
            $this->writtenLog('a'),
        );
        self::assertEquals(new NodePlacementModeState(NodePlacementMode::Blocked, 1), $this->left());
    }

    /** The node stated the lower revision to a follower; the order of the leader it becomes follows its claim of the term. */
    public function testAMasterThatWinsATermOrdersBackTheNodeThatStatedLessWhileItFollowed(): void
    {
        $this->lead('a');
        $this->network->link('s', 'a');
        $this->network->run();
        $this->change('a', NodePlacementMode::Blocked);
        $this->hearOfTerm('a', 2);
        $this->loseFile();
        $this->network->link('s', 'a');
        $this->network->run();
        self::assertSame(NodePlacementReading::Unknown, $this->reading('a'));
        self::assertSame(1, $this->ordersDelivered());

        $this->campaign('a');

        self::assertEquals(new NodePlacementModeState(NodePlacementMode::Blocked, 1), $this->left());
        self::assertSame(NodePlacementReading::Blocked, $this->reading('a'));
        self::assertStringContainsString(
            "Placement mode: this node went from open to blocked, revision 1, by order of leader 'a', term 3\n", $this->writtenLog('s'),
        );
    }

    public function testANodeThatCannotWriteTheRestoredModeDownStaysUnknownUntilItsNextSession(): void
    {
        $this->lead('a');
        $this->network->link('s', 'a');
        $this->network->run();
        $this->change('a', NodePlacementMode::Blocked);
        $this->loseFile();
        mkdir($this->directory('s') . '/' . NodePlacementModeStore::FILE_NAME . '.tmp');

        $wire = $this->network->link('s', 'a');
        $this->network->run();
        $wire->cut();
        $this->network->run();
        $this->network->link('s', 'a');
        $this->network->run();

        self::assertSame(2, $this->ordersDelivered(), 'A link dialed again inside the session brings no second order');
        self::assertNull($this->left());
        self::assertSame(NodePlacementReading::Unknown, $this->reading('a'));
        self::assertStringContainsString(
            "WARNING: Placement mode: node 's' refused the order of blocked, revision 1, term 1: handler_failed\n", $this->writtenLog('a'),
        );

        rmdir($this->directory('s') . '/' . NodePlacementModeStore::FILE_NAME . '.tmp');
        $this->loseFile();
        $this->network->link('s', 'a');
        $this->network->run();

        self::assertSame(3, $this->ordersDelivered());
        self::assertEquals(new NodePlacementModeState(NodePlacementMode::Blocked, 1), $this->left());
        self::assertSame(NodePlacementReading::Blocked, $this->reading('a'));
    }

    public function testTheLeaderChangesItsOwnNodeWithNoFrameAndRefusesOnceItPreparesToStop(): void
    {
        $this->lead('a');
        $this->host('a');
        $server = $this->network->server('a');
        $kept = fn (): ?NodePlacementModeState => $this->network->within('a', static fn () => new NodePlacementModeStore()->load());

        self::assertEquals($this->applied(NodePlacementMode::Blocked, 1), $this->change('a', NodePlacementMode::Blocked, 'a'));
        self::assertEquals(new NodePlacementModeState(NodePlacementMode::Blocked, 1), $kept());
        self::assertStringContainsString(
            "Z] Placement mode: this node went from open to blocked, revision 1, by order of leader 'a', term 1\n",
            $this->writtenLog('a'),
        );

        Closure::bind(static function () use ($server): void {
            $server->preparingShutdown = true;
        }, null, PeerServer::class)();
        $refused = $this->change('a', NodePlacementMode::Open, 'a');

        self::assertSame(NodePlacementModeRefusal::NodeRefused, $refused->refusal);
        self::assertEquals(new NodePlacementModeState(NodePlacementMode::Blocked, 1), $kept());
    }

    /**
     * @param string $nodeId Node of the network
     * @return string Directory of its daemon log and its placement mode
     */
    private function directory(string $nodeId): string
    {
        return $this->root . '/' . $nodeId;
    }

    /**
     * Gives a master a consensus over itself alone, elects it, and gives it the command.
     *
     * @param string $nodeId Master that leads from now on
     */
    private function lead(string $nodeId): void
    {
        $server = $this->network->server($nodeId);
        $this->network->within($nodeId, static function () use ($nodeId, $server): void {
            $coordinator = PeerTestVoting::coordinator(
                new ClusterConsensusConfig($nodeId, [$nodeId], 1, 1000, 1000, 100), $server, new NullLeadershipObserver(),
            );
            Closure::bind(static function () use ($server, $coordinator): void {
                $server->coordinator = $coordinator;
            }, null, PeerServer::class)();
            Hilos::$cluster->registerLeadership($coordinator);
            Hilos::$cluster->registerPlacementModeControl(new NodePlacementModeControl($nodeId, $server));
        });
        $this->now[$nodeId] = 1000.0;
        if ($nodeId === 'a') {
            $this->elect($nodeId);
        }
    }

    /**
     * A master hears of a term from another node: a leader steps down, and nobody leads the term yet.
     *
     * @param string $nodeId Master that hears of the term
     * @param int $term Term it hears of
     */
    private function hearOfTerm(string $nodeId, int $term): void
    {
        $this->network->within($nodeId, static function () use ($term): void {
            $coordinator = Hilos::$cluster->leadership();
            self::assertInstanceOf(ClusterCoordinator::class, $coordinator);
            $coordinator->noteTermSeen($term, 'another');
        });
    }

    /** @param string $nodeId Follower that campaigns at once and wins the next term */
    private function campaign(string $nodeId): void
    {
        $this->network->within($nodeId, static function (): void {
            $coordinator = Hilos::$cluster->leadership();
            self::assertInstanceOf(ClusterCoordinator::class, $coordinator);
            $coordinator->triggerDesignatedElection();
        });
        $this->elect($nodeId);
    }

    /** Node 's' goes down, loses the file of its placement mode and comes up as a node that takes orders. */
    private function loseFile(): void
    {
        $file = $this->directory('s') . '/' . NodePlacementModeStore::FILE_NAME;
        if (is_file($file)) {
            unlink($file);
        }
        $this->network->restart('s');
        $this->follow('s');
    }

    /** @param string $nodeId Master whose election comes due */
    private function elect(string $nodeId): void
    {
        $this->network->within($nodeId, function () use ($nodeId): void {
            $coordinator = Hilos::$cluster->leadership();
            self::assertInstanceOf(ClusterCoordinator::class, $coordinator);
            $coordinator->tick($this->now[$nodeId]);
            $this->now[$nodeId] += 2.0;
            $coordinator->tick($this->now[$nodeId]);
        });
        $this->network->run();
    }

    /**
     * Makes the slave a node that takes orders: it hosts placed work and reads who leads from its masters.
     *
     * @param string $nodeId Slave, in its current incarnation
     */
    private function follow(string $nodeId): void
    {
        $server = $this->network->server($nodeId);
        $this->network->within($nodeId, static function () use ($server): void {
            $leadership = new MembershipLeadership();
            Closure::bind(static function () use ($server, $leadership): void {
                $server->membershipLeadership = $leadership;
            }, null, PeerServer::class)();
            Hilos::$cluster->registerLeadership($leadership);
        });
        $this->host($nodeId);
    }

    /** @param string $nodeId Node that hosts placed work from now on */
    private function host(string $nodeId): void
    {
        $server = $this->network->server($nodeId);
        $this->network->within($nodeId, static function () use ($nodeId, $server): void {
            $placement = new ClusterPlacement($nodeId, $server, new NativePlacementExecutor());
            Closure::bind(static function () use ($server, $placement): void {
                $server->placement = $placement;
            }, null, PeerServer::class)();
            Hilos::$cluster->registerPlacement($placement);
            $server->registerHostedAgentsTopic($placement, rejoinStops: true);
            $server->registerPlacementViewTopic($placement);
        });
    }

    /**
     * The next publication of a node ends its session with one neighbor, whose resend window is full, and the
     * freeze view of the node fails at that end. It fails once: the network closes with the view in order.
     *
     * @param string $nodeId Node whose publication fails
     * @param string $peerId Neighbor whose session ends with it
     * @param ClusterException|RandomException $failure What the freeze view raises
     */
    private function failAnnouncement(string $nodeId, string $peerId, ClusterException|RandomException $failure): void
    {
        $server = $this->network->server($nodeId);
        $held = $this->session($nodeId, $peerId);
        $freeze = $this->createStub(ProtectedModeCoordinator::class);
        $freeze->method('onFreezeTopicChanged')->willReturnCallback(
            static function (bool $windowChanged = false, bool $revoked = false) use ($held, &$failure): void {
                if ($revoked && $held->session->endReason() !== null && $failure !== null) {
                    [$raised, $failure] = [$failure, null];
                    throw $raised;
                }
            },
        );
        $this->network->within($nodeId, static function () use ($server, $held, $freeze): void {
            $server->registerProtectedMode($freeze);
            $frame = new PeerPongDTO();
            $packed = str_pad($frame->toJson(), PeerSession::RESEND_LIMIT_BYTES);
            self::assertSame(PeerSendAdmission::Accepted, $held->session->send($packed, $frame->getType()));
            self::assertSame(PeerSendAdmission::Accepted, $held->session->send($packed, $frame->getType()));
        });
    }

    /**
     * @param string $leader Master the command is given to
     * @param NodePlacementMode $mode Mode the node is to be in
     * @param string $nodeId Node whose mode to change
     * @return NodePlacementModeOutcome The one answer the caller was told
     */
    private function change(string $leader, NodePlacementMode $mode, string $nodeId = 's'): NodePlacementModeOutcome
    {
        $told = [];
        $this->order($leader, $mode, $told, $nodeId);
        self::assertCount(1, $told);

        return $told[0];
    }

    /**
     * @param string $leader Master the command is given to
     * @param NodePlacementMode $mode Mode the node is to be in
     * @param list<NodePlacementModeOutcome> $told Receives every answer of the command
     * @param string $nodeId Node whose mode to change
     */
    private function order(string $leader, NodePlacementMode $mode, array &$told, string $nodeId = 's'): void
    {
        $this->network->within($leader, static function () use ($mode, &$told, $nodeId): void {
            Hilos::$cluster->placementModeControl()?->change($nodeId, $mode, static function (NodePlacementModeOutcome $outcome) use (&$told): void {
                $told[] = $outcome;
            });
        });
        $this->network->run();
    }

    /**
     * @param NodePlacementMode $mode Mode the node confirms
     * @param int $revision Revision the node confirms
     * @return NodePlacementModeOutcome An applied command the node confirms
     */
    private function applied(NodePlacementMode $mode, int $revision): NodePlacementModeOutcome
    {
        return new NodePlacementModeOutcome(NodePlacementModeResult::Applied, null, $mode, $revision, true);
    }

    /** @return ?NodePlacementModeState What node 's' keeps on its disk */
    private function left(): ?NodePlacementModeState
    {
        return $this->network->within('s', static fn (): ?NodePlacementModeState => new NodePlacementModeStore()->load());
    }

    /**
     * @param string $master Master to ask
     * @return NodePlacementReading What it answers about node 's'
     */
    private function reading(string $master): NodePlacementReading
    {
        return $this->network->within($master, static fn (): NodePlacementReading => Hilos::$cluster->registry()->placementReading('s'));
    }

    /**
     * @param string $nodeId Node holding the session
     * @param string $peerId Node at the other end
     * @return PeerNodeSession Session of the first with the second
     */
    private function session(string $nodeId, string $peerId = 's'): PeerNodeSession
    {
        return Closure::bind(fn (): PeerNodeSession => $this->sessions[$peerId], $this->network->server($nodeId), PeerServer::class)();
    }

    /** @return int Placement mode orders that reached node 's' */
    private function ordersDelivered(): int
    {
        return count(array_filter(
            $this->network->journal(),
            static fn (string $event): bool => str_ends_with($event, '>s ' . PeerPlacementModeDTO::MESSAGE_TYPE),
        ));
    }

    /**
     * @param string $nodeId Node of the network
     * @return string Everything it wrote to its daemon log so far
     */
    private function writtenLog(string $nodeId): string
    {
        return (string)file_get_contents($this->directory($nodeId) . '/daemon.log');
    }
}
