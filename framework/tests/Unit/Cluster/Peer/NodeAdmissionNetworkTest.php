<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\Admission\NodeAdmissionOutcome;
use Hilos\Cluster\Admission\NodeAdmissionRefusal;
use Hilos\Cluster\Admission\NodeAdmissionResult;
use Hilos\Cluster\Admission\NodeWorkReadiness;
use Hilos\Cluster\ClusterNode;
use Hilos\Cluster\ClusterRegistry;
use Hilos\Cluster\Consensus\ClusterConsensusConfig;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\NullLeadershipObserver;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerWelcomeDTO;
use Hilos\Cluster\Peer\PeerAddress;
use Hilos\Cluster\Peer\PeerCleanup;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerMarkers;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Topic\MembershipChange;
use Hilos\Cluster\Peer\Topic\MembershipLeaving;
use Hilos\Cluster\Placement\NodePlacementModeStore;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Hilos;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Prepared nodes come into a running cluster, and its leader answers for each of them, over real peer servers.
 *
 * Masters 'm1' and 'm2' are the whole master set, and 'm1' leads. A scenario brings the newcomers itself. No node
 * here advertises an address, so none dials another by itself: the scenario lays every link, the ones to nodes
 * learned of from gossip too.
 */
final class NodeAdmissionNetworkTest extends TestCase
{
    /** Masters with a vote, a quorum of which is both */
    private const array VOTERS = ['m1', 'm2'];

    /** Database marker of another cluster */
    private const string FOREIGN_MARKER = 'ffffffffffffffffffffffffffffffff';

    private ScriptedPeerNetwork $network;

    /** Link between the two masters */
    private ScriptedPeerPipe $masters;

    private ?EventLoop $loop = null;

    /** State directory of the node that comes back blocked, once a scenario needs one */
    private string $directory = '';

    protected function setUp(): void
    {
        $this->network = new ScriptedPeerNetwork();
        foreach (self::VOTERS as $nodeId) {
            $this->addMaster($nodeId);
        }
        $this->masters = $this->network->link('m2', 'm1');
        $this->network->run();
        $this->network->within('m1', static function (): void {
            $coordinator = Hilos::$cluster->leadership();
            self::assertInstanceOf(ClusterCoordinator::class, $coordinator);
            $coordinator->tick(1000.0);
            $coordinator->tick(1002.0);
        });
        $this->network->run();
        self::assertTrue($this->leadership('m1')->amLeader());
    }

    protected function tearDown(): void
    {
        if ($this->loop !== null) {
            $server = $this->network->server('m1');
            $this->network->within('m1', static fn () => $server->detachEventLoop());
            $this->loop->close();
        }
        $this->network->close();
        if ($this->directory !== '') {
            array_map(unlink(...), glob($this->directory . '/*') ?: []);
            rmdir($this->directory);
        }
    }

    public function testAPreparedSlaveAndAMasterWithoutAVoteComeInWhileTheOthersKeepRunning(): void
    {
        $this->network->addNode('s1', NodeRole::Slave, ['slots=4']);
        $this->addMaster('m3');
        $this->network->link('s1', 'm1');
        $this->network->link('m3', 'm1');
        $this->network->run();

        self::assertEquals($this->accepted('s1', NodeAdmissionResult::Admitted, NodeWorkReadiness::Ready), $this->admit('s1'));
        self::assertEquals(
            $this->accepted('m3', NodeAdmissionResult::Admitted, NodeWorkReadiness::NoDeclaredCapacity, NodeRole::Master), $this->admit('m3'),
        );
        self::assertSame(['m1' => true, 'm2' => true, 'm3' => false, 's1' => false], $this->seenBy('m2'), 'The leader told its neighbor of them');

        $this->network->link('s1', 'm2');
        $this->network->link('m3', 'm2');
        $this->network->link('m3', 's1');
        $this->network->run();

        foreach (['m1', 'm2', 'm3', 's1'] as $nodeId) {
            self::assertSame(['m1' => true, 'm2' => true, 'm3' => true, 's1' => true], $this->seenBy($nodeId));
        }
        foreach (['m1' => 'm2', 'm2' => 'm1'] as $nodeId => $neighbor) {
            self::assertSame([], $this->network->membership($nodeId)->left);
            self::assertNull($this->record($nodeId, $neighbor)->previousStart, 'The masters met once and never restarted');
        }
        self::assertTrue($this->leadership('m1')->amLeader());
        self::assertSame(1, $this->leadership('m1')->term(), 'Nobody asked for another election');
        self::assertFalse($this->leadership('m3')->hasVote());
        $this->network->within('m1', fn () => $this->leadership('m1')->tick(1003.0));
        $this->network->run();
        self::assertSame('m1', $this->leadership('m3')->leaderId());
    }

