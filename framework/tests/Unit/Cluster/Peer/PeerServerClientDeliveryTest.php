<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\ClientSignalSink;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Connections\ClusterClientLocation;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerClientFanoutDTO;
use Hilos\Cluster\Peer\DTO\PeerClientSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerCommandReplyDTO;
use Hilos\Cluster\Peer\DTO\PeerConnectionDropDTO;
use Hilos\Cluster\Peer\DTO\PeerConnectionsDeltaDTO;
use Hilos\Cluster\Peer\DTO\PeerConnectionsSnapshotDTO;
use Hilos\Cluster\Peer\DTO\PeerGroupLeaveAllDTO;
use Hilos\Cluster\Peer\DTO\PeerHttpReplyDTO;
use Hilos\Cluster\Peer\DTO\PeerPageAccessReassessDTO;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Socket\Transport\PlainSocketTransport;
use Hilos\Utils\Logger;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Socket;

/**
 * The peer server's browser-facing half: offering this node's connections, taking in another
 * node's, and executing a signal forwarded to a browser here (HIL-668).
 *
 * The offer rides the handshake for the reason the RT hand-over does
 * ({@see PeerServerRtHandOverTest}): membership is the wrong cue, because on a mesh of three a
 * node is a member from the moment a peer mentions it — well before this node holds any link
 * to reach it with — and the handshake that finally opens the link changes no membership, so
 * nothing would ever ask again. Two nodes would then sit forever unable to answer each other's
 * browsers, which is the very defect this ticket exists to close.
 *
 * The receiving side is pinned here too, and its load-bearing property is that it STOPS: a
 * received announcement is applied and never passed on. Phase-1 of this cluster died on a
 * gossip echo, and every frame added since has had to be structurally incapable of one.
 */
final class PeerServerClientDeliveryTest extends TestCase
{
    /** @var ?EnvAccessor Previous env accessor to restore after the case */
    private ?EnvAccessor $previousEnv = null;

    /** @var ?ClusterContext Previous cluster context to restore after the case */
    private ?ClusterContext $previousCluster = null;

    /** @var list<Socket> Dummy sockets kept alive for the links under test */
    private array $sockets = [];

    protected function setUp(): void
    {
        $this->previousEnv = isset(Hilos::$env) ? Hilos::$env : null;
        $this->previousCluster = Hilos::$cluster;

        Hilos::$env = new EnvAccessor();
        putenv('SOCKET_READ_BUFFER_SIZE=65536');
        putenv('CLUSTER_ENABLED=true');
        putenv('CLUSTER_NODE_ID=node-a');
        putenv('CLUSTER_NODE_NAME=Local node');
        putenv('CLUSTER_NODE_ROLE=master');

        Hilos::$cluster = new ClusterContext();
    }

    protected function tearDown(): void
    {
        foreach ($this->sockets as $socket) {
            socket_close($socket);
        }

        Hilos::$env = $this->previousEnv;
        Hilos::$cluster = $this->previousCluster;
        foreach (['SOCKET_READ_BUFFER_SIZE', 'CLUSTER_ENABLED', 'CLUSTER_NODE_ID', 'CLUSTER_NODE_NAME', 'CLUSTER_NODE_ROLE'] as $key) {
            putenv($key);
        }

        parent::tearDown();
    }

    public function testACompletedHandshakeAsksTheDaemonToHandOverItsConnections(): void
    {
        $sink = $this->registerSink();
        $server = $this->makeServer();

        $server->onHandshakeComplete($this->makeLink($server), NodeIdentity::of('node-b', 'Node node-b', NodeRole::Master, []));

        $this->assertSame(['node-b'], $sink->handedOverTo);
    }

    /**
     * The second handshake with a peer already in the registry — a reconnect, or the third node
     * this one had only heard about. It merges no membership change, so an offer waiting on that
     * change would never happen; this one does. And it has to: while the link was down this node
     * accepted and lost browsers the peer heard nothing about.
     */
    public function testAHandshakeWithAKnownPeerHandsOverAllTheSame(): void
    {
        $sink = $this->registerSink();
        $server = $this->makeServer();
        $link = $this->makeLink($server);
        $remote = NodeIdentity::of('node-b', 'Node node-b', NodeRole::Master, []);

        $server->onHandshakeComplete($link, $remote);
        $server->onHandshakeComplete($link, $remote);

        $this->assertSame(['node-b', 'node-b'], $sink->handedOverTo);
    }

