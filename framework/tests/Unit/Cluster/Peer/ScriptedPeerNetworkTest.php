<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\ClusterNode;
use Hilos\Cluster\MembershipObserver;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerHandshakeLimits;
use Hilos\Cluster\Peer\DTO\PeerHelloDTO;
use Hilos\Cluster\Peer\DTO\PeerNodeEntry;
use Hilos\Cluster\Peer\DTO\PeerPingDTO;
use Hilos\Cluster\Peer\DTO\PeerPongDTO;
use Hilos\Cluster\Peer\DTO\PeerWelcomeDTO;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\Session\PeerSessionEnvelope;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Constants\EnvConstants;
use Hilos\Core\Daemon\ContainedFailure;
use Hilos\Core\Daemon\ContainedFailureSink;
use Hilos\Core\Router\SignalRouter;
use Hilos\Hilos;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Throwable;

/** Exercise real peer servers through the same network controls that a fault scenario uses. */
final class ScriptedPeerNetworkTest extends TestCase
{
    private const int BYTES_PER_MIB = 1024 * 1024;

    private ScriptedPeerNetwork $network;
    /** @var array<string, list<Throwable>> Failures each node contained and reported, in order */
    private array $reported = [];

    /** Start both nodes under the catalog handshake limits. */
    protected function setUp(): void
    {
        $this->network = new ScriptedPeerNetwork(catalogDefaults: [
            EnvConstants::CLUSTER_SESSION_RESEND_WINDOW_BYTES,
            EnvConstants::CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES,
            EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES,
        ]);
        $this->network->addNode('a');
        $this->network->addNode('b');
    }

    protected function tearDown(): void
    {
        $this->network->close();
    }

    /** Idle links stay silent until a real ping elicits the first pong and trips the cut. */
    public function testHandshakeJoinsEachNodesMembership(): void
    {
        $pipe = $this->network->link('a', 'b');
        $this->network->run();

        $defaults = new PeerHandshakeLimits(64 * self::BYTES_PER_MIB, 8 * self::BYTES_PER_MIB, 1024 * self::BYTES_PER_MIB);
        self::assertEquals($defaults, PeerHelloDTO::fromJson($pipe->deliveredFrames('a')[0])->limits);
        self::assertEquals($defaults, PeerWelcomeDTO::fromJson($pipe->deliveredFrames('b')[0])->limits);
        self::assertSame(['b'], $this->neighbors('a'));
        self::assertSame(['a'], $this->neighbors('b'));
        self::assertSame(['b'], $this->network->membership('a')->joined);
        self::assertSame(['a'], $this->network->membership('b')->joined);
        $events = $this->network->journal();
        self::assertSame(['p1 open a>b', 'p1 a>b peer_hello', 'p1 b>a peer_welcome'], array_slice($events, 0, 3));
        $this->network->run();
        self::assertSame($events, $this->network->journal());

        $pipe->cutAfterFirst('b', PeerPongDTO::MESSAGE_TYPE);
        $this->network->within('a', fn () => $this->network->server('a')->getClients()[0]->sendFrame(new PeerPingDTO()));
        $this->network->run();
        self::assertSame(
            ['p1 a>b peer_ping', 'p1 cut', 'p1 b>a peer_pong', 'a closed p1', 'b closed p1'],
            array_slice($this->network->journal(), count($events)),
        );
    }