    /** The master without a vote was heard last, and still the leader hands over to the one that can win. */
    public function testALeavingLeaderNamesTheFollowerWithAVoteAndNotTheNewcomer(): void
    {
        $this->addMaster('m3');
        $links = ['m2' => $this->masters, 'm3' => $this->network->link('m3', 'm1')];
        $this->network->link('m3', 'm2');
        $this->network->run();
        self::assertTrue($this->admit('m3')->isAccepted());
        self::assertGreaterThan($this->record('m1', 'm2')->lastSeen, $this->record('m1', 'm3')->lastSeen);

        $this->network->within('m1', $this->network->server('m1')->prepareShutdown(...));
        $this->network->run();

        foreach ($links as $nodeId => $link) {
            $leaving = [];
            foreach (array_map(PeerDTO::fromWire(...), $link->deliveredFrames('m1')) as $frame) {
                if ($frame instanceof PeerTopicChangeDTO && $frame->change instanceof MembershipChange
                    && $frame->change->value instanceof MembershipLeaving) {
                    $leaving[] = $frame->change->value->successor;
                }
            }
            self::assertSame(['m2'], $leaving, "What {$nodeId} was told");
        }
    }

    public function testABlockedNodeThatRestartsRejoinsWithItsNewRunAndStaysBlocked(): void
    {
        $this->directory = (string)tempnam(sys_get_temp_dir(), 'hilos-node-admission');
        unlink($this->directory);
        mkdir($this->directory);
        file_put_contents($this->directory . '/' . NodePlacementModeStore::FILE_NAME, '{"version":1,"mode":"blocked","revision":3}');
        $this->network->addNode('s1', NodeRole::Slave, ['slots=4'], stateDirectory: $this->directory);
        $this->network->link('s1', 'm1');
        $this->network->run();
        $first = $this->admit('s1');
        self::assertEquals($this->accepted('s1', NodeAdmissionResult::Admitted, NodeWorkReadiness::PlacementBlocked), $first);
        self::assertEquals($this->accepted('s1', NodeAdmissionResult::AlreadyAdmitted, NodeWorkReadiness::PlacementBlocked), $this->admit('s1'));

        $this->network->restart('s1');
        $this->network->link('s1', 'm1');
        $this->network->run();

        $second = $this->admit('s1');
        self::assertEquals($this->accepted('s1', NodeAdmissionResult::Rejoined, NodeWorkReadiness::PlacementBlocked), $second);
        self::assertNotSame($first->acceptedStart, $second->acceptedStart);
        self::assertSame($first->acceptedStart, $this->record('m1', 's1')->previousStart);
        $snapshot = $this->registry('m1')->snapshot();
        self::assertSame(['m1', 'm2', 's1'], array_map(static fn (ClusterNode $node): string => $node->nodeId, $snapshot));
    }