    public function testAReceivedSnapshotLandsInThisNodesIndex(): void
    {
        $index = $this->registerIndex();
        $server = $this->makeServer();

        $server->onConnectionsSnapshotReceived(
            $this->makeLink($server),
            new PeerConnectionsSnapshotDTO('node-b', ['ak-1']),
        );

        $this->assertSame('node-b', $index->nodeFor('ak-1'));
    }

    public function testAConfirmedSnapshotKeepsItsOriginalPeerRouteThroughDeferredDelivery(): void
    {
        $index = $this->registerIndex();
        $server = $this->makeServer();
        $confirmations = [];
        $server->setConnectionsSnapshotSink(static function (PeerConnectionsSnapshotDTO $snapshot, Closure $isCurrent) use (
            $index, &$confirmations,
        ): void {
            self::assertSame($snapshot->acceptKeys, $index->remoteAcceptKeys());
            self::assertTrue($isCurrent());
            $confirmations[] = [$snapshot, $isCurrent];
        });

        $remote = NodeIdentity::of('node-b', 'Node node-b', NodeRole::Master, []);
        $original = $this->makeActiveLink($server, $remote);
        $server->onConnectionsSnapshotReceived($original, new PeerConnectionsSnapshotDTO($remote->nodeId, ['ak-1']));
        self::assertSame('node-b', $index->nodeFor('ak-1'));
        self::assertCount(1, $confirmations);

        $replacement = $this->makeActiveLink($server, $remote);
        $server->onConnectionsSnapshotReceived($replacement, new PeerConnectionsSnapshotDTO($remote->nodeId, []));
        self::assertNull($index->nodeFor('ak-1'));
        self::assertCount(2, $confirmations);
        $delivered = [];
        foreach ($confirmations as [$snapshot, $isCurrent]) {
            if ($isCurrent()) {
                $delivered[] = $snapshot->acceptKeys;
            }
        }
        self::assertSame([[]], $delivered);
    }

    public function testAReceivedDeltaLandsInThisNodesIndex(): void
    {
        $index = $this->registerIndex();
        $server = $this->makeServer();
        $link = $this->makeLink($server);
        $server->onConnectionsSnapshotReceived($link, new PeerConnectionsSnapshotDTO('node-b', ['ak-1']));

        $server->onConnectionsDeltaReceived($link, new PeerConnectionsDeltaDTO('node-b', ['ak-2'], ['ak-1']));

        $this->assertNull($index->nodeFor('ak-1'));
        $this->assertSame('node-b', $index->nodeFor('ak-2'));
    }

    /**
     * A node that never registered an index is one whose daemon is not up yet, or is not a
     * daemon at all. Dropping the frame keeps a frame that arrived early from ending the loop.
     */
    public function testAnAnnouncementWithNoIndexRegisteredIsDropped(): void
    {
        $server = $this->makeServer();

        $server->onConnectionsSnapshotReceived(
            $this->makeLink($server),
            new PeerConnectionsSnapshotDTO('node-b', ['ak-1']),
        );

        $this->assertNull(Hilos::$cluster->clientConnections());
    }

    /**
     * The forward is executed, not re-routed: the sending node already decided, and deciding
     * again here is how a frame would loop or fan out twice.
     */
    public function testAForwardedClientSignalIsHandedToTheLocalSocket(): void
    {
        $sink = $this->registerSink();
        $server = $this->makeServer();

        $server->onClientSignalReceived(
            $this->makeLink($server),
            new PeerClientSignalDTO('node-b', 'node-a', 'ak-1', $this->innerSignal()),
        );

        $this->assertSame([['ak-1', 'room_renamed']], $sink->delivered);
    }