    /**
     * @param string $dialer Node initiating this attempt
     * @param string $acceptor Node answering this attempt
     */
    #[TestWith(['a', 'b'], 'the sender whose limits exceed the ceiling dials')]
    #[TestWith(['b', 'a'], 'the receiver whose ceiling is too low dials')]
    public function testOneIncompatibleDirectionRefusesTheLinkAtBothNodes(string $dialer, string $acceptor): void
    {
        $logs = [];
        try {
            foreach (['a', 'b'] as $id) {
                $file = tempnam(sys_get_temp_dir(), 'hilos-peer-limits-');
                self::assertIsString($file);
                $logs[$id] = $file;
            }
            $this->configureHandshakeNodes(96, $logs['a'], $logs['b']);
            foreach (['a', 'b'] as $id) {
                self::assertSame([], $this->neighbors($id));
                self::assertSame([], $this->network->membership($id)->joined);
            }

            $pipe = $this->network->link($dialer, $acceptor);
            $this->network->run();

            self::assertCount(1, $pipe->deliveredFrames($dialer));
            self::assertCount(1, $pipe->deliveredFrames($acceptor));
            self::assertFalse(PeerWelcomeDTO::fromJson($pipe->deliveredFrames($acceptor)[0])->keepNew);
            self::assertTrue($pipe->isCut());

            foreach ([$dialer => $acceptor, $acceptor => $dialer] as $id => $peer) {
                self::assertSame([], $this->neighbors($id));
                self::assertSame([], $this->network->membership($id)->joined);
                self::assertSame([], $this->network->membership($id)->left);
                self::assertNull($this->network->server($id)->sessionClaimFor($peer));
                self::assertSame([], $this->network->server($id)->getClients());
                $lines = file($logs[$id], FILE_IGNORE_NEW_LINES);
                self::assertIsArray($lines);
                $refusals = array_values(array_filter($lines, static fn (string $line): bool => str_contains($line, 'Incompatible peer limits')));
                self::assertCount(1, $refusals, "Refusal log for node {$id}");
                $event = $id === $acceptor ? 'refused' : 'dropped';
                $reason = "Incompatible peer limits at node {$id}: a -> b: "
                    . 'CLUSTER_SESSION_RESEND_WINDOW_BYTES=134217728 + CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES=8388608 '
                    . 'exceeds SOCKET_JSON_FRAME_MAX_BYTES=100663296 bytes; raise SOCKET_JSON_FRAME_MAX_BYTES on b to at least 142606336 bytes';
                self::assertStringEndsWith("Peer link {$event}: {$reason}", $refusals[0]);
                self::assertSame($reason, $this->network->server($id)->lastHandshakeRefusal($peer));
            }
        } finally {
            try {
                $this->network->close();
            } finally {
                foreach ($logs as $file) {
                    unlink($file);
                }
            }
        }
    }

    /** A receiver may set its ceiling to exactly the sender's resend window plus write buffer. */
    public function testDifferentLimitsJoinWhenOneDirectionExactlyFits(): void
    {
        $this->configureHandshakeNodes(136);
        $this->network->restart('a');
        $this->network->restart('b');

        $pipe = $this->network->link('a', 'b');
        $this->network->run();

        self::assertEquals(
            new PeerHandshakeLimits(128 * self::BYTES_PER_MIB, 8 * self::BYTES_PER_MIB, 160 * self::BYTES_PER_MIB),
            PeerHelloDTO::fromJson($pipe->deliveredFrames('a')[0])->limits,
        );
        $welcome = PeerWelcomeDTO::fromJson($pipe->deliveredFrames('b')[0]);
        self::assertEquals(
            new PeerHandshakeLimits(64 * self::BYTES_PER_MIB, 8 * self::BYTES_PER_MIB, 136 * self::BYTES_PER_MIB),
            $welcome->limits,
        );
        self::assertTrue($welcome->keepNew);
        self::assertSame(['b'], $this->neighbors('a'));
        self::assertSame(['a'], $this->neighbors('b'));
        self::assertSame(['b'], $this->network->membership('a')->joined);
        self::assertSame(['a'], $this->network->membership('b')->joined);
    }

    /** A quiet parser portion can still have a ping behind it and an incomplete one after that. */
    public function testRunAnswersAPingBehindSeveralPortionsOfPongs(): void
    {
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $before = count($pipe->deliveredFrames('b'));
        $next = new PeerPingDTO('next')->toJson();
        $pipe->dialerEnd()->write(
            str_repeat(new PeerPongDTO()->toJson() . "\n", 192) . new PeerPingDTO('last')->toJson() . "\n" . $next,
        );
        $this->network->run();
        self::assertSame([new PeerPongDTO('last')->toJson()], array_slice($pipe->deliveredFrames('b'), $before));

        $pipe->dialerEnd()->write("\n");
        $this->network->run();
        self::assertSame([new PeerPongDTO('next')->toJson()], array_slice($pipe->deliveredFrames('b'), $before + 1));
    }