    public function testANodeOfAnotherClusterIsRefusedWithItsReasonUntilItComesInWithTheRightMarkers(): void
    {
        $foreign = new PeerMarkers([PeerMarkers::DATABASE => self::FOREIGN_MARKER], [PeerMarkers::DATABASE => 'another database']);
        $this->network->addNode('s1', NodeRole::Slave, markers: $foreign);
        self::assertEquals($this->refused('s1', NodeAdmissionRefusal::UnknownNode), $this->admit('s1'));

        $this->network->link('s1', 'm1');
        $this->network->run();
        self::assertEquals(
            $this->refused(
                's1',
                NodeAdmissionRefusal::HandshakeRefused,
                "Peer handshake from node 's1' names database marker '" . self::FOREIGN_MARKER . "', but this node reads '"
                . PeerTestMarkers::DATABASE_MARKER . "' from " . PeerTestMarkers::DATABASE_PLACE . ': the two nodes do not read one database',
            ),
            $this->admit('s1'),
        );
        self::assertEquals($this->refused('s2', NodeAdmissionRefusal::UnknownNode), $this->admit('s2'), 'Nobody refused another name');

        $this->network->restart('s1', markers: PeerTestMarkers::shared());
        $pipe = $this->network->link('s1', 'm1');
        $this->network->run();
        self::assertEquals($this->accepted('s1', NodeAdmissionResult::Admitted, NodeWorkReadiness::NoDeclaredCapacity), $this->admit('s1'));

        $pipe->cut();
        $this->network->run();
        self::assertTrue($this->registry('m1')->isOnline('s1'), 'Its session waits for the node to return');
        $offline = $this->refused('s1', NodeAdmissionRefusal::NodeOffline, name: 'Node s1', role: NodeRole::Slave);
        self::assertEquals($offline, $this->admit('s1'), 'The old reason went with the handshake that succeeded');
        $this->network->outlast('m1', 's1');
        self::assertEquals($offline, $this->admit('s1'));
    }

    /** The leader dials the newcomer while the newcomer dials the leader; the smaller id keeps the link it dialed. */
    public function testACounterDialIsPendingThenWaitsForTheModeAndThenIsReady(): void
    {
        $this->network->addNode('d1', NodeRole::Slave, ['slots=1']);
        $own = $this->network->link('m1', 'd1');
        $own->hold('m1');
        $this->network->run();
        $pending = new NodeAdmissionOutcome('d1', NodeAdmissionResult::Pending, null, null, null, null, null, false, null);
        self::assertEquals($pending, $this->admit('d1'), 'The hello of the leader is on its way');

        $counter = $this->network->link('d1', 'm1');
        $this->turn('d1', 'm1');
        $counter->hold('d1');
        $this->network->run();
        $first = $this->admit('d1');
        self::assertEquals(
            $this->accepted('d1', NodeAdmissionResult::Admitted, NodeWorkReadiness::WaitingPlacementMode), $first, 'No word of its mode yet',
        );

        $counter->release('d1');
        $own->release('m1');
        $this->network->run();
        self::assertEquals($this->accepted('d1', NodeAdmissionResult::AlreadyAdmitted, NodeWorkReadiness::Ready), $this->admit('d1'));

        $this->network->restart('d1');
        $this->network->link('d1', 'm1');
        $this->network->run();
        $start = $this->network->server('d1')->localStart();
        self::assertFalse($first->matchesAccepted('d1', $start), 'A late answer accepts the run that is gone');
        self::assertTrue($this->admit('d1')->matchesAccepted('d1', $start));
    }

