<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\ClusterNode;
use Hilos\Cluster\Consensus\ClusterConsensusConfig;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\LeadershipObserver;
use Hilos\Cluster\MembershipObserver;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Topic\MembershipLeadership;
use Hilos\Cluster\Peer\Topic\MembershipTopic;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeControl;
use Hilos\Cluster\Placement\NodePlacementModeOutcome;
use Hilos\Cluster\Placement\NodePlacementModeResult;
use Hilos\Cluster\Placement\NodePlacementModeStore;
use Hilos\Cluster\Placement\NodePlacementReading;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementRefusal;
use Hilos\Cluster\Placement\PlacementRefusalCode;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Constants\TimeConstants;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Hilos;
use Hilos\Tests\Unit\Cluster\Placement\NativePlacementExecutor;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * What a placement block does to work, over real peer servers and registries (HIL-2778).
 *
 * Master 'a' leads and has no room of its own unless a case gives it some; slave 's' has the most room and slave
 * 't' less, so new work goes to 's' whenever its mode allows. Master 'b' leads a set of its own and takes the
 * nodes over with a later term. Retries are driven by the time a case gives to the placement pass.
 */
final class PlacementBlockNetworkTest extends TestCase
{
    private const float RETRY_INTERVAL_SECONDS = 5.0;

    private const int NATIVE_TURNS = 64;

    /** Less than a frame of a handshake, so what follows the welcome of a node is still unsent when it is read */
    private const int NARROW_PIPE_BYTES = 256;

    private ScriptedPeerNetwork $network;

    private string $root = '';

    /** @var array<string, ClusterPlacement> Placement of each node, in its current incarnation */
    private array $placements = [];

    /** @var array<string, NativePlacementExecutor> What each node started and stopped */
    private array $executors = [];

    /** @var array<string, PlacementEvents> What the peer server of each master reported */
    private array $events = [];

    private ?EventLoop $loop = null;