    /** The last buffered portion dispatches the announcement before a fresh transport probe finds EOF. */
    public function testRunDrainsBufferedInputAndProbesForEofAfterACut(): void
    {
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $announce = PeerTestMembership::change(3, new PeerNodeEntry('c', 'Node c', NodeRole::Master, [], null));
        $next = $this->network->server('b')->sessionClaimFor('a')->receivedThrough + 1;
        $line = PeerSessionWire::line(PeerSessionEnvelope::numbered($next, 0, $announce->toJson()));
        $pipe->dialerEnd()->write(str_repeat(new PeerPongDTO()->toJson() . "\n", 192) . $line . "\n");
        $this->network->within('b', $this->network->server('b')->onTick(...));
        $pipe->cut();
        $this->network->run();
        $this->network->outlast('a', 'b');
        $this->network->outlast('b', 'a');

        self::assertContains('c', $this->network->within('b', static fn () => array_column(Hilos::$cluster->registry()->snapshot(), 'nodeId')));
        self::assertSame(['b'], $this->network->membership('a')->left);
        self::assertSame(['a'], $this->network->membership('b')->left);
        foreach (['a', 'b'] as $id) {
            self::assertCount(0, $this->network->within($id, $this->network->server($id)->getClients(...)));
        }
    }

    /** Both announcements reach the journal before the receiver drops the link on the missing node entry. */
    public function testJournalRecordsAnAnnouncementRejectedByTheReceiver(): void
    {
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $before = count($this->network->journal());
        $announce = PeerTestMembership::change(3, new PeerNodeEntry('c', 'Node c', NodeRole::Master, [], null));
        $next = $this->network->server('b')->sessionClaimFor('a')->receivedThrough + 1;
        $line = PeerSessionWire::line(PeerSessionEnvelope::numbered($next, 0, $announce->toJson()));
        $missingNode = PeerSessionWire::line(PeerSessionEnvelope::numbered($next + 1, 0, '{"type":"peer_topic_change"}'));
        $pipe->dialerEnd()->write($line . "\n" . $missingNode . "\n");
        $this->network->run();
        $this->network->outlast('a', 'b');
        $this->network->outlast('b', 'a');

        self::assertContains('c', $this->network->within('b', static fn () => array_column(Hilos::$cluster->registry()->snapshot(), 'nodeId')));
        self::assertSame(['b'], $this->network->membership('a')->left);
        self::assertSame(['a'], $this->network->membership('b')->left);
        self::assertSame(
            ['p1 a>b peer_topic_change', 'p1 a>b peer_topic_change', 'p1 cut', 'b closed p1', 'a closed p1'],
            array_slice($this->network->journal(), $before),
        );
    }

    /** The journal observes only lines with a wire type while both pings and the empty line reach the real reader. */
    public function testBlankLineBetweenPingsPreservesBothReplies(): void
    {
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $before = count($this->network->journal());
        $first = new PeerPingDTO('first')->toJson();
        $last = new PeerPingDTO('last')->toJson();
        $pipe->dialerEnd()->write($first . "\n\n" . $last . "\n");
        $this->network->run();

        self::assertSame([$first, '', $last], array_slice($pipe->deliveredFrames('a'), -3));
        self::assertSame([new PeerPongDTO('first')->toJson(), new PeerPongDTO('last')->toJson()], array_slice($pipe->deliveredFrames('b'), -2));
        self::assertSame(
            ['p1 a>b peer_ping', 'p1 a>b peer_ping', 'p1 b>a peer_pong', 'p1 b>a peer_pong'],
            array_slice($this->network->journal(), $before),
        );
        self::assertSame(['b'], $this->neighbors('a'));
        self::assertSame(['a'], $this->neighbors('b'));
    }