    /**
     * A frame addressed to somebody else is dropped rather than delivered: the accept key it
     * names belongs to another node's socket table, and any key of ours it happened to match
     * would be a different browser entirely.
     */
    public function testAClientSignalAddressedToAnotherNodeIsDropped(): void
    {
        $sink = $this->registerSink();
        $server = $this->makeServer();

        $server->onClientSignalReceived(
            $this->makeLink($server),
            new PeerClientSignalDTO('node-b', 'node-c', 'ak-1', $this->innerSignal()),
        );

        $this->assertSame([], $sink->delivered);
    }

    /**
     * An HTTP reply forwarded from the node the agent answered on is written here, to the
     * connection this node parked - handed to the sink as it arrived, not routed again.
     */
    public function testAForwardedHttpReplyIsHandedToTheLocalConnection(): void
    {
        $sink = $this->registerSink();
        $server = $this->makeServer();

        $server->onHttpReplyReceived($this->makeLink($server), new PeerHttpReplyDTO('node-b', 'node-a', $this->innerSignal()));

        $this->assertSame(['room_renamed'], $sink->httpReplies);
        $this->assertSame([], $sink->delivered);
    }

    /**
     * A reply addressed to another node names a connection parked in that node's HTTP server;
     * a correlation id here that happened to match it would be somebody else's download.
     */
    public function testAnHttpReplyAddressedToAnotherNodeIsDropped(): void
    {
        $sink = $this->registerSink();
        $server = $this->makeServer();

        $server->onHttpReplyReceived($this->makeLink($server), new PeerHttpReplyDTO('node-b', 'node-c', $this->innerSignal()));

        $this->assertSame([], $sink->httpReplies);
    }

    public function testAForwardedCommandReplyIsHandedToTheLocalConnection(): void
    {
        $sink = $this->registerSink();
        $server = $this->makeServer();

        $server->onCommandReplyReceived($this->makeLink($server), new PeerCommandReplyDTO('node-b', 'node-a', $this->innerSignal()));

        $this->assertSame(['room_renamed'], $sink->commandReplies);
        $this->assertSame([], $sink->delivered);
    }

    public function testACommandReplyAddressedToAnotherNodeIsDropped(): void
    {
        $sink = $this->registerSink();
        $server = $this->makeServer();

        $server->onCommandReplyReceived($this->makeLink($server), new PeerCommandReplyDTO('node-b', 'node-c', $this->innerSignal()));

        $this->assertSame([], $sink->commandReplies);
    }

    /**
     * A fan-out arrives undecided on purpose — the sending node could not know who here is
     * subscribed — so the receiving side is where it is expanded, against this node's own
     * registry and its own sockets.
     */
    public function testAReceivedFanoutIsHandedToThisNodeToExpand(): void
    {
        $sink = $this->registerSink();
        $server = $this->makeServer();

        $server->onClientFanoutReceived(
            $this->makeLink($server),
            new PeerClientFanoutDTO('node-b', $this->innerSignal()),
        );

        $this->assertSame([['node-b', 'room_renamed']], $sink->fannedOut);
    }

    /**
     * And it is expanded ONLY here: nothing is addressed and nothing is passed on. A receiver
     * that re-broadcast what it took in is the gossip echo phase-1 of this cluster died on, and
     * on a fan-out it would also deliver the signal to every browser more than once.
     */
    public function testAReceivedFanoutIsNotTurnedIntoAnAddressedDelivery(): void
    {
        $sink = $this->registerSink();
        $server = $this->makeServer();

        $server->onClientFanoutReceived(
            $this->makeLink($server),
            new PeerClientFanoutDTO('node-b', $this->innerSignal()),
        );

        $this->assertSame([], $sink->delivered);
    }

    public function testAConnectionDropIsDeliveredToTheLocalSink(): void
    {
        $sink = $this->registerSink();
        $server = $this->makeServer();

        $server->onConnectionDropReceived(
            $this->makeLink($server),
            new PeerConnectionDropDTO('node-b', ['ak-1', 'ak-2']),
        );

        $this->assertSame([['node-b', ['ak-1', 'ak-2']]], $sink->drops);
    }

