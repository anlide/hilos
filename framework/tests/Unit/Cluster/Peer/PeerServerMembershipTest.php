<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Peer\Topic\MembershipLeaving;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Closure;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\ClusterNode;
use Hilos\Cluster\Connections\ClusterClientLocation;
use Hilos\Cluster\Consensus\ClusterConsensusConfig;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\Consensus\ConsensusInspection;
use Hilos\Cluster\Consensus\VoteStage;
use Hilos\Cluster\Exception\ClusterConfigurationException;
use Hilos\Cluster\Leadership;
use Hilos\Cluster\NullLeadershipObserver;
use Hilos\Cluster\LeadershipObserver;
use Hilos\Cluster\MembershipObserver;
use Hilos\Cluster\Peer\DTO\PeerHeartbeatDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestVoteDTO;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\ReadyWork;
use ReflectionMethod;
use ReflectionProperty;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerHelloDTO;
use Hilos\Cluster\Peer\DTO\PeerResumeConfirmDTO;
use Hilos\Cluster\Peer\DTO\PeerResumeDecisionDTO;
use Hilos\Cluster\Peer\DTO\PeerHandshakeSession;
use Hilos\Cluster\Peer\DTO\PeerNodeEntry;
use Hilos\Cluster\Peer\DTO\PeerPingDTO;
use Hilos\Cluster\Peer\DTO\PeerPongDTO;
use Hilos\Cluster\Peer\DTO\PeerRtClaimEntry;
use Hilos\Cluster\Peer\DTO\PeerSessionAckDTO;
use Hilos\Cluster\Peer\DTO\PeerWelcomeDTO;
use Hilos\Cluster\Peer\PeerAddress;
use Hilos\Cluster\Peer\PeerDial;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerProtocol;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Topic\ConnectionsPicture;
use Hilos\Cluster\Peer\Topic\RtClaimsPicture;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Source\SourceChange;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Socket\SocketException;
use Hilos\Tests\Unit\DaemonManagerRtSyncPeerTestManager;
use Hilos\TruthSource\RtClusterClaimRegistry;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Random\RandomException;
use Socket;

require_once dirname(__DIR__, 2) . '/DaemonManagerRtSyncPeerTest.php';

/**
 * Unit tests that a node's liveness comes from its own link and a neighbour's gossip carries
 * membership only (HIL-338, HIL-1059).
 *
 * Three events move liveness and each one reaches the membership observer: this node's own
 * handshake (a join), the close of its last link to a node and the leave frame the node sends
 * about itself (a leave). A roster or an announcement changes what a node is made of and never
 * whether it is alive, so the observer hears gossip in one case only: a node it holds online
 * announcing its own new make-up. The first case is HIL-1034 replayed exactly - a roster that
 * named a node in the window between its link dropping and its new handshake used to put it back
 * online silently, and the handshake was then taken for no change.
 *
 * Every link here is handshaked for real over a socket pair, because the identity a handshake
 * sets is what the gossip filters ask a link about; what a case asserts on the wire is read back
 * off the far end of a pair.
 */
final class PeerServerMembershipTest extends TestCase
{
    private PeerTestSession $peerSession;

    /** @var ?EnvAccessor Previous env accessor to restore after the test */
    private ?EnvAccessor $previousEnv = null;

    /** @var ?ClusterContext Previous cluster context to restore after the test */
    private ?ClusterContext $previousCluster = null;

    /** @var list<Socket> Every socket opened for the links under test, closed together */
    private array $sockets = [];

    private ?EventLoop $nativeLoop = null;

    /** @var list<PeerServer> Native owners released before closing the fixture sockets */
    private array $nativeServers = [];

    protected function setUp(): void
    {
        $this->peerSession = new PeerTestSession();
        $this->previousEnv = isset(Hilos::$env) ? Hilos::$env : null;
        $this->previousCluster = Hilos::$cluster;

        Hilos::$env = new EnvAccessor();
        putenv('SOCKET_READ_BUFFER_SIZE=65536');
        putenv('CLUSTER_ENABLED=true');
        putenv('CLUSTER_NODE_ID=node-a');
        putenv('CLUSTER_NODE_NAME=Local node');
        putenv('CLUSTER_NODE_ROLE=master');
        // Long thresholds so no link closes or pings on its own during the test.
        putenv('CLUSTER_LINK_KEEPALIVE_INTERVAL_MS=60000');
        putenv('CLUSTER_LINK_TIMEOUT_MS=60000');

        Hilos::$cluster = new ClusterContext();
    }

    protected function tearDown(): void
    {
        foreach ($this->nativeServers as $server) {
            $server->detachEventLoop();
        }
        $this->nativeLoop?->close();
        foreach ($this->sockets as $socket) {
            socket_close($socket);
        }
        $this->sockets = [];

        Hilos::$env = $this->previousEnv;
        Hilos::$cluster = $this->previousCluster;
        foreach ([
            'SOCKET_READ_BUFFER_SIZE',
            'CLUSTER_ENABLED',
            'CLUSTER_NODE_ID',
            'CLUSTER_NODE_NAME',
            'CLUSTER_NODE_ROLE',
            'CLUSTER_LINK_KEEPALIVE_INTERVAL_MS',
            'CLUSTER_LINK_TIMEOUT_MS',
        ] as $key) {
            putenv($key);
        }

        parent::tearDown();
    }

    /**
     * @throws EnvException When a link cannot read its socket and keepalive settings
     * @throws HilosException When a frame refuses to become wire input
     * @throws RandomException When the secure random source refuses a handshake secret
     * @throws SocketException When a pair under test refuses a frame
     */
    public function testAHandshakeIsAJoinAndTheEndOfTheSessionAfterTheLastLinkClosedIsALeave(): void
    {
        $observer = $this->registerObserver();
        $server = $this->makeServer();

        [$linkB] = $this->linkTo($server, 'node-b');
        $this->assertSame(['node-b'], $observer->joined);
        $this->assertSame([], $observer->left);

        $this->closeLink($server, $linkB);
        $this->assertSame([], $observer->left, 'The session waits for the node to return');
        PeerTestSession::outlast($server, 'node-b');
        $this->assertSame(['node-b'], $observer->joined);
        $this->assertSame(['node-b'], $observer->left);
    }

    /**
     * When the working route is the one the local node dialed - the smaller id - a new accepted duplicate
     * is refused in its welcome and never becomes a second route or a departure.
     *
     * @throws EnvException When a link cannot read its socket and keepalive settings
     * @throws HilosException When a frame refuses to become wire input
     * @throws RandomException When the secure random source refuses a handshake secret
     * @throws SocketException When a pair under test refuses a frame
     */
    public function testAnAcceptedDuplicateThatLosesLeavesTheOldRouteAlone(): void
    {
        $observer = $this->registerObserver();
        $server = $this->makeServer();
        [$old, $oldFar] = $this->welcomedTo($server, 'node-b');
        $this->drain($old, $oldFar);

        [$candidate, $candidateFar] = $this->acceptedFrom($server, 'node-b');
        $this->assertNull($candidate->remoteIdentity());

        $candidateFrames = $this->framesOf($this->drain($candidate, $candidateFar));
        $this->assertCount(1, $candidateFrames);
        $this->assertInstanceOf(PeerWelcomeDTO::class, $candidateFrames[0]);
        $this->assertFalse($candidateFrames[0]->keepNew);
        $this->assertSame(['node-b'], $server->linkedNodeIds());
        $this->assertSame(['node-b'], $observer->joined);
        $this->assertSame([], $observer->left);

        $this->assertTrue($server->sendToNode('node-b', PeerSourceInterestFrames::snapshot([], [])));
        $this->assertSame([], $this->framesOf($this->drain($candidate, $candidateFar)));
        $this->assertCount(1, $this->framesOf($this->drain($old, $oldFar)));
    }