    /** The written prefix reaches b after the cut, both routes go, and both sessions report departure once they run out. */
    public function testCutAfterAnEstablishedNodesNthFrame(): void
    {
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame(['b'], $this->network->membership('a')->joined);
        self::assertSame(['a'], $this->network->membership('b')->joined);
        $limit = count($pipe->deliveredFrames('a')) + 1;
        $beforeCut = count($this->network->journal());
        $pipe->cutAfter('a', $limit);
        $this->network->within('a', function (): void {
            $link = $this->network->server('a')->getClients()[0];
            $link->sendFrame(new PeerPingDTO('last'));
            $link->sendFrame(new PeerPingDTO('lost'));
        });
        $this->network->run();

        $frames = $pipe->deliveredFrames('a');
        self::assertCount($limit, $frames);
        self::assertSame(new PeerPingDTO('last')->toJson(), $frames[$limit - 1]);
        self::assertSame([], $this->network->membership('a')->left);
        $this->network->outlast('a', 'b');
        $this->network->outlast('b', 'a');
        self::assertSame(['b'], $this->network->membership('a')->left);
        self::assertSame(['a'], $this->network->membership('b')->left);
        self::assertSame([], $this->neighbors('a'));
        self::assertSame([], $this->neighbors('b'));
        self::assertSame(['p1 cut', 'p1 a>b peer_ping', 'b closed p1', 'a closed p1'], array_slice($this->network->journal(), $beforeCut));
    }

    /** The withheld welcome keeps the dialer out of the link the acceptor took on the hello, and does not keep run spinning. */
    public function testHoldAndReleaseOneDirectionOfTheHandshake(): void
    {
        $pipe = $this->network->link('a', 'b');
        $pipe->hold('b');
        $this->network->run();
        self::assertSame([], $this->neighbors('a'));
        self::assertSame(['a'], $this->neighbors('b'));
        self::assertSame(['p1 open a>b', 'p1 a>b peer_hello'], $this->network->journal());

        $pipe->release('b');
        $this->network->run();
        self::assertSame(['b'], $this->neighbors('a'));
        self::assertSame(['a'], $this->neighbors('b'));
    }

    public function testNamedNodesTakeTheirTurnsAloneOnALinkHeldFromItsFirstByte(): void
    {
        $pipe = $this->network->link('a', 'b', held: true);
        $this->network->run();
        self::assertSame(['p1 open a>b'], $this->network->journal());
        self::assertSame([], [...$this->neighbors('a'), ...$this->neighbors('b')]);

        self::assertNotNull($pipe->releaseFrame('a'));
        $this->network->run('a');
        self::assertSame(['p1 open a>b'], $this->network->journal(), 'B has not had its turn');
        $this->network->run('b');
        self::assertSame(['p1 open a>b', 'p1 a>b peer_hello'], $this->network->journal());
        self::assertSame(['a'], $this->neighbors('b'));
        self::assertSame([], $this->neighbors('a'), 'The answer of B is still in flight');
    }

    /** @return array<string, array{string, string}> Both orientations of the second connection */
    public static function duplicateDialers(): array
    {
        return ['same dialer' => ['a', 'b'], 'other dialer' => ['b', 'a']];
    }

    /**
     * @param string $dialer Opener of the second connection
     * @param string $acceptor Receiver of the second hello
     */
    #[DataProvider('duplicateDialers')]
    public function testDuplicateConnectionSettlesWithOneRoute(string $dialer, string $acceptor): void
    {
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $second = $this->network->link($dialer, $acceptor);
        $this->network->run();

        self::assertSame(['b'], $this->neighbors('a'));
        self::assertSame(['a'], $this->neighbors('b'));
        self::assertNotSame($first->isCut(), $second->isCut());
        foreach (['a', 'b'] as $id) {
            self::assertCount(1, $this->network->within($id, fn () => $this->network->server($id)->getClients()));
        }
        $closed = $first->isCut() ? 'p1' : 'p2';
        self::assertContains("a closed {$closed}", $this->network->journal());
        self::assertContains("b closed {$closed}", $this->network->journal());
    }