    protected function setUp(): void
    {
        $this->root = (string)tempnam(sys_get_temp_dir(), 'hilos-placement-block-network');
        unlink($this->root);
        $this->network = new ScriptedPeerNetwork();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->loop !== null) {
                $server = $this->network->server('a');
                $this->network->within('a', static fn () => $server->detachEventLoop());
                $this->loop->close();
            }
            $this->network->close();
        } finally {
            foreach (glob($this->root . '/*') ?: [] as $directory) {
                array_map(unlink(...), glob($directory . '/*') ?: []);
                rmdir($directory);
            }
            rmdir($this->root);
        }
    }

    public function testNewWorkGoesToAnotherNodeOnceTheBlockIsConfirmed(): void
    {
        $this->leaderWithTwoSlaves();
        self::assertSame('s', $this->place('a', '1'));

        $this->change('a', NodePlacementMode::Blocked);

        self::assertSame('t', $this->place('a', '2'));
        self::assertSame([['render', '1']], $this->executors['s']->executed);
        self::assertSame([['render', '2']], $this->executors['t']->executed);
        $this->assertRuns('a', '1', 's');
        $this->assertRuns('a', '2', 't');
    }

    /** The leader places before it hears that its order of the block was carried out, so the block meets the work on the node. */
    public function testAnOrderThatTheBlockOvertookIsRefusedByTheNodeAndRetriedOnAnother(): void
    {
        $this->leaderWithTwoSlaves();
        $before = self::now();
        $told = [];
        $this->command('a', NodePlacementMode::Blocked, 's', $told);
        self::assertSame(NodePlacementReading::Open, $this->reading('a', 's'));

        self::assertSame('s', $this->place('a', '9'));

        self::assertCount(1, $told);
        self::assertSame([], $this->executors['s']->executed);
        $failed = $this->record('a', '9');
        self::assertSame(PlacementState::Failed, $failed->state);
        self::assertSame([['s', PlacementRefusalCode::PlacementBlocked]], $this->refusals($failed));
        self::assertNull($this->network->within('s', fn () => $this->placements['s']->localPlacementId('render:9')));

        $this->pass('a', $before + self::RETRY_INTERVAL_SECONDS - 0.001);
        self::assertSame($failed, $this->record('a', '9'));
        $this->pass('a', self::now() + self::RETRY_INTERVAL_SECONDS);

        $this->assertRuns('a', '9', 't');
        self::assertSame([], $this->executors['s']->executed);
    }

    public function testAnOrderAdmittedBeforeTheBlockFinishesItsStart(): void
    {
        $this->leaderWithTwoSlaves();
        $this->executors['s']->waitsForWorker = true;
        self::assertSame('s', $this->place('a', '9'));
        self::assertSame([['render', '9']], $this->executors['s']->executed);
        self::assertSame(PlacementState::Placing, $this->record('a', '9')->state);

        $this->change('a', NodePlacementMode::Blocked);
        self::assertSame(PlacementState::Placing, $this->record('a', '9')->state);
        $this->executors['s']->waitsForWorker = false;
        $hosting = $this->placements['s'];
        $this->network->within('s', static function () use ($hosting): void {
            $hosting->noteAgentStarted('render', '9', placementId: $hosting->localPlacementId('render:9'));
        });
        $this->network->run();

        $this->assertRuns('a', '9', 's');
        self::assertSame([], $this->executors['s']->revoked);
    }

    public function testTheNextLeaderPassesOverTheBlockedNode(): void
    {
        $this->leaderWithTwoSlaves();
        $this->change('a', NodePlacementMode::Blocked);
        $this->master('b');
        $this->network->link('s', 'b');
        $this->network->link('t', 'b');
        $this->network->run();
        $this->elect('b');
        $this->pass('b');
        self::assertSame(NodePlacementReading::Blocked, $this->reading('b', 's'));

        self::assertSame('t', $this->place('b', '9'));

        $this->assertRuns('b', '9', 't');
        self::assertSame([], $this->executors['s']->executed);
    }

    /** The node came back without its last mode: it states less than the leader remembers, and that is no confirmation. */
    public function testANodeThatDoesNotConfirmItsModeTakesWorkOnlyOnceItStatesOpen(): void
    {
        $this->master('a');
        $this->elect('a');
        $this->slave('s', ['slots=100']);
        $this->network->link('s', 'a');
        $this->network->run();
        $this->state('s', NodePlacementMode::Open, 2);
        $this->network->restart('s');
        $this->host('s');
        $this->network->link('s', 'a');
        $this->network->run();
        $this->pass('a');
        self::assertSame(NodePlacementReading::Unknown, $this->reading('a', 's'));

        self::assertNull($this->place('a', '9'));

        $waiting = $this->record('a', '9');
        self::assertSame(PlacementState::Unplaced, $waiting->state);
        self::assertContains(['s', PlacementRefusalCode::PlacementModeUnknown], $this->refusals($waiting));

        $this->state('s', NodePlacementMode::Open, 3);
        self::assertSame($waiting, $this->record('a', '9'), 'The statement itself places nothing');
        $this->pass('a');

        $this->assertRuns('a', '9', 's');
        self::assertSame(['placement_open'], $this->retries('a', '9'));
        self::assertSame(1, $this->waitingLines('a', '9'));
    }

    public function testTheEndOfABlockStartsTheWaitingWorkAndTheRunningWorkStays(): void
    {
        $this->leaderWithTwoSlaves();
        self::assertSame('s', $this->place('a', '1'));
        $this->change('a', NodePlacementMode::Blocked);
        self::assertSame('t', $this->place('a', '2'));
        $this->change('a', NodePlacementMode::Blocked, 't');
        $running = [$this->record('a', '1'), $this->record('a', '2')];
        self::assertNull($this->place('a', '9'));
        self::assertSame(PlacementState::Unplaced, $this->record('a', '9')->state);

        $this->change('a', NodePlacementMode::Open);
        $this->pass('a');

        $this->assertRuns('a', '9', 's');
        self::assertSame(['placement_open'], $this->retries('a', '9'));
        self::assertSame(1, $this->waitingLines('a', '9'));
        self::assertSame($running, [$this->record('a', '1'), $this->record('a', '2')]);
        $this->assertRuns('a', '1', 's');
        $this->assertRuns('a', '2', 't');
        self::assertSame([], $this->executors['s']->revoked);
        self::assertSame([], $this->executors['t']->revoked);
    }

    /** The leader sees the node join before it reads a word of its mode, and a pass of the leader comes in between. */
    public function testANodeThatJoinsBeforeItStatesItsModeTakesTheWaitingWorkOnceItDoes(): void
    {
        $this->master('a');
        $this->elect('a');
        $this->slave('s', ['slots=100']);
        self::assertNull($this->place('a', '9'));
        $pipe = $this->network->link('a', 's', self::NARROW_PIPE_BYTES);
        $this->events['a']->onJoined = static fn () => $pipe->hold('s');
        $this->network->run();
        self::assertSame(['joined s'], $this->events['a']->heard);
        self::assertSame(NodePlacementReading::Unknown, $this->reading('a', 's'));
        $this->pass('a');
        self::assertSame(PlacementState::Unplaced, $this->record('a', '9')->state);

        $pipe->release('s');
        $this->network->run();
        $this->pass('a');

        self::assertSame(['joined s', 's open'], $this->events['a']->heard);
        $this->assertRuns('a', '9', 's');
        self::assertSame(['placement_open'], $this->retries('a', '9'));
        self::assertSame(1, $this->waitingLines('a', '9'));
    }

    /** The other order of the same join: the reader of the master is a turn behind, and the picture comes ahead of the handshake. */
    public function testANodeThatStatesItsModeBeforeItJoinsTakesTheWaitingWorkOnItsJoin(): void
    {
        $this->master('a');
        $this->elect('a');
        $this->slave('s', ['slots=100']);
        self::assertNull($this->place('a', '9'));
        $this->loop = new EventLoop();
        $loop = $this->loop;
        $server = $this->network->server('a');
        $this->network->within('a', static fn () => $server->attachEventLoop($loop));
        $this->state('s', NodePlacementMode::Open, 1);
        $this->network->link('s', 'a');

        for ($turn = 0; $turn < self::NATIVE_TURNS && $this->record('a', '9')->state !== PlacementState::Started; ++$turn) {
            $this->network->run();
            $this->network->within('a', $loop->tick(...));
        }

        self::assertSame(['s unconfirmed', 's open', 'joined s'], $this->events['a']->heard, 'Known, then open, then online');
        $this->assertRuns('a', '9', 's');
        self::assertSame(['node_online'], $this->retries('a', '9'));
        self::assertSame(1, $this->waitingLines('a', '9'));
    }

    public function testTheLeadersOwnNodeOpenedByACommandStartsTheWaitingWorkAndAnswersOnce(): void
    {
        $this->master('a', ['slots=10']);
        $this->elect('a');
        $this->change('a', NodePlacementMode::Blocked, 'a');
        self::assertNull($this->place('a', '9'));
        $waiting = $this->record('a', '9');
        self::assertSame([['a', PlacementRefusalCode::PlacementBlocked]], $this->refusals($waiting));

        $this->change('a', NodePlacementMode::Open, 'a');

        self::assertSame($waiting, $this->record('a', '9'), 'The command itself places nothing');
        $this->pass('a');
        $this->assertRuns('a', '9', 'a');
        self::assertSame(['placement_open'], $this->retries('a', '9'));
        self::assertSame(1, $this->waitingLines('a', '9'));
    }

    /** Only the change to open is an occasion: an open node that repeats itself is none, and neither is one that closes. */
    public function testAStatementThatDoesNotOpenTheNodeWakesNothing(): void
    {
        $this->master('a');
        $this->elect('a');
        $this->slave('s');
        $this->network->link('s', 'a');
        $this->network->run();
        $this->pass('a');
        self::assertNull($this->place('a', '9'));
        $waiting = $this->record('a', '9');
        $this->events['a']->heard = [];

        $this->state('s', NodePlacementMode::Open, 1);
        $this->pass('a');
        $this->state('s', NodePlacementMode::Blocked, 2);
        $this->pass('a');

        self::assertSame(['s open', 's blocked'], $this->events['a']->heard, 'The leader took both statements');
        self::assertSame([], $this->retries('a', '9'));
        self::assertSame($waiting, $this->record('a', '9'));
    }

    public function testANodeIsUnconfirmedWhileTheRegistryIsUnavailable(): void
    {
        $this->leaderWithTwoSlaves();
        $server = $this->network->server('a');

        $this->network->within('a', static function () use ($server): void {
            self::assertSame(NodePlacementReading::Open, $server->nodePlacementReading('s'));
            Hilos::$cluster = null;
            self::assertSame(NodePlacementReading::Unknown, $server->nodePlacementReading('s'));
        });
    }

    /** Leaves 'a' leading 's' and 't', both open and with nothing placed on them. */
    private function leaderWithTwoSlaves(): void
    {
        $this->master('a');
        $this->elect('a');
        $this->slave('s', ['slots=100']);
        $this->slave('t', ['slots=10']);
        $this->network->link('s', 'a');
        $this->network->link('t', 'a');
        $this->network->run();
        $this->pass('a');
    }

    /**
     * Adds a master with a consensus over itself alone, which does not lead yet.
     *
     * @param string $nodeId Node to add
     * @param list<string> $capabilities Tags it advertises
     */
    private function master(string $nodeId, array $capabilities = []): void
    {
        $this->node($nodeId, NodeRole::Master, $capabilities);
        $server = $this->network->server($nodeId);
        $this->events[$nodeId] = new PlacementEvents($this->placements[$nodeId]);
        $events = $this->events[$nodeId];
        $this->network->within($nodeId, static function () use ($nodeId, $server, $events): void {
            $coordinator = new ClusterCoordinator(new ClusterConsensusConfig($nodeId, [$nodeId], 1, 1000, 1000, 100), $server, $events);
            Closure::bind(static function () use ($server, $coordinator): void {
                $server->coordinator = $coordinator;
            }, null, PeerServer::class)();
            Hilos::$cluster->registerLeadership($coordinator);
            Hilos::$cluster->registerMembershipObserver($events);
        });
    }

    /**
     * Adds a node that takes orders and reads who leads from its masters.
     *
     * @param string $nodeId Node to add
     * @param list<string> $capabilities Tags it advertises
     */
    private function slave(string $nodeId, array $capabilities = []): void
    {
        $this->node($nodeId, NodeRole::Slave, $capabilities);
    }

    /**
     * @param string $nodeId Node to add, with a directory of its own for its log and its placement mode
     * @param NodeRole $role Role it announces
     * @param list<string> $capabilities Tags it advertises
     */
    private function node(string $nodeId, NodeRole $role, array $capabilities): void
    {
        $directory = $this->root . '/' . $nodeId;
        mkdir($directory, recursive: true);
        file_put_contents($directory . '/daemon.log', '');
        $this->network->addNode($nodeId, $role, $capabilities, logFile: $directory . '/daemon.log', stateDirectory: $directory);
        $this->host($nodeId);
    }

    /** @param string $nodeId Node that takes part in placement from now on, in its current incarnation */
    private function host(string $nodeId): void
    {
        $server = $this->network->server($nodeId);
        $executor = new NativePlacementExecutor();
        $placement = new ClusterPlacement($nodeId, $server, $executor);
        $this->network->within($nodeId, static function () use ($server, $placement): void {
            Closure::bind(static function () use ($server, $placement): void {
                $server->placement = $placement;
                if ($server->localIdentity->role === NodeRole::Slave) {
                    $server->membershipLeadership = new MembershipLeadership();
                    Hilos::$cluster->registerLeadership($server->membershipLeadership);
                }
            }, null, PeerServer::class)();
            Hilos::$cluster->registerPlacement($placement);
            $server->registerHostedAgentsTopic($placement, rejoinStops: true);
            $server->registerPlacementViewTopic($placement);
        });
        $this->executors[$nodeId] = $executor;
        $this->placements[$nodeId] = $placement;
    }

    /**
     * @param string $nodeId Master whose election comes due; 'b' wins a later term than 'a'
     */
    private function elect(string $nodeId): void
    {
        $this->network->within($nodeId, static function () use ($nodeId): void {
            $coordinator = Hilos::$cluster->leadership();
            self::assertInstanceOf(ClusterCoordinator::class, $coordinator);
            if ($nodeId === 'b') {
                $coordinator->noteTermSeen(1, 'a');
            }
            $coordinator->tick(1000.0);
            $coordinator->tick(1002.0);
            self::assertSame($nodeId, $coordinator->leaderId());
        });
        $this->network->run();
    }

    /**
     * One pass of the leader's placement, and the delivery of what it sent.
     *
     * @param string $nodeId Master whose placement to advance
     * @param ?float $now Time of the pass, the present moment by default
     */
    private function pass(string $nodeId, ?float $now = null): void
    {
        $placement = $this->placements[$nodeId];
        $this->network->within($nodeId, static fn () => $placement->tick($now ?? self::now()));
        $this->network->run();
    }

    /**
     * The one request for an agent, and the delivery of what it sent.
     *
     * @param string $leader Master that places
     * @param string $index Index of the 'render' agent
     * @return ?string Node the leader chose, null when the agent waits
     */
    private function place(string $leader, string $index): ?string
    {
        $placement = $this->placements[$leader];
        $chosen = $this->network->within($leader, static fn (): ?string => $placement->placeAgentOnBestNode('render', $index));
        $this->network->run();

        return $chosen;
    }

    /**
     * Changes the mode of a node by a command to the leader, which must be answered once and applied.
     *
     * @param string $leader Master the command is given to
     * @param NodePlacementMode $mode Mode the node is to be in
     * @param string $nodeId Node whose mode to change
     */
    private function change(string $leader, NodePlacementMode $mode, string $nodeId = 's'): void
    {
        $told = [];
        $this->command($leader, $mode, $nodeId, $told);
        $this->network->run();
        self::assertCount(1, $told);
        self::assertSame(NodePlacementModeResult::Applied, $told[0]->result);
        self::assertSame($mode, $told[0]->mode);
        self::assertTrue($told[0]->confirmed);
    }

    /**
     * @param string $leader Master the command is given to
     * @param NodePlacementMode $mode Mode the node is to be in
     * @param string $nodeId Node whose mode to change
     * @param list<NodePlacementModeOutcome> $told Receives every answer of the command
     */
    private function command(string $leader, NodePlacementMode $mode, string $nodeId, array &$told): void
    {
        $server = $this->network->server($leader);
        $this->network->within($leader, static function () use ($leader, $server, $mode, $nodeId, &$told): void {
            if (Hilos::$cluster->placementModeControl() === null) {
                Hilos::$cluster->registerPlacementModeControl(new NodePlacementModeControl($leader, $server));
            }
            Hilos::$cluster->placementModeControl()->change($nodeId, $mode, static function (NodePlacementModeOutcome $outcome) use (&$told): void {
                $told[] = $outcome;
            });
        });
    }

    /**
     * A node states its mode the way it does after a change, and the statement is delivered.
     *
     * @param string $nodeId Node that states
     * @param NodePlacementMode $mode Mode it states
     * @param int $revision Revision it states
     */
    private function state(string $nodeId, NodePlacementMode $mode, int $revision): void
    {
        $topic = new ReflectionProperty(PeerServer::class, 'membershipTopic')->getValue($this->network->server($nodeId));
        self::assertInstanceOf(MembershipTopic::class, $topic);
        $this->network->within($nodeId, static fn () => $topic->publishPlacement($mode, $revision));
        $this->network->run();
    }

    /**
     * @param string $master Master to ask
     * @param string $nodeId Node to ask about
     * @return NodePlacementReading What placement on that master reads
     */
    private function reading(string $master, string $nodeId): NodePlacementReading
    {
        $server = $this->network->server($master);

        return $this->network->within($master, static fn (): NodePlacementReading => $server->nodePlacementReading($nodeId));
    }

    /**
     * @param string $leader Master whose registry to read
     * @param string $index Index of the 'render' agent
     * @return PlacementRecord Its record there
     */
    private function record(string $leader, string $index): PlacementRecord
    {
        $record = $this->placements[$leader]->registry()->get('render:' . $index);
        self::assertNotNull($record);

        return $record;
    }

    /**
     * @param PlacementRecord $record Record to read
     * @return list<array{?string, PlacementRefusalCode}> Node and code of each refusal it carries
     */
    private function refusals(PlacementRecord $record): array
    {
        return array_map(static fn (PlacementRefusal $refusal): array => [$refusal->nodeId, $refusal->reasonCode], $record->refusals);
    }

    /**
     * @param string $leader Master whose registry to read
     * @param string $index Index of the 'render' agent
     * @param string $nodeId Node it must be running on
     */
    private function assertRuns(string $leader, string $index, string $nodeId): void
    {
        $record = $this->record($leader, $index);
        self::assertSame(PlacementState::Started, $record->state);
        self::assertSame($nodeId, $record->nodeId);
        self::assertContains(['render', $index], $this->executors[$nodeId]->executed);
    }

    /**
     * @param string $leader Master whose log to read
     * @param string $index Index of the 'render' agent
     * @return list<string> Trigger of every retry of the agent, in order
     */
    private function retries(string $leader, string $index): array
    {
        preg_match_all("/Placement retry: 'render:{$index}' trigger=(\\w+)\n/", $this->writtenLog($leader), $matches);

        return $matches[1];
    }

    /**
     * @param string $leader Master whose log to read
     * @param string $index Index of the 'render' agent
     * @return int How many times the agent was written down as waiting
     */
    private function waitingLines(string $leader, string $index): int
    {
        return substr_count($this->writtenLog($leader), "Placement waiting: 'render:{$index}'");
    }

    /**
     * @param string $nodeId Node of the network
     * @return string Everything it wrote to its daemon log so far
     */
    private function writtenLog(string $nodeId): string
    {
        return (string)file_get_contents($this->root . '/' . $nodeId . '/daemon.log');
    }

    /** @return float The clock placement keeps its deadlines on */
    private static function now(): float
    {
        return hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
    }
}