    /** The leader still owes the node a freeze picture on its loop, and that holds the handshake back past a cut of the link. */
    public function testASessionThatIsNotHandedOverYetIsPending(): void
    {
        $this->loop = new EventLoop();
        $loop = $this->loop;
        $server = $this->network->server('m1');
        $this->network->within('m1', static fn () => $server->attachEventLoop($loop));
        $this->network->addNode('s1', NodeRole::Slave);
        $pipe = $this->network->link('s1', 'm1');
        $this->network->run();
        self::assertFalse($this->registry('m1')->isOnline('s1'));
        self::assertSame(NodeAdmissionResult::Pending, $this->admit('s1')->result);

        $this->network->within('m1', $this->endpoint($pipe, 'm1')->close(...));
        self::assertNotNull($server->placementModeSession('s1'), 'The session waits for the node to return');
        self::assertSame(NodeAdmissionResult::Pending, $this->admit('s1')->result);

        $this->network->link('s1', 'm1');
        $this->network->run();
        for ($turn = 0; $turn < 32 && !$this->registry('m1')->isOnline('s1'); ++$turn) {
            $this->network->within('m1', $loop->tick(...));
        }
        self::assertSame(NodeAdmissionResult::Admitted, $this->admit('s1')->result);
    }

    /**
     * A new run waits until every link of the previous one is closed, and that takes the leader more than one turn.
     * The leader accepts neither run meanwhile, whatever happens to the link of the new one.
     *
     * @param bool $lost Whether the link of the new run closes during that wait
     */
    #[TestWith([false], 'the new run stays')]
    #[TestWith([true], 'the new run loses its link')]
    public function testANewRunIsPendingWhileTheLinksOfThePreviousOneClose(bool $lost): void
    {
        $this->network->addNode('s1', NodeRole::Slave);
        $this->network->link('s1', 'm1');
        $this->network->run();
        $first = $this->admit('s1');
        for ($link = 0; $link <= PeerCleanup::STEPS_PER_TURN; ++$link) {
            $this->network->settleResumeBeforeOldClose($this->network->link('s1', 'm1'), 's1', 'm1');
        }
        $this->network->restart('s1', silently: true);
        self::assertSame($first->acceptedStart, $this->admit('s1')->acceptedStart, 'Nobody heard of the restart yet');

        $fresh = $this->network->link('s1', 'm1');
        $this->turn('s1', 'm1');
        self::assertSame(NodeAdmissionResult::Pending, $this->admit('s1')->result);

        if ($lost) {
            $this->network->within('m1', $this->endpoint($fresh, 'm1')->close(...));
            self::assertSame(NodeAdmissionResult::Pending, $this->admit('s1')->result);
        }
        $this->network->run();
        self::assertEquals(
            $lost
                ? $this->refused('s1', NodeAdmissionRefusal::NodeOffline, name: 'Node s1', role: NodeRole::Slave)
                : $this->accepted('s1', NodeAdmissionResult::Rejoined, NodeWorkReadiness::NoDeclaredCapacity),
            $this->admit('s1'),
        );
    }

    /** The node returns on the session that lost its link: the leader has read its hello and waits for its confirmation. */
    public function testANodeThatResumesItsSessionIsPendingUntilTheLinkWorks(): void
    {
        $this->network->addNode('s1', NodeRole::Slave);
        $pipe = $this->network->link('s1', 'm1');
        $this->network->run();
        $first = $this->admit('s1');
        $pipe->cut();
        $this->network->run();
        self::assertSame(NodeAdmissionRefusal::NodeOffline, $this->admit('s1')->refusal);

        $lost = $this->network->link('s1', 'm1');
        $this->turn('s1', 'm1');
        self::assertTrue($this->registry('m1')->isOnline('s1'), 'The node never left');
        self::assertSame(NodeAdmissionResult::Pending, $this->admit('s1')->result);
        $this->network->within('m1', $this->endpoint($lost, 'm1')->markShouldClose(...));
        self::assertSame(NodeAdmissionRefusal::NodeOffline, $this->admit('s1')->refusal, 'A link that closes brings nobody in');

        $this->network->run();
        $this->network->link('s1', 'm1');
        $this->turn('s1', 'm1');
        self::assertSame(NodeAdmissionResult::Pending, $this->admit('s1')->result);
        $this->network->run();
        self::assertSame(NodeAdmissionResult::AlreadyAdmitted, $this->admit('s1')->result);
        self::assertSame($first->acceptedStart, $this->admit('s1')->acceptedStart);
    }