    /** A winning direction cannot retire a healthy route with a cursor beyond its handed prefix. */
    public function testAnImpossibleResumeCursorRefusesTheCandidateBeforeKeepNew(): void
    {
        $server = $this->makeServer();
        [$old, $oldFar] = $this->linkTo($server, 'node-0');
        $this->drain($old, $oldFar);
        $claim = $this->peerSession->claimFor($server, 'node-0');
        [$candidate, $far] = $this->acceptedFrom($server, 'node-0', new PeerHandshakeSession($claim->id, $claim->receivedThrough + 1));
        $frames = $this->framesOf($this->drain($candidate, $far));
        self::assertCount(1, $frames);
        self::assertInstanceOf(PeerWelcomeDTO::class, $frames[0]);
        self::assertFalse($frames[0]->keepNew);
        $this->closeLink($server, $candidate);
        self::assertSame($claim->id, $server->sessionClaimFor('node-0')->id);
        self::assertTrue($server->sendToNode('node-0', new PeerPingDTO('still-active')));
        self::assertEquals([new PeerPingDTO('still-active')], $this->framesOf($this->drain($old, $oldFar)));
    }

    /**
     * When the remote node's dial wins, what the old route still held is dropped and the session
     * sends it again on the new route, which carries every later frame. Closing the old route is not a leave.
     *
     * @throws EnvException When a link cannot read its socket and keepalive settings
     * @throws HilosException When a frame refuses to become wire input
     * @throws RandomException When the secure random source refuses a handshake secret
     * @throws SocketException When a pair under test refuses a frame
     */
    public function testAnAcceptedDuplicateThatWinsReplacesTheOldRoute(): void
    {
        $observer = $this->registerObserver();
        $server = $this->makeServer();
        PeerSourceInterestFrames::publish($server, ['readRt'], ['readDb']);
        [$old, $oldFar] = $this->linkTo($server, 'node-0');
        $this->drain($old, $oldFar);
        $server->onTopicSnapshotReceived($old, PeerSourceInterestFrames::snapshot(['unitRows'], []));
        $this->drain($old, $oldFar);

        $this->assertTrue($server->sendToNode('node-0', PeerSourceInterestFrames::snapshot([], [])));
        [$candidate, $candidateFar] = $this->acceptedFrom($server, 'node-0');
        $this->assertTrue($server->sendToNode('node-0', PeerSourceInterestFrames::snapshot([], [])));

        $oldFrames = $this->framesOf($this->drain($old, $oldFar));
        $newFrames = $this->framesOf($this->drain($candidate, $candidateFar));
        $this->assertSame([], $oldFrames, 'The replaced route writes nothing more');
        $this->assertTrue($old->isReplaced());
        $this->assertFalse($old->shouldClose(), 'The acceptor waits for the dialer to close the old route');
        $this->assertEquals(PeerSourceInterestFrames::snapshot([], []), $newFrames[0],
            'The old route\'s frame was queued after the candidate claimed its prefix, and the session sends it again');
        $this->assertEquals(PeerSourceInterestFrames::snapshot([], []), $newFrames[1]);
        $this->assertCount(2, $newFrames, 'An online duplicate replays the original frames and sends the later one');
        $this->assertSame([], array_filter($newFrames, static fn(PeerDTO $frame): bool =>
            $frame instanceof PeerTopicSnapshotDTO && $frame->topic === PeerTopicName::Membership));

        $this->closeLink($server, $old);
        $this->assertSame(['node-0'], $server->linkedNodeIds());
        $this->assertSame(['node-0'], $observer->joined);
        $this->assertSame([], $observer->left);
        $online = array_values(array_filter(
            Hilos::$cluster->registry()->snapshot(),
            static fn(ClusterNode $node): bool => $node->nodeId === 'node-0',
        ));
        $this->assertTrue($online[0]->online);
        $server->broadcastToNodesHolding(
            PeerSourceInterestFrames::snapshot([], []),
            SourceChange::KIND_RT,
            'unitRows',
        );
        $this->assertCount(1, $this->framesOf($this->drain($candidate, $candidateFar)));

        $this->closeLink($server, $candidate);
        $this->assertSame([], $observer->left);
        PeerTestSession::outlast($server, 'node-0');
        $this->assertSame(['node-0'], $observer->left);
    }

    /**
     * The peer's dial is the smaller id's, so its hello replaces the old generation's still-open
     * socket after its leave. The new handshake must restore membership.
     *
     * @throws EnvException When a link cannot read its socket and keepalive settings
     * @throws HilosException When a frame refuses to become wire input
     * @throws RandomException When the secure random source refuses a handshake secret
     * @throws SocketException When a pair under test refuses a frame
     */
    public function testANewGenerationReplacingALeavingLinkRestoresMembership(): void
    {
        $this->assertLeavingLinkReplacementRestoresMembership(false);
    }

    /**
     * The dialing side must restore the same first-entry transfers when its welcome keeps the new link
     * before the leaving generation's queued EOF is read.
     *
     * @throws EnvException When a link cannot read its socket and keepalive settings
     * @throws HilosException When a frame refuses to become wire input
     * @throws RandomException When the secure random source refuses a handshake secret
     * @throws SocketException When a pair under test refuses a frame
     */
    public function testADialedReplacementOfALeavingLinkRestoresMembership(): void
    {
        $this->assertLeavingLinkReplacementRestoresMembership(true);
    }

    /**
     * A candidate refused by the duplicate tie-break cannot undo a real graceful leave.
     *
     * @throws EnvException When a link cannot read its socket and keepalive settings
     * @throws HilosException When a frame refuses to become wire input
     * @throws RandomException When the secure random source refuses a handshake secret
     * @throws SocketException When a pair under test refuses a frame
     */
    public function testALosingDuplicateDoesNotReviveALeavingNode(): void
    {
        $observer = $this->registerObserver();
        $server = $this->makeServer();
        PeerSourceInterestFrames::publish($server, ['readRt'], ['readDb']);
        [$old, $oldFar] = $this->welcomedTo($server, 'node-b');
        $this->drain($old, $oldFar);
        $this->feed($old, $oldFar, PeerTestMembership::snapshot(master: 'node-b'), PeerTestMembership::change(2, new MembershipLeaving(null)));

        [$candidate, $candidateFar] = $this->acceptedFrom($server, 'node-b');
        $candidateFrames = $this->framesOf($this->drain($candidate, $candidateFar));
        $this->assertCount(1, $candidateFrames);
        $this->assertInstanceOf(PeerWelcomeDTO::class, $candidateFrames[0]);
        $this->assertFalse($candidateFrames[0]->keepNew);
        $this->assertNull($candidate->remoteIdentity());
        $this->closeLink($server, $candidate);

        $this->assertFalse(Hilos::$cluster->registry()->isOnline('node-b'));
        $this->assertSame(['node-b'], $server->linkedNodeIds());
        $this->assertSame(['node-b'], $observer->joined);
        $this->assertSame(['node-b'], $observer->left);
        $this->assertTrue($server->sendToNode('node-b', PeerSourceInterestFrames::snapshot([], [])));
        $this->assertEquals([new PeerSessionAckDTO(2), PeerSourceInterestFrames::snapshot([], [])],
            $this->framesOf($this->drain($old, $oldFar)));
    }