/** Hands placement what the daemon hands it, on the daemon's clock, and remembers what the peer server reported. */
final class PlacementEvents implements LeadershipObserver, MembershipObserver
{
    /** @var list<string> Joins, departures and stated modes, in the order reported */
    public array $heard = [];

    /** @var ?Closure(): void Runs inside the report of a join, before placement hears of it */
    public ?Closure $onJoined = null;

    public function __construct(private readonly ClusterPlacement $placement)
    {
    }

    public function onBecameLeader(int $term): void
    {
        $this->placement->onBecameLeader(self::now(), $term);
    }

    public function onLostLeadership(int $term): void
    {
        $this->placement->onLostLeadership();
    }

    public function onQuorumGained(): void
    {
    }

    public function onQuorumLost(): void
    {
    }

    /** @param ClusterNode $node Node that joined */
    public function onNodeJoined(ClusterNode $node): void
    {
        $this->heard[] = 'joined ' . $node->nodeId;
        $this->onJoined?->__invoke();
        $this->placement->noteNodeOnline($node->nodeId, self::now());
    }

    /** @param ClusterNode $node Node that left */
    public function onNodeLeft(ClusterNode $node): void
    {
        $this->heard[] = 'left ' . $node->nodeId;
        $this->placement->noteNodeOffline($node->nodeId, self::now());
    }

    /** @param ClusterNode $node Record whose placement mode or its confirmation changed */
    public function onNodeRecordChanged(ClusterNode $node): void
    {
        $this->heard[] = $node->nodeId . ' ' . ($node->placementConfirmed() ? $node->placementMode->value : 'unconfirmed');
    }

    /** @return float The clock the daemon reads for placement */
    private static function now(): float
    {
        return hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
    }
}