    /**
     * The leader dials the newcomer, its dial wins the tie-break, and the hello of the newcomer is refused for it.
     * A new name has one run, so the dial that won leads to that run and brings it in with no other attempt.
     */
    public function testANewNameComesInOverTheDialOfTheLeaderThatItsOwnHelloLostTo(): void
    {
        $this->network->addNode('node-d', NodeRole::Slave);
        $own = $this->network->link('m1', 'node-d');
        $own->hold('node-d');
        $this->network->run();

        $counter = $this->network->link('node-d', 'm1');
        $this->network->run();
        self::assertFalse($this->welcome($counter, 'm1')->keepNew);
        self::assertSame(NodeAdmissionResult::Pending, $this->admit('node-d')->result);

        $own->release('node-d');
        $this->network->run();
        self::assertTrue($this->welcome($own, 'node-d')->keepNew);
        self::assertEquals($this->accepted('node-d', NodeAdmissionResult::Admitted, NodeWorkReadiness::NoDeclaredCapacity), $this->admit('node-d'));
    }

    /**
     * The same tie-break on a known name: the leader still dials the run that is gone, and cannot tell its silence from
     * that of the new run. The hello of the new run is refused until that dial ends, and the leader accepts neither run.
     */
    public function testARestartedNodeIsPendingWhileTheLeaderStillDialsItsPreviousRun(): void
    {
        $this->addMaster('m3');
        $working = $this->network->link('m3', 'm1');
        $this->network->run();
        $first = $this->admit('m3');
        self::assertEquals($this->accepted('m3', NodeAdmissionResult::Admitted, NodeWorkReadiness::NoDeclaredCapacity, NodeRole::Master), $first);

        $working->cut();
        $this->network->run();
        $stale = $this->network->link('m1', 'm3');
        $stale->hold('m3');
        $this->network->run();
        $this->network->restart('m3', silently: true);
        $this->registerCoordinator('m3');
        $counter = $this->network->link('m3', 'm1');
        $this->network->run();
        self::assertFalse($this->welcome($counter, 'm1')->keepNew);
        self::assertSame($first->acceptedStart, $this->record('m1', 'm3')->start, 'The registry knows the previous run alone');
        self::assertEquals(
            new NodeAdmissionOutcome('m3', NodeAdmissionResult::Pending, null, null, 'Node m3', NodeRole::Master, null, false, null),
            $this->admit('m3'),
        );

        $stale->cut();
        $this->network->run();
        self::assertSame(NodeAdmissionRefusal::NodeOffline, $this->admit('m3')->refusal, 'The refused hello is not taken up again');

        $fresh = $this->network->link('m3', 'm1');
        $this->network->run();
        self::assertTrue($this->welcome($fresh, 'm1')->keepNew);
        $second = $this->admit('m3');
        self::assertEquals($this->accepted('m3', NodeAdmissionResult::Rejoined, NodeWorkReadiness::NoDeclaredCapacity, NodeRole::Master), $second);
        self::assertNotSame($first->acceptedStart, $second->acceptedStart);
        self::assertSame($first->acceptedStart, $this->record('m1', 'm3')->previousStart);
    }

    public function testTheServerRemembersTheLastRefusalOfTheLast64Names(): void
    {
        $server = $this->network->server('m1');
        $server->recordHandshakeRefusal('n0', 'first');
        $server->recordHandshakeRefusal('n1', 'first');
        $server->recordHandshakeRefusal('n0', 'second');
        for ($number = 2; $number < 64; ++$number) {
            $server->recordHandshakeRefusal('n' . $number, 'first');
        }
        self::assertSame('first', $server->lastHandshakeRefusal('n1'), 'All 64 names fit');

        $server->recordHandshakeRefusal('n64', 'first');

        self::assertNull($server->lastHandshakeRefusal('n1'), 'The name refused longest ago gave its place up');
        self::assertSame('second', $server->lastHandshakeRefusal('n0'), 'A repeated refusal is a later one');
        self::assertSame('first', $server->lastHandshakeRefusal('n64'));
    }