    /** Peers observe the lost incarnation once its session runs out, and join the replacement through an explicit link. */
    public function testRestartRequiresANewConnection(): void
    {
        $this->network->link('a', 'b');
        $this->network->run();
        $before = count($this->network->journal());
        $old = $this->network->server('b');
        $this->network->restart('b');
        self::assertNotSame($old, $this->network->server('b'));
        self::assertSame([], $this->network->membership('b')->joined);
        $this->network->run();
        self::assertSame([], $this->network->membership('a')->left);
        $this->network->outlast('a', 'b');
        self::assertSame(['b'], $this->network->membership('a')->left);
        self::assertSame([], $this->neighbors('a'));
        self::assertSame(['p1 cut', 'b closed p1', 'b restarted', 'a closed p1'], array_slice($this->network->journal(), $before));

        $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame(['b', 'b'], $this->network->membership('a')->joined);
        self::assertSame(['a'], $this->network->membership('b')->joined);
    }

    /** Restarting the middle node drops both local handles while its neighbors keep their old routes. */
    public function testSilentRestartLeavesNeighborsLinkedToTheOldIncarnation(): void
    {
        $this->network->addNode('c');
        $first = $this->network->link('a', 'b');
        $second = $this->network->link('b', 'c');
        $this->network->run();
        $old = $this->network->server('b');
        $before = count($this->network->journal());

        $this->network->restart('b', silently: true);
        $this->network->run();

        self::assertSame(
            ['p1 vanished b', 'p2 vanished b', 'b closed p1', 'b closed p2', 'b restarted'],
            array_slice($this->network->journal(), $before),
        );
        self::assertCount(0, $old->getClients());
        self::assertNotSame($old, $this->network->server('b'));
        self::assertSame([], $this->neighbors('b'));
        self::assertFalse($first->dialerEnd()->isEndOfStream());
        self::assertFalse($second->acceptorEnd()->isEndOfStream());
        foreach (['a', 'c'] as $id) {
            self::assertSame(['b'], $this->neighbors($id));
            self::assertSame([], $this->network->membership($id)->left);
        }
    }

    /**
     * A stopping node departs nobody by its own closes, but links that already fell silent end their sessions as it
     * stops, and those departures can fail: the failure is the session owner's and is reported, not raised to the
     * restart; both old links still close, and the replacement serves a new handshake.
     */
    public function testRestartReplacesTheNodeAfterADepartureObserverThrows(): void
    {
        $first = $this->connectWithFailingObserver($this->network);
        $this->silenceLinks($this->network, 'a');
        $old = $this->network->server('a');
        $this->collectReports($this->network, 'a');
        $this->network->restart('a');

        self::assertSame($first, $this->reported['a'][0] ?? null, 'The first departure failure is reported');
        self::assertCount(0, $old->getClients());
        self::assertNotSame($old, $this->network->server('a'));
        $this->network->run();
        $this->network->outlast('b', 'a');
        $this->network->outlast('c', 'a');
        self::assertSame(['a'], $this->network->membership('b')->left);
        self::assertSame(['a'], $this->network->membership('c')->left);
        $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame(['b'], $this->network->membership('a')->joined);
        self::assertSame(['a', 'a'], $this->network->membership('b')->joined);
    }