    /**
     * The dialer switches on the decision and closes the old route at once: what it still
     * held for the peer is dropped, and its close is no departure.
     *
     * @throws EnvException When a link cannot read its settings
     * @throws HilosException When a frame refuses to become wire input
     * @throws RandomException When the secure random source refuses a handshake secret
     * @throws SocketException When a pair refuses a frame
     */
    public function testADialedDuplicateThatWinsClosesTheOldRouteOnItsDecision(): void
    {
        $observer = $this->registerObserver();
        $server = $this->makeServer();
        [$old, $oldFar] = $this->linkTo($server, 'node-b');
        $this->drain($old, $oldFar);

        $this->assertTrue($server->sendToNode('node-b', new PeerPingDTO('on-old-route')));
        $this->assertFalse($old->shouldClose());
        [$candidate] = $this->welcomedTo($server, 'node-b');
        $this->assertSame(['node-b'], $server->linkedNodeIds());
        $this->assertTrue($old->isReplaced());
        $this->assertTrue($old->shouldClose(), 'The side that dialed the winner closes the old route at once');
        $this->assertSame([], $this->framesOf($this->drain($old, $oldFar)), 'What the old route still held is dropped');
        $this->closeLink($server, $old);
        $this->assertSame([], $observer->left);
        $this->closeLink($server, $candidate);
        $this->assertSame([], $observer->left);
        PeerTestSession::outlast($server, 'node-b');
        $this->assertSame(['node-b'], $observer->left);
    }

    /** A winning duplicate parses the first session traffic promptly after the resume decision. */
    public function testAWinningDuplicateParsesWhatFollowsItsDecisionAtOnce(): void
    {
        $server = $this->makeServer();
        [$old, $oldFar] = $this->linkTo($server, 'node-0');
        $this->drain($old, $oldFar);

        [$candidate, $candidateFar] = $this->acceptedFrom($server, 'node-0', null, new PeerPingDTO('same-read'));
        $this->feed($candidate, $candidateFar, new PeerPingDTO('later-read'));
        $this->assertSame(['same-read', 'later-read'], $this->pongsOf($this->drain($candidate, $candidateFar)));
        $this->assertTrue($old->isReplaced());
        $this->assertFalse($old->shouldClose(), 'The acceptor waits for the dialer to close the old route');
    }

    /**
     * A seed's DNS name need not resemble its advertised address. Only the seed that
     * reached an already linked certified node stops dialing; an unknown seed still tries.
     *
     * @throws EnvException When a link cannot read its settings
     * @throws HilosException When a frame refuses to become wire input
     * @throws RandomException When the secure random source refuses a handshake secret
     * @throws SocketException When a pair refuses a frame
     */
    public function testASeedWithAnotherWorkingRouteStopsDialingWithoutSuppressingOtherSeeds(): void
    {
        $server = $this->makeServer();
        $this->linkTo($server, 'node-0');
        $known = new PeerDial(new PeerAddress('localhost', 1));
        $unknown = new PeerDial(new PeerAddress('127.0.0.1', 1));
        $install = Closure::bind(
            static function (PeerServer $server, PeerDial $known, PeerDial $unknown): void {
                $server->seedDials = [$known, $unknown];
            },
            null,
            PeerServer::class,
        );
        $install($server, $known, $unknown);

        [$candidate, $far] = $this->welcomedTo($server, 'node-0', false, $known);
        $this->drain($candidate, $far);

        $drive = Closure::bind(
            static function (PeerServer $server, PeerDial $dial, float $now): void {
                $server->driveDial($dial, $now);
            },
            null,
            PeerServer::class,
        );
        $now = microtime(true);
        $drive($server, $known, $now);
        $known->nextAttemptAt = 0.0;
        $drive($server, $known, $now + 10.0);
        $drive($server, $unknown, $now);

        $this->assertSame('node-0', $known->remoteNodeId);
        $this->assertFalse($known->connecting);
        $this->assertSame(0.0, $known->nextAttemptAt);
        $this->assertTrue($unknown->connecting || $unknown->nextAttemptAt > $now);
        if ($unknown->socket !== null) {
            socket_close($unknown->socket);
        }
    }

    /**
     * HIL-1034 replayed: the link to B drops, a roster from C names B in the window before B's new
     * handshake, and B's return must still be the join the placement hears.
     *
     * @throws EnvException When a link cannot read its socket and keepalive settings
     * @throws HilosException When a frame refuses to become wire input
     * @throws RandomException When the secure random source refuses a handshake secret
     * @throws SocketException When a pair under test refuses a frame
     */
    public function testARosterInTheWindowBeforeAHandshakeLeavesTheReturnToTheHandshake(): void
    {
        $observer = $this->registerObserver();
        $server = $this->makeServer();
        [$linkB] = $this->linkTo($server, 'node-b');
        [$linkC, $farC] = $this->linkTo($server, 'node-c');
        $observer->joined = [];

        // Its own close unbinds the link, so the end of the session has no socket of it left to close.
        $this->closeOwn($server, $linkB);
        PeerTestSession::outlast($server, 'node-b');
        $this->assertSame(['node-b'], $observer->left);

        // C still links to B and says so in the roster its next handshake hands over.
        $this->feed($linkC, $farC, PeerTestMembership::snapshot([
            $this->entry('node-a'),
            $this->entry('node-b'),
            $this->entry('node-c'),
        ], master: 'node-c'));

        $this->assertSame([], $observer->joined, 'A neighbour\'s word is not a return');
        $this->assertSame(['node-b'], $observer->left);
        $this->assertNotContains('node-b', $server->onlineNodeIds(), 'B stays offline until this node sees it');

        $this->linkTo($server, 'node-b');

        $this->assertSame(['node-b'], $observer->joined, 'The handshake is the return, and it is reported');
        $this->assertContains('node-b', $server->onlineNodeIds());
    }

    /**
     * @throws EnvException When a link cannot read its socket and keepalive settings
     * @throws HilosException When a frame refuses to become wire input
     * @throws RandomException When the secure random source refuses a handshake secret
     * @throws SocketException When a pair under test refuses a frame
     */
    public function testAnAnnouncedUnknownNodeIsKnownOfflineAndGoesNoFurther(): void
    {
        $observer = $this->registerObserver();
        $server = $this->makeServer();
        [$linkB, $farB] = $this->linkTo($server, 'node-b');
        [$linkC, $farC] = $this->linkTo($server, 'node-c');
        $observer->joined = [];
        $this->drain($linkC, $farC);

        $this->feed($linkB, $farB, PeerTestMembership::snapshot(master: 'node-b'), PeerTestMembership::change(2, $this->entry('node-d')));

        $this->assertTrue($server->nodeHasLeftTheMesh('node-d'), 'Known, not yet seen');
        $this->assertNotContains('node-d', $server->onlineNodeIds());
        $this->assertSame([], $observer->joined);
        $this->assertSame('', $this->drain($linkC, $farC), 'An announcement is never relayed onward');
    }

    /**
     * How a newcomer that came in through one seed becomes known to everyone else.
     *
     * @throws EnvException When a link cannot read its socket and keepalive settings
     * @throws HilosException When a frame refuses to become wire input
     * @throws PeerTransportException When a frame read back is not one this protocol knows
     * @throws RandomException When the secure random source refuses a handshake secret
     * @throws SocketException When a pair under test refuses a frame
     */
    public function testASnapshotIntroducesAnOfflineNodeWithoutRelayingIt(): void
    {
        $observer = $this->registerObserver();
        $server = $this->makeServer();
        [$linkB, $farB] = $this->linkTo($server, 'node-b');
        [$linkC, $farC] = $this->linkTo($server, 'node-c');
        $observer->joined = [];
        $this->drain($linkC, $farC);

        $this->feed($linkB, $farB, PeerTestMembership::snapshot([$this->entry('node-b'), $this->entry('node-d')], master: 'node-b'));

        $this->assertTrue($server->nodeHasLeftTheMesh('node-d'), 'Known, not yet seen');
        $this->assertNotContains('node-d', $server->onlineNodeIds());
        $this->assertSame([], $observer->joined);
        $frames = $this->framesOf($this->drain($linkC, $farC));
        $this->assertSame([], $frames, 'A third-party entry stops at this registry');
    }