    public function testAConnectionDropWithoutALocalSinkIsContained(): void
    {
        $server = $this->makeServer();
        $logFile = (string)tempnam(sys_get_temp_dir(), 'hilos-peer-drop-');
        Logger::setLogFile($logFile);

        try {
            $server->onConnectionDropReceived(
                $this->makeLink($server),
                new PeerConnectionDropDTO('node-b', ['ak-1']),
            );

            $this->assertStringContainsString(
                "Dropping peer connection drop from node 'node-b': no local client signal sink registered",
                (string)file_get_contents($logFile),
            );
        } finally {
            Logger::resetLogFile();
            unlink($logFile);
        }
    }

    public function testAPageAccessReassessIsDeliveredToTheLocalSink(): void
    {
        $sink = $this->registerSink();
        $server = $this->makeServer();

        $server->onPageAccessReassessReceived(
            $this->makeLink($server),
            new PeerPageAccessReassessDTO('node-b', $this->innerSignal()),
        );

        $this->assertSame([['node-b', 'room_renamed']], $sink->pageReassessments);
    }

    public function testAPageAccessReassessWithoutALocalSinkIsContained(): void
    {
        $server = $this->makeServer();
        $logFile = (string)tempnam(sys_get_temp_dir(), 'hilos-peer-reassess-');
        Logger::setLogFile($logFile);

        try {
            $server->onPageAccessReassessReceived(
                $this->makeLink($server),
                new PeerPageAccessReassessDTO('node-b', $this->innerSignal()),
            );

            $this->assertStringContainsString(
                "Dropping peer page access re-decision from node 'node-b': no local client signal sink registered",
                (string)file_get_contents($logFile),
            );
        } finally {
            Logger::resetLogFile();
            unlink($logFile);
        }
    }

    public function testAGroupLeaveAllIsDeliveredToTheLocalSink(): void
    {
        $sink = $this->registerSink();
        $server = $this->makeServer();

        $server->onGroupLeaveAllReceived($this->makeLink($server), new PeerGroupLeaveAllDTO('node-b', ['ak-1', 'ak-2']));

        $this->assertSame([['node-b', ['ak-1', 'ak-2']]], $sink->groupLeaves);
    }

    public function testAGroupLeaveAllWithoutALocalSinkIsContained(): void
    {
        $server = $this->makeServer();
        $logFile = (string)tempnam(sys_get_temp_dir(), 'hilos-peer-group-leave-');
        Logger::setLogFile($logFile);

        try {
            $server->onGroupLeaveAllReceived($this->makeLink($server), new PeerGroupLeaveAllDTO('node-b', ['ak-1']));

            $this->assertStringContainsString(
                "Dropping peer group leave-all from node 'node-b': no local client signal sink registered",
                (string)file_get_contents($logFile),
            );
        } finally {
            Logger::resetLogFile();
            unlink($logFile);
        }
    }

    /**
     * Builds the application signal a forwarded frame carries.
     *
     * @return SignalDTO One signal an agent would answer a browser with
     */
    private function innerSignal(): SignalDTO
    {
        return new SignalDTO(
            new SignalSource(SignalSource::AGENT),
            new SignalType('ws_user'),
            new SignalName('room_renamed'),
            new SignalData(['room' => 'Ada']),
        );
    }