    /**
     * Departure observers that throw as the nodes close are reported by their nodes and raise nothing: later links and
     * nodes are cleaned up and the calling environment is restored.
     */
    public function testCloseFinishesAllNodesAfterDepartureObserversThrow(): void
    {
        $outer = [Hilos::$env, Hilos::$cluster, Hilos::$sr, Hilos::$rt];
        $buffer = EnvConstants::SOCKET_READ_BUFFER_SIZE->name;
        putenv($buffer . '=4096');
        $network = new ScriptedPeerNetwork();
        try {
            $network->addNode('a');
            $network->addNode('b');
            $first = $this->connectWithFailingObserver($network);
            $other = $this->createStub(MembershipObserver::class);
            $other->method('onNodeLeft')->willThrowException(new RuntimeException('later node'));
            $network->within('b', static fn () => Hilos::$cluster->registerMembershipObserver($other));
            $this->silenceLinks($network, 'a');
            $this->silenceLinks($network, 'b');
            $servers = [$network->server('a'), $network->server('b'), $network->server('c')];
            $this->collectReports($network, 'a');
            $this->collectReports($network, 'b');
            $network->close();

            self::assertSame($first, $this->reported['a'][0] ?? null, 'The first departure failure is reported');
            self::assertSame('later node', ($this->reported['b'][0] ?? null)?->getMessage());
            self::assertSame($outer, [Hilos::$env, Hilos::$cluster, Hilos::$sr, Hilos::$rt]);
            self::assertSame('4096', getenv($buffer));
            foreach ($servers as $server) {
                self::assertCount(0, $server->getClients());
            }
        } finally {
            $network->close();
        }
    }

    /** Every node sees both neighbors under its own cluster context. */
    public function testThreeNodeMesh(): void
    {
        $this->network->addNode('c');
        $ab = $this->network->link('a', 'b');
        $this->network->link('b', 'c');
        $ca = $this->network->link('c', 'a');
        $this->network->run();

        self::assertEqualsCanonicalizing(['b', 'c'], $this->neighbors('a'));
        self::assertEqualsCanonicalizing(['a', 'c'], $this->neighbors('b'));
        self::assertEqualsCanonicalizing(['a', 'b'], $this->neighbors('c'));

        $ca->cut();
        $ab->cut();
        self::assertSame(['p3 cut', 'p1 cut'], array_slice($this->network->journal(), -2));
    }

    /** Fresh servers produce the same transcript through a duplicate, a partial handshake and a restart. */
    public function testScenarioJournalIsRepeatable(): void
    {
        $scenario = static function (): array {
            $network = new ScriptedPeerNetwork();
            try {
                foreach (['a', 'b', 'c'] as $id) {
                    $network->addNode($id);
                }
                $network->link('a', 'b');
                $network->link('b', 'c');
                $network->run();
                $network->link('b', 'a');
                $pipe = $network->link('a', 'c');
                $pipe->cutAfter('a', 3);
                $network->run();
                self::assertCount(3, $pipe->deliveredFrames('a'));
                self::assertContains('p4 cut', $network->journal());
                $network->restart('c');
                $network->run();
                $network->link('a', 'c');
                $network->run();
                self::assertSame(['a'], $network->within('c', fn () => $network->server('c')->linkedNodeIds()));
                return $network->journal();
            } finally {
                $network->close();
            }
        };

        self::assertSame($scenario(), $scenario());
    }