    public function testANodeAnnouncingItsOwnNewNameUpdatesMembership(): void
    {
        $observer = $this->registerObserver();
        $server = $this->makeServer();
        [$link, $far] = $this->linkTo($server, 'node-b');
        $observer->joined = [];
        $renamed = new PeerNodeEntry('node-b', 'Renamed peer', NodeRole::Master, [], null);
        $version = Hilos::$cluster->registry()->version();

        $this->feed($link, $far, PeerTestMembership::snapshot(master: 'node-b'), PeerTestMembership::change(2, $renamed));

        $this->assertSame(['node-b'], $observer->joined);
        // The snapshot confirmed the placement mode, the change renamed the node.
        $this->assertSame($version + 2, Hilos::$cluster->registry()->version());
        $nodes = array_column(Hilos::$cluster->registry()->snapshot(), null, 'nodeId');
        $this->assertSame('Renamed peer', $nodes['node-b']->name);
        $this->assertTrue($nodes['node-b']->online);
        $observer->joined = [];
        $this->feed($link, $far, PeerTestMembership::change(3, $renamed));
        $this->assertSame([], $observer->joined);
        $this->assertSame($version + 2, Hilos::$cluster->registry()->version());
    }

    /**
     * @throws EnvException When a link cannot read its socket and keepalive settings
     * @throws HilosException When a frame refuses to become wire input
     * @throws RandomException When the secure random source refuses a handshake secret
     * @throws SocketException When a pair under test refuses a frame
     */
    public function testANodeAnnouncingItsOwnNewCapabilityIsAJoin(): void
    {
        $observer = $this->registerObserver();
        $server = $this->makeServer();
        [$linkB, $farB] = $this->linkTo($server, 'node-b');
        $observer->joined = [];

        $this->feed($linkB, $farB, PeerTestMembership::snapshot(master: 'node-b'),
            PeerTestMembership::change(2, $this->entry('node-b', ['gpu-local'])),
        );

        $this->assertSame(['node-b'], $observer->joined, 'The leader retries what it could not place');
        $this->assertSame(['gpu-local'], $server->nodeCapabilities('node-b'));
    }

    /**
     * @throws EnvException When a link cannot read its socket and keepalive settings
     * @throws HilosException When a frame refuses to become wire input
     * @throws RandomException When the secure random source refuses a handshake secret
     * @throws SocketException When a pair under test refuses a frame
     */
    public function testANeighboursWordAboutALinkedNodeIsDropped(): void
    {
        $observer = $this->registerObserver();
        $server = $this->makeServer();
        $this->linkTo($server, 'node-b');
        [$linkC, $farC] = $this->linkTo($server, 'node-c');
        $observer->joined = [];

        $this->feed($linkC, $farC, PeerTestMembership::snapshot(master: 'node-c'),
            PeerTestMembership::change(2, $this->entry('node-b', ['gpu-local'])),
        );

        $this->assertSame([], $observer->joined);
        $this->assertSame([], $server->nodeCapabilities('node-b'), 'B told its make-up itself, on its handshake');
    }

    /**
     * Each neighbour hears a leave from the node that leaves, or sees its own session with it end -
     * nobody passes a leave on.
     *
     * @throws EnvException When a link cannot read its socket and keepalive settings
     * @throws HilosException When a frame refuses to become wire input
     * @throws RandomException When the secure random source refuses a handshake secret
     * @throws SocketException When a pair under test refuses a frame
     */
    public function testNeitherALeaveFrameNorALinkDroppingIsPassedOn(): void
    {
        $observer = $this->registerObserver();
        $server = $this->makeServer();
        [$linkB, $farB] = $this->linkTo($server, 'node-b');
        [$linkC, $farC] = $this->linkTo($server, 'node-c');
        [$linkD] = $this->linkTo($server, 'node-d');
        $this->drain($linkC, $farC);

        $this->feed($linkB, $farB, PeerTestMembership::snapshot(master: 'node-b'), PeerTestMembership::change(2, new MembershipLeaving(null)));
        $this->closeLink($server, $linkB);
        $this->closeLink($server, $linkD);
        PeerTestSession::outlast($server, 'node-d');

        $this->assertSame(['node-b', 'node-d'], $observer->left);
        $this->assertSame('', $this->drain($linkC, $farC));
    }

    public function testNativeMembershipLossReturnKeepsTheSameLeaderAndTermButPublishesBothEdges(): void
    {
        $server = $this->makeServer();
        [$old, $far] = $this->linkTo($server, 'node-b');
        $coordinator = $this->installNativeConsensus($server);
        $this->feed($old, $far, new PeerHeartbeatDTO(5, 'node-b', true));
        $coordinator->dispatchReady();
        $revision = $coordinator->epochRevision();
        $deadline = $this->roleTimer($coordinator)->getDeadline();

        $this->feed($old, $far, PeerTestMembership::snapshot(master: 'node-b'), PeerTestMembership::change(2, new MembershipLeaving(null)));
        $this->assertFalse($coordinator->hasQuorum(), 'the actual leave observes loss before the next owner pass');
        $this->linkTo($server, 'node-b');
        $this->assertTrue($coordinator->hasQuorum(), 'the actual replacement handshake observes return');
        $this->closeLink($server, $old);
        $this->assertSame($revision + 2, $coordinator->epochRevision());
        $this->assertNull($coordinator->leaderId());
        $this->assertSame(5, $coordinator->term());
        $this->nativeLoop->tick();
        $coordinator->dispatchReady();
        $this->assertSame($deadline, $this->roleTimer($coordinator)->getDeadline());
        $this->assertFalse($coordinator->hasReadyWork());
    }

    public function testNativeConsensusUsesOwnRoleAnnouncementsAndIgnoresUnrelatedMembership(): void
    {
        $server = $this->makeServer();
        [$link, $far] = $this->linkTo($server, 'node-b');
        $coordinator = $this->installNativeConsensus($server);
        $coordinator->dispatchReady();
        $deadline = $this->roleTimer($coordinator)->getDeadline();
        $revision = $coordinator->epochRevision();
        $this->feed($link, $far, PeerTestMembership::snapshot(master: 'node-b'), PeerTestMembership::change(2, $this->entry('node-c')));
        $this->feed($link, $far, PeerTestMembership::change(3, new PeerNodeEntry('node-b', 'Renamed', NodeRole::Master, ['gpu'], null)));
        $this->assertSame(2, $coordinator->onlineMasterCount(), 'third-party gossip does not make a node online');
        $this->assertSame($revision, $coordinator->epochRevision());
        $this->assertSame($deadline, $this->roleTimer($coordinator)->getDeadline());
        $this->assertFalse($coordinator->hasReadyWork(), 'name and capacity edits are not election resets');
        $this->feed($link, $far, PeerTestMembership::change(4, new PeerNodeEntry('node-b', 'Renamed', NodeRole::Slave, ['gpu'], null)));
        $this->assertFalse($coordinator->hasQuorum());
        $this->feed($link, $far, PeerTestMembership::change(5, $this->entry('node-b')));
        $this->assertTrue($coordinator->hasQuorum());
        $this->assertSame($revision + 2, $coordinator->epochRevision());
        $coordinator->dispatchReady();
        $this->assertSame($deadline, $this->roleTimer($coordinator)->getDeadline());

        Hilos::$cluster->registerLocalAnnouncer($server);
        putenv('CLUSTER_NODE_ROLE=slave');
        try {
            Hilos::$cluster->reload();
            $this->fail('Changing the node role must refuse reload');
        } catch (ClusterConfigurationException $exception) {
            $this->assertSame('CLUSTER_NODE_ROLE takes effect at startup; restart the node to change its role', $exception->getMessage());
        }

        $this->assertSame(NodeRole::Master, $server->localHandshakeEntry()->role);
        $this->assertSame(2, $coordinator->onlineMasterCount());
        $this->assertTrue($coordinator->hasQuorum());
        $this->assertSame($revision + 2, $coordinator->epochRevision());
    }