    /**
     * Registers a stand-in for the daemon's client seam and hands it back.
     *
     * @return ClientSignalSink Sink recording the nodes it was asked to hand connections to
     */
    private function registerSink(): ClientSignalSink
    {
        $sink = new class implements ClientSignalSink {
            /** @var list<string> Nodes this one was asked to hand its connections to */
            public array $handedOverTo = [];

            /** @var list<array{0: string, 1: string}> Accept key and signal name of each delivery, in order */
            public array $delivered = [];

            /** @var list<array{0: string, 1: string}> Origin node and signal name of each fan-out, in order */
            public array $fannedOut = [];

            /** @var list<string> Signal name of each HTTP reply written here, in order */
            public array $httpReplies = [];

            /** @var list<string> Signal name of each command reply written here, in order */
            public array $commandReplies = [];

            /** @var list<array{0: string, 1: list<string>}> Received sibling drops */
            public array $drops = [];

            /** @var list<array{0: string, 1: string}> Received page re-decision announcements */
            public array $pageReassessments = [];

            /** @var list<array{0: string, 1: list<string>}> Received group leave-alls */
            public array $groupLeaves = [];

            /**
             * @param string $acceptKey Accept key of the connection to deliver to
             * @param SignalDTO $signal Signal to write to that connection
             */
            public function deliverSignalToClient(string $acceptKey, SignalDTO $signal, ?string $pageRecoveryDeliveryId = null): void
            {
                $this->delivered[] = [$acceptKey, $signal->signalName->getName()];
            }

            /**
             * @param string $originNodeId Id of the node the fan-out started on
             * @param SignalDTO $signal Signal to expand against this node's subscriptions
             */
            public function deliverFanoutToClients(string $originNodeId, SignalDTO $signal): void
            {
                $this->fannedOut[] = [$originNodeId, $signal->signalName->getName()];
            }

            /**
             * @param SignalDTO $signal HTTP_REPLY signal to write
             */
            public function deliverHttpReply(SignalDTO $signal): void
            {
                $this->httpReplies[] = $signal->signalName->getName();
            }

            /** @param SignalDTO $signal COMMAND_REPLY signal to write */
            public function deliverCommandReply(SignalDTO $signal): void
            {
                $this->commandReplies[] = $signal->signalName->getName();
            }

            /**
             * @param string $originNodeId Node that spent the rotation ticket
             * @param list<string> $acceptKeys Sibling keys to close
             */
            public function dropConnectionsForNode(string $originNodeId, array $acceptKeys): void
            {
                $this->drops[] = [$originNodeId, $acceptKeys];
            }

            /**
             * @param string $originNodeId Announcing node
             * @param SignalDTO $signal Announcement
             */
            public function deliverPageAccessReassess(string $originNodeId, SignalDTO $signal): void
            {
                $this->pageReassessments[] = [$originNodeId, $signal->signalName->getName()];
            }

            /**
             * @param string $originNodeId Announcing node
             * @param list<string> $acceptKeys Connections leaving every group
             */
            public function deliverGroupLeaveAll(string $originNodeId, array $acceptKeys): void
            {
                $this->groupLeaves[] = [$originNodeId, $acceptKeys];
            }

            /**
             * @param string $nodeId Node this one can now reach
             */
            public function handOverConnections(string $nodeId): void
            {
                $this->handedOverTo[] = $nodeId;
            }
        };
        Hilos::$cluster->registerClientConnections(new ClusterClientLocation('node-a'));
        Hilos::$cluster->registerClientSignalSink($sink);

        return $sink;
    }

    /**
     * Registers this node's connection index and hands it back.
     *
     * @return ClusterClientLocation Index the received announcements are applied to
     */
    private function registerIndex(): ClusterClientLocation
    {
        $index = new ClusterClientLocation('node-a');
        Hilos::$cluster->registerClientConnections($index);

        return $index;
    }

    /**
     * @return PeerServer Peer server of this node, listening on nothing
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
        );
    }

    /**
     * @param PeerServer $server Server the link belongs to
     * @return PeerLink Link over a bare socket, enough for the frame hand-off
     */
    private function makeLink(PeerServer $server): PeerLink
    {
        $socket = $this->makeSocket();

        return new PeerLink(
            $socket,
            $server,
            NodeIdentity::of('node-a', 'Node node-a', NodeRole::Master, []),
            dialer: false,
            transport: new PlainSocketTransport($socket),
        );
    }

    /**
     * @param PeerServer $server Server accepting the link
     * @param NodeIdentity $remote Identity confirmed by the handshake
     * @return PeerLink Current working route for the peer
     */
    private function makeActiveLink(PeerServer $server, NodeIdentity $remote): PeerLink
    {
        $link = $this->makeLink($server);
        new ReflectionMethod(PeerServer::class, 'addClient')->invoke($server, $link);
        new ReflectionMethod(PeerServer::class, 'attachClient')->invoke($server, $link);
        $link->activate($remote);
        $server->onHandshakeComplete($link, $remote);

        return $link;
    }

    /**
     * Creates a bare socket that satisfies the link constructor without any I/O.
     *
     * @return Socket Unconnected socket kept alive for the case's lifetime
     */
    private function makeSocket(): Socket
    {
        $socket = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        $this->assertNotFalse($socket);
        $this->sockets[] = $socket;

        return $socket;
    }
}