    /** A seed is known by its address before any link named it, and by its name after the first one did. */
    public function testTheStartupConfigurationKnowsVotersSeedsAndTheNodeItself(): void
    {
        $seed = new PeerAddress('10.0.0.5', 9000);
        $this->network->addNode('s1', NodeRole::Slave);
        $this->network->addNode('s2', NodeRole::Slave);
        $this->network->link('m1', 's1', seedAddress: $seed);
        $this->network->link('s2', 'm1');
        $this->network->run();
        self::assertSame(NodeAdmissionResult::AlreadyAdmitted, $this->admit('m1')->result);
        self::assertSame(NodeAdmissionResult::AlreadyAdmitted, $this->admit('m2')->result);
        self::assertTrue($this->admit('m2')->hasVote);
        self::assertSame(NodeAdmissionResult::AlreadyAdmitted, $this->admit('s1')->result);
        self::assertSame(NodeAdmissionResult::Admitted, $this->admit('s2')->result);
        self::assertTrue($this->network->server('s2')->isStartupKnownNode('s2'), 'A slave has no master set to name it');
        self::assertTrue($this->network->server('s2')->hasActiveRoute('s2'), 'Nor does it need a link to itself');

        $this->network->within('m1', static function () use ($seed): void {
            $server = new PeerServer(
                '127.0.0.1', 0, Hilos::$cluster->identity(), [$seed], PeerTestTls::unread(), PeerTestMarkers::shared(),
            );
            $registry = Hilos::$cluster->registry();
            $registry->mergeMembership(NodeIdentity::of('s3', 'Node s3', NodeRole::Slave, [], new PeerAddress('10.0.0.5', 9000)), 1.0);
            $registry->mergeMembership(NodeIdentity::of('s4', 'Node s4', NodeRole::Slave, [], new PeerAddress('10.0.0.5', 9001)), 1.0);
            self::assertTrue($server->isStartupKnownNode('s3'));
            self::assertFalse($server->isStartupKnownNode('s4'));
        });
    }

    /**
     * Brings up a master that counts the quorum over the master set, whether the set names it or not.
     *
     * @param string $nodeId Id of the master
     */
    private function addMaster(string $nodeId): void
    {
        $this->network->addNode($nodeId);
        $this->registerCoordinator($nodeId);
    }

    /** @param string $nodeId Master whose present run gets its consensus: a restart leaves the one before behind */
    private function registerCoordinator(string $nodeId): void
    {
        $server = $this->network->server($nodeId);
        $this->network->within($nodeId, static function () use ($nodeId, $server): void {
            $coordinator = new ClusterCoordinator(
                new ClusterConsensusConfig($nodeId, self::VOTERS, 2, 1000, 1000, 100), $server, new NullLeadershipObserver(),
            );
            Closure::bind(static function () use ($server, $coordinator): void {
                $server->coordinator = $coordinator;
            }, null, PeerServer::class)();
            Hilos::$cluster->registerLeadership($coordinator);
        });
    }

    /** @param string ...$nodeIds Nodes that take one turn each, in this order */
    private function turn(string ...$nodeIds): void
    {
        foreach ($nodeIds as $nodeId) {
            $server = $this->network->server($nodeId);
            $this->network->within($nodeId, static fn () => $server->onTick());
        }
    }

    /**
     * @param ScriptedPeerPipe $pipe Connection to look at
     * @param string $nodeId Node at one of its ends
     * @return PeerLink Link of that node on the connection
     */
    private function endpoint(ScriptedPeerPipe $pipe, string $nodeId): PeerLink
    {
        $link = array_find($this->network->server($nodeId)->getClients(), static fn ($link): bool => $link->getSocket() === $pipe->endFor($nodeId));
        self::assertInstanceOf(PeerLink::class, $link);

        return $link;
    }