    /**
     * An already online peer supplies an updated self entry on its replacing writer.
     *
     * @param bool $superseded Whether a newer registry observation arrives before the membership hook
     */
    #[TestWith([false], 'accepted entry stays current')]
    #[TestWith([true], 'newer observation supersedes the entry')]
    public function testOnlineReplacementObservesTheChangedEntryAfterAWriterCut(bool $superseded): void
    {
        $server = $this->makeServer();
        [$old, $far] = $this->linkTo($server, 'node-b');
        $held = $old->nodeSession();
        self::assertNotNull($held);
        self::assertFalse($held->owesDbReRead());
        $this->feed($old, $far, PeerTestMembership::snapshot(master: 'node-b'),
            PeerTestMembership::change(2, new PeerNodeEntry('node-b', 'Renamed', NodeRole::Slave, [], null)));
        $registry = Hilos::$cluster->registry();
        self::assertTrue($registry->isOnline('node-b'));

        $events = [];
        $membership = $this->createStub(MembershipObserver::class);
        $membership->method('onNodeJoined')->willReturnCallback(static function (ClusterNode $node) use (&$events): void {
            $events[] = $node->name;
        });
        Hilos::$cluster->registerMembershipObserver($membership);
        $observer = $this->createStub(LeadershipObserver::class);
        $observer->method('onQuorumGained')->willReturnCallback(static function () use ($server, $held, $superseded, $registry): void {
            self::assertSame($held->id, $server->cutPeerLink('node-b'));
            if ($superseded) {
                $registry->mergeMembership(NodeIdentity::of('node-b', 'Newer name', NodeRole::Master, []), microtime(true));
            }
        });
        $coordinator = $this->installNativeConsensus($server, $observer);
        $coordinator->dispatchReady();
        self::assertFalse($coordinator->hasQuorum());

        [$replacement] = $this->linkTo($server, 'node-b');

        self::assertSame($held, $replacement->nodeSession());
        self::assertNull($held->writer());
        self::assertNull($held->session->endReason());
        self::assertTrue($registry->isOnline('node-b'));
        self::assertFalse($coordinator->hasQuorum());
        self::assertSame($superseded ? [] : ['Node node-b'], $events);
    }

    public function testNativeQuorumObserversPrecedeMembershipHooksWithoutADaemonParentCall(): void
    {
        $server = $this->makeServer();
        [$link, $far] = $this->linkTo($server, 'node-b');
        $events = [];
        $observer = $this->createMock(LeadershipObserver::class);
        $observer->method('onQuorumLost')->willReturnCallback(static function () use (&$events): void {
            $events[] = 'quorumLost';
        });
        $observer->method('onQuorumGained')->willReturnCallback(static function () use (&$events): void {
            $events[] = 'quorumGained';
        });
        $coordinator = $this->installNativeConsensus($server, $observer);
        $coordinator->dispatchReady();
        $events = [];
        $membership = $this->createMock(MembershipObserver::class);
        $membership->method('onNodeJoined')->willReturnCallback(static function (ClusterNode $node) use ($coordinator, &$events): void {
            $events[] = $coordinator->hasQuorum() ? 'membershipWithQuorum' : 'membershipWithoutQuorum';
        });
        Hilos::$cluster->registerMembershipObserver($membership);
        $this->feed($link, $far, PeerTestMembership::snapshot(master: 'node-b'),
            PeerTestMembership::change(2, new PeerNodeEntry('node-b', 'Remote', NodeRole::Slave, [], null)));
        $this->feed($link, $far, PeerTestMembership::change(3, $this->entry('node-b')));
        $this->assertSame(['quorumLost', 'membershipWithoutQuorum', 'quorumGained', 'membershipWithQuorum'], $events);
    }

    public function testMissingRegistryRetiresNativeLeadershipWithoutWaitingForItsHeartbeat(): void
    {
        $server = $this->makeServer();
        $this->linkTo($server, 'node-b');
        $coordinator = $this->installNativeConsensus($server);
        $coordinator->dispatchReady();
        $coordinator->triggerDesignatedElection();
        $coordinator->dispatchReady();
        $coordinator->onVoteReply(PeerTestVoting::reply($coordinator, 1, 'node-b', VoteStage::Handover));
        $coordinator->dispatchReady();
        $this->assertTrue($coordinator->amLeader());
        Hilos::$cluster = null;
        $server->onTick();
        $this->assertFalse($coordinator->hasQuorum());
        $this->assertFalse($coordinator->amLeader());
        $this->assertSame(1, $coordinator->onlineMasterCount());
        $this->assertFalse($coordinator->hasReadyWork());
    }

    public function testNativeHeartbeatThenTheEndOfTheLeadersSessionUsesTheFastElectionPath(): void
    {
        $server = $this->makeServer();
        [$leader, $far] = $this->linkTo($server, 'node-b');
        [$voter, $voterFar] = $this->linkTo($server, 'node-c');
        $coordinator = $this->installNativeConsensus($server);
        $coordinator->dispatchReady();
        $this->feed($leader, $far, new PeerHeartbeatDTO(1, 'node-b', false));
        $this->assertTrue(socket_shutdown($far, 1));
        $leader->read();
        $this->assertTrue($leader->shouldClose());
        $this->closeLink($server, $leader);
        $server->onTick();
        $this->assertSame(1, $coordinator->term(), 'A closed link alone starts no election');
        PeerTestSession::outlast($server, 'node-b');
        $server->onTick();
        $wire = '';
        while (($bytes = $this->drain($voter, $voterFar)) !== '') {
            $wire .= $bytes;
        }
        $this->assertEquals(
            [PeerTestVoting::request($coordinator, 2, 'node-a', VoteStage::Poll)],
            array_values(array_filter($this->framesOf($wire), static fn (PeerDTO $frame): bool => $frame instanceof PeerRequestVoteDTO)),
            'The end of the session polls at once',
        );
        $this->feed($voter, $voterFar, PeerTestVoting::reply($coordinator, 2, 'node-c', VoteStage::Poll));
        $server->onTick();
        $this->assertSame(2, $coordinator->term());
        $this->assertNull($coordinator->leaderId());
        $this->assertFalse($server->hasConsensusReadyWork(), 'pending votes alone are not runnable');
    }

    public function testSameBaseAttachBindsLateAndReplacedPrivateOwnersIndependentlyOfTheFacade(): void
    {
        $server = $this->makeServer();
        $this->nativeLoop = new EventLoop();
        $server->attachEventLoop($this->nativeLoop);
        $old = $this->installNativeConsensus($server);
        $old->dispatchReady();
        $timer = $this->roleTimer($old);
        $cue = new ReflectionProperty($timer, 'callback')->getValue($timer);
        $replacement = PeerTestVoting::coordinator(
            new ClusterConsensusConfig('node-a', ['node-a', 'node-b', 'node-c'], 2, 1500, 3000, 500),
            $server, new NullLeadershipObserver(),
        );
        Hilos::$cluster->registerLeadership($replacement);
        $server->attachEventLoop($this->nativeLoop);
        $this->assertSame($timer, $this->roleTimer($old), 'facade replacement does not replace the actual peer owner');
        new ReflectionProperty($server, 'coordinator')->setValue($server, $replacement);
        $server->attachEventLoop($this->nativeLoop);
        $this->assertNull($timer->getDeadline());
        $this->assertFalse($old->hasReadyWork());
        $replacement->dispatchReady();
        $cue();
        $this->assertFalse($replacement->hasReadyWork());
        $server->detachEventLoop();
        $this->assertFalse($replacement->hasReadyWork());
        $this->assertNull(new ReflectionProperty($replacement, 'roleTimer')->getValue($replacement));
    }