    /** Nested turns restore the caller's facade and log, and closing restores the process settings. */
    public function testWithinAndCloseRestoreTheCallingEnvironment(): void
    {
        Hilos::$cluster = new ClusterContext();
        Hilos::$sr = new SignalRouter();
        Hilos::$rt = $this->createStub(RtContext::class);
        putenv('SOCKET_READ_BUFFER_SIZE=4096');
        $outer = [Hilos::$env, Hilos::$cluster, Hilos::$sr, Hilos::$rt];
        $previousBuffer = getenv('SOCKET_READ_BUFFER_SIZE');
        $previousId = getenv('CLUSTER_NODE_ID');
        $router = new SignalRouter();
        $rt = $this->createStub(RtContext::class);
        $writeBuffer = EnvConstants::CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES->name;
        $previousWriteBuffer = getenv($writeBuffer);
        putenv($writeBuffer . '=4194304');
        $previousLogFile = new ReflectionProperty(Logger::class, 'logFile')->getValue();
        $logs = [];
        $network = new ScriptedPeerNetwork(catalogDefaults: [EnvConstants::CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES]);
        try {
            foreach (['node', 'shared'] as $name) {
                $file = tempnam(sys_get_temp_dir(), 'hilos-peer-within-');
                self::assertIsString($file);
                $logs[$name] = $file;
            }
            self::assertFalse(getenv($writeBuffer));
            $network->addNode('a', logFile: $logs['node']);
            $network->addNode('b', NodeRole::Slave, ['render'], $router, $rt);
            self::assertSame($previousId, getenv('CLUSTER_NODE_ID'));

            Logger::resetLogFile();
            $this->expectOutputRegex('/Warning from node b without a shared log/');
            $network->within('a', static function () use ($network): void {
                $network->within('b', static fn () => Logger::warning('Warning from node b without a shared log'));
            });

            Logger::setLogFile($logs['shared']);
            try {
                $network->within('a', static function () use ($network, $router, $rt): void {
                    $a = Hilos::$cluster;
                    try {
                        $network->within('b', static function () use ($network, $a, $router, $rt): void {
                            self::assertInstanceOf(ClusterContext::class, Hilos::$cluster);
                            self::assertNotSame($a, Hilos::$cluster);
                            $id = Hilos::$cluster->identity();
                            self::assertSame('b', $id->nodeId);
                            self::assertSame('Node b', $id->name);
                            self::assertSame(NodeRole::Slave, $id->role);
                            self::assertSame(['render'], $id->capabilities);
                            self::assertNull($id->address);
                            self::assertSame($router, Hilos::$sr);
                            self::assertSame($rt, Hilos::$rt);
                            $network->within('a', static fn () => Logger::warning('Warning from node a during reentry'));
                            Logger::warning('Warning from node b before throwing');
                            throw new RuntimeException('end of turn');
                        });
                    } finally {
                        self::assertSame($a, Hilos::$cluster);
                        self::assertNull(Hilos::$sr);
                        self::assertNull(Hilos::$rt);
                        Logger::warning('Warning from node a after the nested turn');
                    }
                });
                self::fail('The node swallowed the exception');
            } catch (RuntimeException $e) {
                self::assertSame('end of turn', $e->getMessage());
            }
            Logger::warning('Warning outside node turns');
            $network->within('b', static fn () => Logger::warning('Warning from node b during a direct turn'));
            $network->restart('a');
            $network->within('a', static fn () => Logger::warning('Warning from node a after restart'));
            $network->close();
            self::assertSame('4194304', getenv($writeBuffer));

            $nodeLog = file_get_contents($logs['node']);
            $sharedLog = file_get_contents($logs['shared']);
            self::assertIsString($nodeLog);
            self::assertIsString($sharedLog);
            self::assertStringContainsString('Warning from node b before throwing', $sharedLog);
            self::assertStringContainsString('Warning from node b during a direct turn', $sharedLog);
            self::assertStringContainsString('Warning outside node turns', $sharedLog);
            self::assertStringNotContainsString('Warning from node a', $sharedLog);
            self::assertStringContainsString('Warning from node a during reentry', $nodeLog);
            self::assertStringContainsString('Warning from node a after the nested turn', $nodeLog);
            self::assertStringContainsString('Warning from node a after restart', $nodeLog);
            self::assertStringNotContainsString('Warning from node b', $nodeLog);
            self::assertStringNotContainsString('Warning outside node turns', $nodeLog);
        } finally {
            try {
                $network->close();
            } finally {
                putenv($previousWriteBuffer === false ? $writeBuffer : $writeBuffer . '=' . $previousWriteBuffer);
                if ($previousLogFile === null) {
                    Logger::resetLogFile();
                } else {
                    Logger::setLogFile($previousLogFile);
                }
                foreach ($logs as $file) {
                    unlink($file);
                }
            }
        }

        self::assertSame($outer, [Hilos::$env, Hilos::$cluster, Hilos::$sr, Hilos::$rt]);
        self::assertSame($previousBuffer, getenv('SOCKET_READ_BUFFER_SIZE'));
        self::assertSame($previousId, getenv('CLUSTER_NODE_ID'));
    }