    /**
     * @param ScriptedPeerPipe $pipe Connection whose dialer has read the answer to its hello
     * @param string $acceptor Node that accepted the connection
     * @return PeerWelcomeDTO That answer, with the verdict on the link
     */
    private function welcome(ScriptedPeerPipe $pipe, string $acceptor): PeerWelcomeDTO
    {
        $welcome = PeerDTO::fromWire($pipe->deliveredFrames($acceptor)[0]);
        self::assertInstanceOf(PeerWelcomeDTO::class, $welcome);

        return $welcome;
    }

    /**
     * @param string $nodeId Node to admit
     * @return NodeAdmissionOutcome Answer of master 'm1'
     */
    private function admit(string $nodeId): NodeAdmissionOutcome
    {
        return $this->network->within('m1', static fn (): NodeAdmissionOutcome => Hilos::$cluster->nodeAdmissionControl()->admit($nodeId));
    }

    /**
     * @param string $nodeId Node without a vote that is accepted with its present run
     * @param NodeAdmissionResult $result How it is accepted
     * @param NodeWorkReadiness $readiness What the leader says of placed work on it
     * @param NodeRole $role Role it announced
     * @return NodeAdmissionOutcome The whole answer
     */
    private function accepted(
        string $nodeId, NodeAdmissionResult $result, NodeWorkReadiness $readiness, NodeRole $role = NodeRole::Slave,
    ): NodeAdmissionOutcome {
        return new NodeAdmissionOutcome(
            $nodeId, $result, null, null, 'Node ' . $nodeId, $role, $this->network->server($nodeId)->localStart(), false, $readiness,
        );
    }

    /**
     * @param string $nodeId Node without a vote that is refused
     * @param NodeAdmissionRefusal $refusal Why it is refused
     * @param ?string $detail Reason of its refused handshake
     * @param ?string $name Name the leader knows of it
     * @param ?NodeRole $role Role the leader knows of it
     * @return NodeAdmissionOutcome The whole answer
     */
    private function refused(
        string $nodeId, NodeAdmissionRefusal $refusal, ?string $detail = null, ?string $name = null, ?NodeRole $role = null,
    ): NodeAdmissionOutcome {
        return new NodeAdmissionOutcome($nodeId, NodeAdmissionResult::Refused, $refusal, $detail, $name, $role, null, false, null);
    }

    /**
     * @param string $nodeId Master to ask
     * @return ClusterCoordinator Its consensus
     */
    private function leadership(string $nodeId): ClusterCoordinator
    {
        $leadership = $this->network->within($nodeId, static fn (): mixed => Hilos::$cluster->leadership());
        self::assertInstanceOf(ClusterCoordinator::class, $leadership);

        return $leadership;
    }

    /**
     * @param string $nodeId Node to ask
     * @return ClusterRegistry Its registry
     */
    private function registry(string $nodeId): ClusterRegistry
    {
        return $this->network->within($nodeId, static fn (): ClusterRegistry => Hilos::$cluster->registry());
    }

    /**
     * @param string $nodeId Node to ask
     * @param string $peerId Node to ask about
     * @return ClusterNode Record the first holds of the second
     */
    private function record(string $nodeId, string $peerId): ClusterNode
    {
        $record = $this->registry($nodeId)->node($peerId);
        self::assertNotNull($record);

        return $record;
    }

    /**
     * @param string $nodeId Node to ask
     * @return array<string, bool> Whether each node it knows is online, keyed by node id in the order of the ids
     */
    private function seenBy(string $nodeId): array
    {
        $seen = [];
        foreach ($this->registry($nodeId)->snapshot() as $node) {
            $seen[$node->nodeId] = $node->online;
        }
        ksort($seen);

        return $seen;
    }
}