    public function testStartupAfterLoopAttachBindsItsActualCoordinator(): void
    {
        $server = $this->makeServer();
        $this->nativeLoop = new EventLoop();
        $this->nativeServers[] = $server;
        $server->attachEventLoop($this->nativeLoop);
        $previousSet = getenv('CLUSTER_MASTER_SET');
        putenv('CLUSTER_MASTER_SET=node-a,node-b,node-c');
        try {
            new ReflectionMethod($server, 'onStart')->invoke($server);
            $this->assertTrue($server->hasConsensusReadyWork());
            $coordinator = new ReflectionProperty($server, 'coordinator')->getValue($server);
            $this->assertSame($coordinator, Hilos::$cluster->leadership());
            $this->assertSame($server->localStart(), Hilos::$cluster->registry()->node('node-a')?->start);
            $coordinator->dispatchReady();
            $this->assertGreaterThan(hrtime(true) / 1e9, $this->roleTimer($coordinator)->getDeadline());
        } finally {
            putenv($previousSet === false ? 'CLUSTER_MASTER_SET' : 'CLUSTER_MASTER_SET=' . $previousSet);
        }
    }

    public function testPrepareShutdownRetainsConsensusUntilQueuedOutputDrainsAndStopRetiresIt(): void
    {
        $server = $this->makeServer();
        [$link, $far] = $this->linkTo($server, 'node-b');
        $coordinator = $this->installNativeConsensus($server);
        $coordinator->dispatchReady();
        $coordinator->triggerDesignatedElection();
        $coordinator->dispatchReady();
        $this->feed($link, $far, PeerTestVoting::reply($coordinator, 1, 'node-b', VoteStage::Handover));
        $coordinator->dispatchReady();
        $this->drain($link, $far);
        $timer = $this->roleTimer($coordinator);
        $server->prepareShutdown();
        $this->assertFalse($server->isReadyToShutdown(), 'graceful leave is still queued');
        $deadline = hrtime(true) / 1e9 - 1.0;
        new ReflectionProperty($coordinator, 'heartbeatDueAt')->setValue($coordinator, $deadline);
        $timer->armAt($deadline);
        $server->attachEventLoop($this->nativeLoop);
        $this->nativeLoop->runOnce();
        $this->assertTrue($server->hasConsensusReadyWork(), 'preparation must retain the live consensus duty');
        $server->onTick();
        $frames = $this->framesOf($this->drain($link, $far));
        $this->assertCount(1, array_filter($frames, static fn(PeerDTO $frame): bool =>
            $frame instanceof PeerTopicChangeDTO && $frame->topic === PeerTopicName::Membership
            && $frame->change->value instanceof MembershipLeaving));
        $this->assertCount(1, array_filter($frames, static fn(PeerDTO $frame): bool => $frame instanceof PeerHeartbeatDTO));
        $this->assertTrue($server->isReadyToShutdown());
        $this->closeLink($server, $link);
        $this->assertFalse($this->nativeLoop->hasReadyWork(), 'closing the route during shutdown must not wake diagnostics');
        $server->stop();
        $this->assertNull($timer->getDeadline());
        $this->assertFalse($coordinator->hasReadyWork());
        $this->assertNull(new ReflectionProperty($server, 'dialLoop')->getValue($server));
        $this->assertFalse($this->nativeLoop->hasReadyWork());
    }

    /** Direct stop closes the diagnostic handle even while its ticket is pending. */
    public function testStopRetiresQueuedNodeReportWakeWithoutPreparation(): void
    {
        $server = $this->makeServer();
        $this->nativeLoop = new EventLoop();
        $this->nativeServers[] = $server;
        $server->attachEventLoop($this->nativeLoop);

        $wake = new ReflectionProperty($server, 'nodeReportWake')->getValue($server);
        $this->assertInstanceOf(ReadyWork::class, $wake);
        $wake->markReady();
        $this->assertTrue($this->nativeLoop->hasReadyWork());

        $server->stop();

        $this->assertTrue($wake->isClosed());
        $this->assertFalse($this->nativeLoop->hasReadyWork());
    }

    /**
     * @param PeerServer $server Actual registry-backed consensus mesh
     * @param ?LeadershipObserver $observer Transition-order observer, null for no project effects
     * @return ClusterCoordinator Concrete owner on the same existing base
     */
    private function installNativeConsensus(PeerServer $server, ?LeadershipObserver $observer = null): ClusterCoordinator
    {
        $this->nativeLoop ??= new EventLoop();
        $this->nativeServers[] = $server;
        $coordinator = PeerTestVoting::coordinator(
            new ClusterConsensusConfig('node-a', ['node-a', 'node-b', 'node-c'], 2, 1500, 3000, 500),
            $server, $observer ?? new NullLeadershipObserver(),
        );
        new ReflectionProperty($server, 'coordinator')->setValue($server, $coordinator);
        Hilos::$cluster->registerLeadership($coordinator);
        $server->attachEventLoop($this->nativeLoop);
        return $coordinator;
    }

    /**
     * @param ClusterCoordinator $coordinator Exact peer owner
     * @return EventLoopTimer Bound role timer
     */
    private function roleTimer(ClusterCoordinator $coordinator): EventLoopTimer
    {
        return new ReflectionProperty($coordinator, 'roleTimer')->getValue($coordinator);
    }