    /**
     * @param int $bFrameMiB Node b's receive ceiling in MiB
     * @param ?string $aLog Node a's log file
     * @param ?string $bLog Node b's log file
     */
    private function configureHandshakeNodes(int $bFrameMiB, ?string $aLog = null, ?string $bLog = null): void
    {
        $this->network->close();
        $this->network = new ScriptedPeerNetwork();
        $this->network->addNode('a', startupSettings: [
            EnvConstants::CLUSTER_SESSION_RESEND_WINDOW_BYTES->name => (string)(128 * self::BYTES_PER_MIB),
            EnvConstants::CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES->name => (string)(8 * self::BYTES_PER_MIB),
            EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES->name => (string)(160 * self::BYTES_PER_MIB),
            EnvConstants::CLUSTER_SESSION_AFTER_HOLD_MAX_BYTES->name => (string)(128 * self::BYTES_PER_MIB),
        ], logFile: $aLog);
        $this->network->addNode('b', startupSettings: [
            EnvConstants::CLUSTER_SESSION_RESEND_WINDOW_BYTES->name => (string)(64 * self::BYTES_PER_MIB),
            EnvConstants::CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES->name => (string)(8 * self::BYTES_PER_MIB),
            EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES->name => (string)($bFrameMiB * self::BYTES_PER_MIB),
            EnvConstants::CLUSTER_SESSION_AFTER_HOLD_MAX_BYTES->name => (string)(64 * self::BYTES_PER_MIB),
        ], logFile: $bLog);
    }

    /**
     * @param ScriptedPeerNetwork $network Network with nodes a and b
     * @return RuntimeException The first of two distinct departure failures on a
     */
    private function connectWithFailingObserver(ScriptedPeerNetwork $network): RuntimeException
    {
        $network->addNode('c');
        $network->link('a', 'b');
        $network->link('a', 'c');
        $network->run();
        self::assertSame(['b', 'c'], $network->membership('a')->joined);
        $first = new RuntimeException('first departure');
        $observer = $this->createStub(MembershipObserver::class);
        $observer->method('onNodeLeft')->willReturnCallback(static function (ClusterNode $node) use ($first): void {
            throw $node->nodeId === 'b' ? $first : new RuntimeException('later departure');
        });
        $network->within('a', static fn () => Hilos::$cluster->registerMembershipObserver($observer));
        return $first;
    }

    /**
     * @param ScriptedPeerNetwork $network Network holding the node
     * @param string $id Node whose contained failures to collect instead of a master that would hear them
     */
    private function collectReports(ScriptedPeerNetwork $network, string $id): void
    {
        $sink = $this->createStub(ContainedFailureSink::class);
        $sink->method('reportContainedFailure')->willReturnCallback(function (ContainedFailure $report) use ($id): void {
            $this->reported[$id][] = $report->failure;
        });
        $network->server($id)->setContainedFailureSink($sink);
    }

    /**
     * Every link of the node has heard nothing for the link timeout: each closes on its own silence, and with no other
     * link of that start heard, its close ends the session.
     *
     * @param ScriptedPeerNetwork $network Network holding the node
     * @param string $id Node whose links fall silent
     */
    private function silenceLinks(ScriptedPeerNetwork $network, string $id): void
    {
        $network->within($id, static function () use ($network, $id): void {
            foreach ($network->server($id)->getClients() as $link) {
                Closure::bind(function (): void {
                    $this->lastHeardAt -= $this->linkTimeoutSec;
                    $this->onTick();
                }, $link, PeerLink::class)();
            }
        });
    }

    /**
     * @param string $id Node whose server owns the routes
     * @return list<string> Active remote node ids
     */
    private function neighbors(string $id): array
    {
        return $this->network->within($id, fn () => $this->network->server($id)->linkedNodeIds());
    }
}