    /**
     * Drives either handshake road while the old generation's EOF waits on its socket.
     *
     * @param bool $dialer Whether this node dials the replacement
     * @throws EnvException When a link cannot read its socket and keepalive settings
     * @throws HilosException When a frame refuses to become wire input
     * @throws RandomException When the secure random source refuses a handshake secret
     * @throws SocketException When a pair under test refuses a frame
     */
    private function assertLeavingLinkReplacementRestoresMembership(bool $dialer): void
    {
        $logFile = (string)tempnam(sys_get_temp_dir(), 'hilos-peer-rejoin-');
        Logger::setLogFile($logFile);
        $previousRouter = Hilos::$sr;

        try {
            $observer = $this->registerObserver();
            $server = $this->makeServer();
            $connections = new ClusterClientLocation('node-a');
            Hilos::$cluster->registerClientConnections($connections);
            $leadership = $this->createStubForIntersectionOfInterfaces([Leadership::class, ConsensusInspection::class]);
            $leadership->method('amLeader')->willReturn(true);
            $leadership->method('term')->willReturn(1);
            Hilos::$cluster->registerLeadership($leadership);
            $manager = new DaemonManagerRtSyncPeerTestManager();
            new ReflectionProperty(DaemonManager::class, 'servers')->setValue($manager, [$server]);
            Hilos::$cluster->registerRtClaimSink($manager);
            $membership = $this->createStub(MembershipObserver::class);
            $membership->method('onNodeJoined')->willReturnCallback($observer->onNodeJoined(...));
            $membership->method('onNodeLeft')->willReturnCallback(static function (ClusterNode $node) use ($manager, $observer): void {
                $manager->onNodeLeft($node);
                $observer->onNodeLeft($node);
            });
            Hilos::$cluster->registerMembershipObserver($membership);
            $registry = new ReflectionProperty(DaemonManager::class, 'rtClaimRegistry')->getValue($manager);
            $holdings = new ReflectionProperty(RtClusterClaimRegistry::class, 'byNode');
            PeerSourceInterestFrames::publish($server, ['readRt'], ['readDb']);
            $server->announceRtClaims([]);
            // A dial of the same dialer replaces its working route; an accepted dial of node-0, the smaller id, wins anyway.
            [$old, $oldFar] = $dialer ? $this->welcomedTo($server, 'node-0') : $this->linkTo($server, 'node-0');
            $sessionId = $old->nodeSession()->id;
            $this->drain($old, $oldFar);

            $claim = new PeerRtClaimEntry('owner', 'owner', null, ['rows']);
            $this->feed(
                $old,
                $oldFar,
                PeerTestMembership::snapshot(master: 'node-0'),
                new PeerTopicSnapshotDTO(PeerTopicName::BrowserConnections, 1, new ConnectionsPicture(['open-tab'])),
                new PeerTopicSnapshotDTO(PeerTopicName::RtClaims, 1, new RtClaimsPicture([$claim])),
            );
            $this->assertSame('node-0', $connections->nodeFor('open-tab'));
            $this->assertEquals(['node-0' => [$claim]], $holdings->getValue($registry));

            $server->onTopicSnapshotReceived($old, PeerSourceInterestFrames::snapshot(['readRt'], ['readDb']));
            $readers = new ReflectionProperty(PeerServer::class, 'nodeReaderMap')->getValue($server);
            $this->assertTrue($readers->holds('node-0', SourceChange::KIND_RT, 'readRt'));
            $this->assertTrue($readers->holds('node-0', SourceChange::KIND_DB, 'readDb'));
            $this->feed($old, $oldFar, PeerTestMembership::change(2, new MembershipLeaving(null)));
            $this->assertFalse($readers->holds('node-0', SourceChange::KIND_RT, 'readRt'));
            $this->assertFalse($readers->holds('node-0', SourceChange::KIND_DB, 'readDb'));
            $this->assertFalse(Hilos::$cluster->registry()->isOnline('node-0'));
            $this->assertNull($connections->nodeFor('open-tab'));
            $this->assertSame([], $holdings->getValue($registry));
            $this->assertSame(['node-0'], $observer->left);
            $this->assertSame(['node-0'], $server->linkedNodeIds());
            $this->assertFalse($old->shouldClose());

            // The old generation's EOF is queued, but the new socket is handled first.
            $this->assertTrue(socket_shutdown($oldFar, 1));
            [$candidate, $candidateFar] = $dialer ? $this->welcomedTo($server, 'node-0') : $this->acceptedFrom($server, 'node-0');

            $newFrames = $this->framesOf($this->drain($candidate, $candidateFar));
            $this->assertEquals([new PeerSessionAckDTO(4)], $newFrames, 'A resumed generation keeps its existing subscriptions');
            $this->assertSame('node-0', $candidate->remoteIdentity()?->nodeId);
            $this->assertTrue($readers->holds('node-0', SourceChange::KIND_RT, 'readRt'));
            $this->assertTrue($readers->holds('node-0', SourceChange::KIND_DB, 'readDb'));
            $this->assertSame($sessionId, $candidate->nodeSession()->id);
            $this->assertSame('node-0', $connections->nodeFor('open-tab'));
            $this->assertEquals(['node-0' => [$claim]], $holdings->getValue($registry));
            $this->assertTrue(Hilos::$cluster->registry()->isOnline('node-0'));
            $this->assertSame(['node-0', 'node-0'], $observer->joined);
            $this->assertSame(['node-0'], $observer->left);
            $this->assertSame([], $this->framesOf($this->drain($old, $oldFar)), 'What the replaced route still held is dropped');

            $old->read();
            $this->assertTrue($old->shouldClose());
            $this->closeLink($server, $old);
            $this->assertTrue(Hilos::$cluster->registry()->isOnline('node-0'));
            $this->assertSame(['node-0'], $server->linkedNodeIds());
            $this->assertTrue($server->sendToNode('node-0', PeerSourceInterestFrames::snapshot([], [])));
            $routedFrames = $this->framesOf($this->drain($candidate, $candidateFar));
            $this->assertCount(1, $routedFrames);
            $this->assertInstanceOf(PeerTopicSnapshotDTO::class, $routedFrames[0]);
            $this->assertSame(['node-0', 'node-0'], $observer->joined);
            $this->assertSame(['node-0'], $observer->left);
            $log = (string)file_get_contents($logFile);
            $this->assertSame(2, substr_count($log, 'Peer joined: node-0 role=master'));
            $this->assertStringNotContainsString('Peer left:', $log);

            $this->assertTrue(socket_shutdown($candidateFar, 1));
            $candidate->read();
            $this->closeLink($server, $candidate);
            $this->assertSame('node-0', $connections->nodeFor('open-tab'));
            $this->assertEquals(['node-0' => [$claim]], $holdings->getValue($registry));
            PeerTestSession::outlast($server, 'node-0');
            $this->assertNull($server->sessionClaimFor('node-0'));
            $this->assertNull($connections->nodeFor('open-tab'));
            $this->assertSame([], $holdings->getValue($registry));
        } finally {
            Hilos::$sr = $previousRouter;
            Logger::resetLogFile();
            unlink($logFile);
        }
    }

    /**
     * Registers the observer the cases read membership transitions from.
     *
     * @return RecordingMembershipObserver Observer recording every join and leave
     */
    private function registerObserver(): RecordingMembershipObserver
    {
        $observer = new RecordingMembershipObserver();
        Hilos::$cluster->registerMembershipObserver($observer);

        return $observer;
    }

    /**
     * Builds the server under test, with no seeds to dial and no port to listen on.
     *
     * @return PeerServer Server the cases drive
     */
    private function makeServer(): PeerServer
    {
        return new PeerServer(
            '127.0.0.1',
            0,
            NodeIdentity::of('node-a', 'Node node-a', NodeRole::Master, []),
            [],
            PeerTestTls::unread(),
            PeerTestMarkers::shared(),
            ...PeerTestVoting::startupFor('node-a'),
        );
    }

    /**
     * Raises one handshaked link to a named master and registers it on the server.
     *
     * @param PeerServer $server Server the link belongs to
     * @param string $nodeId Node id the far end introduces itself as
     * @return array{PeerLink, Socket} The link and the far end of its pair
     * @throws EnvException When the link cannot read its socket and keepalive settings
     * @throws HilosException When the hello refuses to become a frame
     * @throws RandomException When the secure random source refuses a handshake secret
     * @throws SocketException When the pair refuses the hello
     */
    private function linkTo(PeerServer $server, string $nodeId): array
    {
        [$link, $far] = $this->acceptedFrom($server, $nodeId);
        $this->assertSame($nodeId, $link->remoteIdentity()?->nodeId, 'The handshake must activate the link');

        return [$link, $far];
    }

    /**
     * Opens an accepted link and completes any kept resume.
     *
     * @param PeerServer $server Server the link belongs to
     * @param string $nodeId Certified remote node id
     * @param ?PeerHandshakeSession $claim Explicit claim for cursor validation cases
     * @param PeerDTO ...$following Frames the peer sends after the handshake
     * @return array{PeerLink, Socket} Link and far socket
     * @throws EnvException When the link cannot read its settings
     * @throws HilosException When the hello refuses to become a frame
     * @throws RandomException When the secure random source refuses a handshake secret
     * @throws SocketException When the pair refuses the hello
     */
    private function acceptedFrom(PeerServer $server, string $nodeId, ?PeerHandshakeSession $claim = null, PeerDTO ...$following): array
    {
        $pair = [];
        $this->assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        [$near, $far] = $pair;
        socket_set_nonblock($near);
        socket_set_nonblock($far);
        $this->sockets[] = $near;
        $this->sockets[] = $far;

        $link = new PeerLink(
            $near,
            $server,
            NodeIdentity::of('node-a', 'Node node-a', NodeRole::Master, []),
            dialer: false,
            transport: new NamedPeerTestTransport($near, $nodeId),
        );
        $this->attach($server, $link);
        $this->feed($link, $far, new PeerHelloDTO(
            PeerProtocol::VERSION,
            $nodeId,
            'Node ' . $nodeId,
            NodeRole::Master,
            [],
            PeerTestMarkers::onWire(),
            PeerTestStart::SAME,
            PeerTestLimits::onWire(),
            PeerTestVoting::forRole($nodeId),
            null,
            session: $claim ?? $this->peerSession->claimFor($server, $nodeId),
        ));
        PeerTestSession::confirmResume($link, $far);
        if ($following !== []) {
            $this->feed($link, $far, ...$following);
        }

        return [$link, $far];
    }

    /**
     * Opens a dialing link through its certified welcome, which carries the accepting node's verdict.
     *
     * @param PeerServer $server Owning server
     * @param string $nodeId Certified remote node id
     * @param bool $keepNew Whether the accepting node keeps the link
     * @param ?PeerDial $dial Configured seed dial, when this link belongs to one
     * @return array{PeerLink, Socket} Link and far socket
     * @throws EnvException When a link cannot read its settings
     * @throws HilosException When the welcome refuses to become a frame
     * @throws RandomException When the secure random source refuses a handshake secret
     * @throws SocketException When the pair refuses the welcome
     */
    private function welcomedTo(PeerServer $server, string $nodeId, bool $keepNew = true, ?PeerDial $dial = null): array
    {
        $pair = [];
        $this->assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        [$near, $far] = $pair;
        socket_set_nonblock($near);
        socket_set_nonblock($far);
        $this->sockets[] = $near;
        $this->sockets[] = $far;
        $link = new PeerLink(
            $near,
            $server,
            NodeIdentity::of('node-a', 'Node node-a', NodeRole::Master, []),
            dialer: true,
            transport: new NamedPeerTestTransport($near, $nodeId),
        );
        $this->attach($server, $link);
        if ($dial !== null) {
            $dial->link = $link;
        }
        $link->startHandshake();
        $link->write();
        $hello = PeerDTO::fromWire(socket_read($far, 65536, PHP_NORMAL_READ));
        self::assertInstanceOf(PeerHelloDTO::class, $hello);
        $this->feed($link, $far, new PeerWelcomeDTO(
            PeerProtocol::VERSION,
            $nodeId,
            'Node ' . $nodeId,
            NodeRole::Master,
            [],
            PeerTestMarkers::onWire(),
            PeerTestStart::SAME,
            PeerTestLimits::onWire(),
            $keepNew,
            PeerTestVoting::forRole($nodeId),
            PeerAddress::fromString('10.0.0.2:8095'),
            session: $this->peerSession->claimFor($server, $nodeId) ?? PeerTestSession::fresh(),
        ));
        if ($link->candidateIdentity() !== null && $link->sessionPlan()?->resume) {
            $link->write();
            $confirm = PeerDTO::fromWire(socket_read($far, 65536, PHP_NORMAL_READ));
            self::assertInstanceOf(PeerResumeConfirmDTO::class, $confirm);
            self::assertSame($hello->session?->id, $confirm->sessionId);
            $this->feed($link, $far, new PeerResumeDecisionDTO($confirm->sessionId, true));
        }

        return [$link, $far];
    }

    /**
     * Puts one link on the server's list, as the accept loop would have.
     *
     * Through a bound closure rather than a subclass or Reflection: {@see PeerServer} is final, and
     * a bound closure is how the tests next door reach the same list.
     *
     * @param PeerServer $server Server the link belongs to
     * @param PeerLink $link Link to register as if it had been accepted
     */
    private function attach(PeerServer $server, PeerLink $link): void
    {
        $attach = Closure::bind(
            static function (PeerServer $server, PeerLink $link): void {
                $server->addClient($link);
                $server->attachClient($link);
            },
            null,
            PeerServer::class,
        );

        $attach($server, $link);
    }

    /**
     * Takes one link down the way the server does: the close is announced, then the link is gone.
     *
     * The socket itself is left open for the teardown to close, which is all the real close adds.
     *
     * @param PeerServer $server Server the link belongs to
     * @param PeerLink $link Handshaked link that closes
     */
    private function closeLink(PeerServer $server, PeerLink $link): void
    {
        $server->onLinkClosed($link);
        $server->removeClient($link);
    }

    /**
     * Delivers frames to a link the way the node on the other end would, all of them in one read.
     *
     * @param PeerLink $link Link the frames arrive on
     * @param Socket $far Far end, standing in for the sending node
     * @param PeerDTO ...$frames Frames that node sends, in order
     * @throws HilosException When a frame refuses to become wire input
     * @throws SocketException When the pair refuses the frames
     */
    private function feed(PeerLink $link, Socket $far, PeerDTO ...$frames): void
    {
        socket_write($far, $this->peerSession->lines($link, ...$frames));
        $link->read();
    }

    /**
     * Closes a link through its own close, as the server's loop does, and leaves the teardown only the far end.
     *
     * @param PeerServer $server Server the link belongs to
     * @param PeerLink $link Link that closes
     * @throws HilosException When the link fails to announce the close
     */
    private function closeOwn(PeerServer $server, PeerLink $link): void
    {
        $near = $link->getSocket();
        $link->close();
        $server->removeClient($link);
        $this->sockets = array_values(array_filter($this->sockets, static fn(Socket $socket): bool => $socket !== $near));
    }

    /**
     * Picks out the pongs among the frames that reached a far end: a pong answers a ping the link parsed.
     *
     * @param string $bytes Newline-delimited frames read off a far end
     * @return list<?string> Nonces of the pings answered, in the order they were parsed
     * @throws PeerTransportException When a frame is not one this protocol knows
     */
    private function pongsOf(string $bytes): array
    {
        return array_values(array_map(
            static fn(PeerPongDTO $pong): ?string => $pong->nonce,
            array_filter($this->framesOf($bytes), static fn(PeerDTO $frame): bool => $frame instanceof PeerPongDTO),
        ));
    }

    /**
     * Flushes one link and hands back the bytes that reached the far end.
     *
     * @param PeerLink $link Link to flush
     * @param Socket $far Far end of its pair
     * @return string Bytes written since the last read, empty when none
     * @throws HilosException When a queued frame refuses to become wire input
     * @throws SocketException When the pair refuses the queued frames
     */
    private function drain(PeerLink $link, Socket $far): string
    {
        $link->write();
        $read = socket_read($far, 65536);

        if ($read !== false) {
            $this->peerSession->record($link, $read);
        }
        return $read === false ? '' : $read;
    }

    /**
     * Parses back the frames inside a run of bytes, in arrival order.
     *
     * @param string $bytes Newline-delimited frames read off a far end
     * @return list<PeerDTO> Frames as the receiving node would parse them, oldest first
     * @throws PeerTransportException When a frame is not one this protocol knows
     */
    private function framesOf(string $bytes): array
    {
        $frames = [];
        foreach (explode("\n", $bytes) as $line) {
            if ($line !== '') {
                $frames[] = PeerDTO::fromWire($line);
            }
        }

        return $frames;
    }

    /**
     * @param string $nodeId Node id the entry describes
     * @param list<string> $capabilities Capability tags the entry carries
     * @return PeerNodeEntry Gossip entry for a master node with no address
     */
    private function entry(string $nodeId, array $capabilities = []): PeerNodeEntry
    {
        return PeerNodeEntry::fromIdentity(NodeIdentity::of($nodeId, 'Node ' . $nodeId, NodeRole::Master, $capabilities));
    }
}
