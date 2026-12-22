<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Closure;
use Hilos\API\Router\HttpRouter;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\DTO\AnalyticsJournalAppendSignalData;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Client\HttpClient;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Socket\Server\HttpServer;
use Hilos\Socket\Transport\PlainSocketTransport;
use Hilos\Tests\Unit\Cluster\Peer\PeerWaiterScenario;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\TestWith;
use Socket;
use WeakReference;
use Hilos\Core\Agent\Daemon\AgentStartSink;
use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Cluster\AgentSignalMesh;
use Hilos\Cluster\AgentSignalSink;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Placement\AgentLocation;
use Hilos\Cluster\WorkerPlacement;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Agent\Exception\AgentDaemonCreationFailedException;
use Hilos\Core\Agent\Exception\AgentException;
use Hilos\Core\Daemon\AgentDeliveryOutcome;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Router\Destination\AgentAddressedDestination;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\Destination\Destination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Tests\Unit\Cluster\Peer\PeerSignalDTOTest;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestMarkers;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestTls;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The one door a node hands an agent signal out of, watched through its own port (HIL-851).
 *
 * {@see PeerServer::sendSignalToNode()} is how a signal reaches an agent on another node, and
 * until this file nothing pinned it beyond the shape of the frame it wraps
 * ({@see PeerSignalDTOTest}): the class is final, its constructor wants a socket, and the
 * addressee is picked by walking live links. {@see AgentSignalMesh} is the seam that makes the
 * send observable without opening any of that — the outbound mirror of {@see AgentSignalSink},
 * and the tenth port of the same family.
 *
 * The cases drive the ORDINARY pass, {@see DaemonManager::dispatchSignals()}, rather than the
 * delivery on its own: calling the delivery directly would prove it can send, while what is
 * owed here is that exactly one frame leaves during normal work. The outcome is read off
 * {@see DaemonManagerAgentSignalPeerTestManager::$outcomes} and never inferred from what the
 * pass does next — those reactions are a behavior of their own, held to account by
 * {@see DaemonManagerPlacedFanOutTest}, and reading through them would go red on its edits.
 *
 * What stays out of reach is the origin stamp: the local node id goes into the frame inside
 * PeerServer, behind the seam, so only a live multi-node run can show it.
 */
final class DaemonManagerAgentSignalPeerTest extends TestCase
{
    private const string AGENT_TYPE = DaemonManagerAgentSignalPeerTestRouter::AGENT_TYPE;

    private const string AGENT_INDEX = DaemonManagerAgentSignalPeerTestRouter::AGENT_INDEX;

    private const string REMOTE_NODE = 'node-B';

    private const string SIGNAL_NAME = 'agent_signal_peer_noop';

    protected function tearDown(): void
    {
        Hilos::$sr = null;
        Hilos::$cluster = null;

        parent::tearDown();
    }

    /**
     * The whole point of the port in one case: the agent runs elsewhere, so one frame leaves and
     * this node's workers are left alone.
     */
    public function testAnAgentOnAnotherNodeIsReachedWithExactlyOneFrameAndNoLocalDelivery(): void
    {
        $manager = $this->clusteredManager();
        $this->placeTheAgent(AgentLocation::onNode(self::REMOTE_NODE));

        $this->queueSignalForTheAgent();
        $manager->drainQueue();

        $this->assertCount(1, $manager->mesh->frames);
        $this->assertSame([], $manager->workerServer->deliveries);
        $this->assertSame([AgentDeliveryOutcome::Delivered], $manager->outcomes);
    }

    /**
     * The frame names the node the placement picked and carries the address the router resolved,
     * signal and all - a send that reached the port with anything else in it would be a frame
     * arriving at the wrong agent, which no assertion on the count can see.
     */
    public function testTheFrameCarriesTheTargetNodeTheAgentAddressAndTheSignal(): void
    {
        $manager = $this->clusteredManager();
        $this->placeTheAgent(AgentLocation::onNode(self::REMOTE_NODE));
        $payload = $this->queueSignalForTheAgent();

        $manager->drainQueue();

        $frame = $manager->mesh->frames[0] ?? null;
        $this->assertNotNull($frame);
        $this->assertSame(self::REMOTE_NODE, $frame['targetNodeId']);
        $this->assertSame(self::AGENT_TYPE, $frame['agentType']);
        $this->assertSame(self::AGENT_INDEX, $frame['agentIndex']);
        $this->assertSame(self::SIGNAL_NAME, $frame['signal']->signalName->getName());
        // The pass builds the DTO itself, so the payload is what identity can be asked about -
        // and it is the half a wrong frame would carry from another signal.
        $this->assertSame($payload, $frame['signal']->data);
    }

    /**
     * A dead link is the port's own answer, not a missing one: the frame was built and addressed,
     * and only then found nobody to carry it. Standing a real peer server with no links in the
     * port's place would show the absence of a delivery and nothing about the frame.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testADeadLinkReturnsAnOutcomeForAConfirmedSignal(bool $confirmed): void
    {
        $manager = $this->clusteredManager();
        $manager->mesh->linkIsDead = true;
        $this->placeTheAgent(AgentLocation::onNode(self::REMOTE_NODE));

        $this->queueSignalForTheAgent($confirmed ? SignalTypeConstants::AGENT_SIGNAL : self::SIGNAL_NAME);
        $manager->drainQueue();

        $this->assertSame([$confirmed ? AgentDeliveryOutcome::Delivered : AgentDeliveryOutcome::RemoteUnreachable], $manager->outcomes);
        $this->assertCount(1, $manager->mesh->frames);
    }

    /**
     * Without a registered peer server the dispatch itself reports the unreachable destination.
     */
    public function testAnUnregisteredPeerServerIsReportedUnreachableWithNoFrameBuilt(): void
    {
        $manager = new DaemonManagerAgentSignalPeerTestManager();
        $this->placeTheAgent(AgentLocation::onNode(self::REMOTE_NODE));

        $this->queueSignalForTheAgent();
        $manager->drainQueue();

        $this->assertSame([AgentDeliveryOutcome::RemoteUnreachable], $manager->outcomes);
        $this->assertSame([], $manager->mesh->frames);
    }

    /**
     * The control the four above are worth nothing without: an agent running here goes to the
     * workers and touches no port. Without it "exactly one frame left" stays green on a placement
     * broken the other way, which would send everything out.
     */
    public function testAnAgentPlacedHereIsDeliveredLocallyAndReachesNoPort(): void
    {
        $manager = $this->clusteredManager();
        $this->placeTheAgent(AgentLocation::here());

        $this->queueSignalForTheAgent();
        $manager->drainQueue();

        $this->assertSame([], $manager->mesh->frames);
        $this->assertSame(
            [self::AGENT_TYPE . ':' . self::AGENT_INDEX],
            $manager->workerServer->deliveries,
        );
        $this->assertSame([AgentDeliveryOutcome::Delivered], $manager->outcomes);
    }

    #[TestWith([null, false], 'command, cut')]
    #[TestWith([null, true], 'command, full window')]
    #[TestWith([HttpConstants::METHOD_GET, false], 'GET, cut')]
    #[TestWith([HttpConstants::METHOD_GET, true], 'GET, full window')]
    public function testSessionRefusesOnlyTheUnwrittenCommandOrParkedRequest(?string $method, bool $overflow): void
    {
        $manager = new DaemonManagerAgentSignalPeerTestManager();
        PeerWaiterScenario::run($manager, static function (PeerWaiterScenario $peer) use ($method, $overflow): void {
            $http = $method !== null;
            $expected = $http
                ? HttpReplyDTO::refusal(new HttpRequestDTO('waiting', $method, '/copy', [], null, 'origin'), HttpConstants::HTTP_SERVICE_UNAVAILABLE)
                : CommandReplyDTO::error('waiting', 'The node running the agent for read:copy is unreachable');
            $send = static function (string $id) use ($peer, $method): WeakReference {
                $http = $method !== null;
                $data = $http
                    ? new HttpRequestDTO($id, $method, '/copy', [], null, 'origin')
                    : new CommandRequestDTO($id, 'read:copy');
                $peer->send(new SignalDTO(
                    new SignalSource(SignalSource::DAEMON),
                    new SignalType($http ? SignalTypeConstants::HTTP_REQUEST : SignalTypeConstants::COMMAND_REQUEST),
                    new SignalName($http ? "{$method} /copy" : 'read:copy'),
                    $data,
                ));
                return WeakReference::create($data);
            };
            if ($overflow) {
                $peer->fillWindows();
            } else {
                self::assertNull($send('written')->get());
                self::assertSame($peer->session->counters()->sent, $peer->session->writtenThrough());
                $peer->cut();
            }
            self::assertNull($send('waiting')->get());
            $sent = $peer->session->counters()->sent;
            $peer->end($overflow);
            $peer->network->run();
            $reply = Hilos::$sr->getNextQueuedSignal();
            self::assertInstanceOf(SignalDTO::class, $reply);
            self::assertSame('waiting', $reply->signalName->getName());
            self::assertSame($http ? SignalTypeConstants::HTTP_REPLY : SignalTypeConstants::COMMAND_REPLY, $reply->signalType->getType());
            self::assertEquals($expected, $reply->data);
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
            self::assertSame($sent, $peer->session->counters()->sent);
        });
    }

    #[TestWith([false], 'cut after first writer handoff')]
    #[TestWith([true], 'resend window full')]
    public function testAnUnwrittenPostGetsOne503WhileAPossiblyDeliveredPostStaysParked(bool $overflow): void
    {
        $manager = new DaemonManagerAgentSignalPeerTestManager();
        $previousCollector = Hilos::$ac;
        $log = tempnam(sys_get_temp_dir(), 'hilos-peer-post-');
        self::assertNotFalse($log);
        Hilos::$ac = new AnalyticsCollector();
        Logger::setLogFile($log);
        $sockets = [];
        $body = 'report contents for peer delivery';
        $label = 'report label for peer delivery';

        try {
            PeerWaiterScenario::run($manager, function (PeerWaiterScenario $peer) use ($manager, $overflow, $body, $label, &$sockets, $log): void {
                $server = new HttpServer('127.0.0.1', 0);
                $router = new HttpRouter();
                $router->addAgentRoute(HttpConstants::METHOD_POST, '/copy', 'reader', ['X-Label']);
                if ($overflow) {
                    $peer->fillWindows();
                } else {
                    [$written, $writtenReader, $writtenSignal] = $this->parkCopyPost($server, $router, $sockets, 'earlier report', 'Earlier');
                    $writtenId = $writtenSignal->data->correlationId;
                    $peer->send($writtenSignal);
                    unset($writtenSignal);
                    self::assertSame($peer->session->counters()->sent, $peer->session->writtenThrough());
                    $peer->cut();
                }

                [$waiting, $waitingReader, $signal] = $this->parkCopyPost($server, $router, $sockets, $body, $label);
                $request = $signal->data;
                $id = $request->correlationId;
                $reference = WeakReference::create($request);
                self::assertSame('a', $request->originNodeId);
                self::assertSame($server->heldRequestSource($id), $signal->signalSource);
                $peer->send($signal);
                unset($signal, $request);
                $sent = $peer->session->counters()->sent;
                $peer->end($overflow);
                $peer->network->run();

                $reply = Hilos::$sr->getNextQueuedSignal();
                self::assertInstanceOf(SignalDTO::class, $reply);
                self::assertSame($id, $reply->signalName->getName());
                self::assertSame(SignalTypeConstants::HTTP_REPLY, $reply->signalType->getType());
                self::assertSame($server->heldRequestSource($id), $reply->signalSource);
                $manager->deliverHttpReply($reply);
                $waiting->write();
                $answer = new PlainSocketTransport($waitingReader)->read(4096);
                self::assertStringStartsWith("HTTP/1.1 503 Service Unavailable\r\n", $answer);
                self::assertSame(1, substr_count($answer, 'HTTP/1.1 '));
                self::assertNull($server->heldRequestSource($id));
                self::assertNull($reference->get());
                self::assertSame($sent, $peer->session->counters()->sent);
                self::assertNull(Hilos::$sr->getNextQueuedSignal());

                if (!$overflow) {
                    $written->write();
                    self::assertSame('', new PlainSocketTransport($writtenReader)->read(4096));
                    self::assertNotNull($server->heldRequestSource($writtenId));
                }
                $tally = $router->traffic()->tally(HttpConstants::METHOD_POST, '/copy', time());
                self::assertSame(1, $tally->requests);
                self::assertSame(1, $tally->serverErrors);
                Hilos::$ac->flush();
                $append = Hilos::$sr->getNextQueuedSignal();
                self::assertSame(HilosSignalConstants::ANALYTICS_JOURNAL_APPEND, $append?->signalName->getName());
                self::assertInstanceOf(AgentSignalData::class, $append->data);
                self::assertInstanceOf(AnalyticsJournalAppendSignalData::class, $append->data->data);
                self::assertCount(1, $append->data->data->lines);
                $line = $append->data->data->lines[0];
                $record = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                self::assertSame(AnalyticsJournalRecord::TYPE_API_REQUEST, $record['t']);
                self::assertSame(HttpConstants::HTTP_SERVICE_UNAVAILABLE, $record['status']);
                self::assertSame('/copy', $record['path']);
                self::assertNull(Hilos::$sr->getNextQueuedSignal());
                foreach ([$body, $label] as $privateValue) {
                    self::assertStringNotContainsString($privateValue, $line);
                    self::assertStringNotContainsString(base64_encode($privateValue), $line);
                }
                $diagnostics = file_get_contents($log);
                self::assertSame(1, substr_count($diagnostics, 'HTTP POST /copy '));
                self::assertStringContainsString("HTTP POST /copy #{$id} refused: the agent that answers it could not be reached\n", $diagnostics);
                foreach ([$body, $label] as $privateValue) {
                    self::assertStringNotContainsString($privateValue, $diagnostics);
                    self::assertStringNotContainsString(base64_encode($privateValue), $diagnostics);
                }
            });
        } finally {
            foreach ($sockets as $socket) {
                socket_close($socket);
            }
            Logger::resetLogFile();
            unlink($log);
            Hilos::$ac = $previousCollector;
        }
    }

    /**
     * @param HttpServer $server Origin server retaining the request
     * @param HttpRouter $router Router mounted on its client
     * @param list<Socket> $sockets Open ends to close after the scenario
     * @param string $body Original request body
     * @param string $label Selected request header value
     * @return array{HttpClient, Socket, SignalDTO} Client, its reader, and the signal queued at parking
     */
    private function parkCopyPost(HttpServer $server, HttpRouter $router, array &$sockets, string $body, string $label): array
    {
        $pair = [];
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        array_push($sockets, ...$pair);
        self::assertTrue(socket_set_nonblock($pair[0]));
        self::assertTrue(socket_set_nonblock($pair[1]));
        $client = new HttpClient($pair[0], server: $server);
        $client->setRouter($router);
        $length = strlen($body);
        $bytes = "POST /copy HTTP/1.1\r\nHost: daemon\r\nX-Label: {$label}\r\nContent-Length: {$length}\r\n\r\n{$body}";
        self::assertSame(strlen($bytes), socket_write($pair[1], $bytes));
        $client->read();
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertInstanceOf(SignalDTO::class, $signal);
        self::assertInstanceOf(HttpRequestDTO::class, $signal->data);
        return [$client, $pair[1], $signal];
    }

    /**
     * Builds a master with a real peer server among its servers, which is what the pass looks for
     * before it hands the delivery a port at all.
     *
     * @return DaemonManagerAgentSignalPeerTestManager Master on a cluster, with its recording port
     */
    private function clusteredManager(): DaemonManagerAgentSignalPeerTestManager
    {
        $manager = new DaemonManagerAgentSignalPeerTestManager();
        $manager->registerServer(new PeerServer(
            '127.0.0.1',
            0,
            NodeIdentity::of('node-a', 'Node node-a', NodeRole::Master, []),
            [],
            PeerTestTls::unread(),
            PeerTestMarkers::shared(),
        ));

        return $manager;
    }

    /**
     * Registers a placement lookup answering one location for this file's agent.
     *
     * @param AgentLocation $location Where the lookup reports the agent running
     */
    private function placeTheAgent(AgentLocation $location): void
    {
        $context = new ClusterContext();
        $context->registerWorkerPlacement(new DaemonManagerAgentSignalPeerTestPlacement(
            self::AGENT_TYPE . ':' . self::AGENT_INDEX,
            $location,
        ));
        Hilos::$cluster = $context;
    }

    /**
     * Queues the one signal every case dispatches, and hands back the payload it was queued with.
     *
     * @param string $type Signal type selecting ordinary or confirmed forwarding
     * @return SignalData Payload the frame is expected to carry out of this node
     */
    private function queueSignalForTheAgent(string $type = self::SIGNAL_NAME): SignalData
    {
        $payload = new SignalData([]);
        Hilos::$sr->queueSignal(
            new SignalSource(SignalSource::AGENT),
            new SignalType($type),
            new SignalName(self::SIGNAL_NAME),
            $payload,
        );

        return $payload;
    }
}

/**
 * Master that routes one signal to one agent and records what the delivery answered.
 *
 * The port is substituted only where the pass found a real one: passing the fake on for a pass
 * that found nothing would let the substitution answer the "no peer server" case instead of the
 * code. The same reasoning, and the same line, as
 * {@see DaemonManagerRtSyncPeerTestManager::broadcastRtSyncToPeers()}.
 */
final class DaemonManagerAgentSignalPeerTestManager extends DaemonManager
{
    /** The stand-in port every cross-node frame is written to */
    public readonly DaemonManagerAgentSignalPeerTestMesh $mesh;

    /** The stand-in worker pool a locally placed agent is reached through */
    public readonly DaemonManagerAgentSignalPeerTestWorkerServer $workerServer;

    /** @var list<AgentDeliveryOutcome> What the delivery answered, once per call */
    public array $outcomes = [];

    public function __construct()
    {
        parent::__construct();

        $this->mesh = new DaemonManagerAgentSignalPeerTestMesh();
        $this->workerServer = new DaemonManagerAgentSignalPeerTestWorkerServer();
        $this->registerServer($this->workerServer);
    }

    /**
     * Runs the private queue drain the daemon loop runs at the end of each iteration.
     */
    public function drainQueue(): void
    {
        new ReflectionClass(DaemonManager::class)->getMethod('dispatchSignals')->invoke($this);
    }

    /**
     * Records the outcome and sends the delivery on through the recording port.
     *
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param WorkerServer $workerServer Worker server hosting the agents of this node
     * @param ?AgentSignalMesh $mesh Port the pass found, or null when no peer server is registered
     * @param AgentAddressedDestination $destination Agent to reach, already placed
     * @param SignalDTO $signal Signal to deliver
     * @return AgentDeliveryOutcome What the delivery answered
     * @throws AgentException When a local agent cannot be reached and the daemon is not shutting down
     * @throws HilosException Whatever the project's agent-daemon factory raises while the local agent starts
     */
    protected function deliverToAgentDestination(
        SignalDispatch $dispatch,
        WorkerServer $workerServer,
        ?AgentSignalMesh $mesh,
        AgentAddressedDestination $destination,
        SignalDTO $signal,
    ): AgentDeliveryOutcome {
        $outcome = parent::deliverToAgentDestination(
            $dispatch,
            $workerServer,
            $mesh === null ? null : $this->mesh,
            $destination,
            $signal,
        );
        $this->outcomes[] = $outcome;

        return $outcome;
    }

    protected function createSignalRouter(): SignalRouter
    {
        return new DaemonManagerAgentSignalPeerTestRouter();
    }

    protected function createAgentManagerDaemon(): AgentManagerDaemon
    {
        return new DaemonManagerAgentSignalPeerTestAgentManagerDaemon();
    }
}

/**
 * The outgoing port, standing in for the peer server and remembering every frame it was handed.
 */
final class DaemonManagerAgentSignalPeerTestMesh implements AgentSignalMesh
{
    /**
     * @var list<array{targetNodeId: string, agentType: string, agentIndex: ?string, signal: SignalDTO}>
     *     Frames handed to this port, in order
     */
    public array $frames = [];

    /** Whether the link this port stands for is gone, so a frame is built and then not carried */
    public bool $linkIsDead = false;

    /**
     * @param string $targetNodeId Id of the node hosting the target agent
     * @param string $agentType Resolved target agent type
     * @param ?string $agentIndex Resolved target agent index, or null for a singleton agent
     * @param SignalDTO $signal Signal to deliver on the target node
     * @param bool $placementRecoveryRelay Whether this send follows a change of placement
     * @param ?Closure(PeerRequestOutcome): void $onOutcome Final result of a confirmed send
     * @return bool Whether the port takes responsibility for the send
     */
    public function sendSignalToNode(
        string $targetNodeId,
        string $agentType,
        ?string $agentIndex,
        SignalDTO $signal,
        bool $placementRecoveryRelay = false,
        ?Closure $onOutcome = null,
    ): bool
    {
        $this->frames[] = [
            'targetNodeId' => $targetNodeId,
            'agentType' => $agentType,
            'agentIndex' => $agentIndex,
            'signal' => $signal,
        ];

        if ($this->linkIsDead && $onOutcome !== null) {
            $onOutcome(new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
            return true;
        }
        return !$this->linkIsDead;
    }
}

/**
 * A worker server that records the handoff instead of starting a process.
 */
final class DaemonManagerAgentSignalPeerTestWorkerServer extends WorkerServer
{
    /** @var list<string> Agents this node delivered to, as `<agent type>[:<index>]`, in order */
    public array $deliveries = [];

    public function __construct()
    {
    }

    /**
     * @param string $agentType Agent type the signal was routed to
     * @param ?string $agentIndex Agent index for an indexed agent, or null
     * @param DaemonAgentMessageDTO $messageDto Signal wrapped for the worker
     * @param ?AgentStartSink $immediateStartSink Synchronous notification port for this call
     */
    public function sendSignalToAgent(
        string $agentType,
        ?string $agentIndex,
        DaemonAgentMessageDTO $messageDto,
        ?AgentStartSink $immediateStartSink = null,
    ): void
    {
        $this->deliveries[] = $agentIndex === null ? $agentType : "{$agentType}:{$agentIndex}";
    }

    protected function onStart(): void
    {
    }
}

/**
 * Router contributing the one agent destination every case is about, so the pass has something
 * to place and nothing else to carry.
 */
final class DaemonManagerAgentSignalPeerTestRouter extends SignalRouter
{
    public const string AGENT_TYPE = 'agent_signal_peer_agent';

    public const string AGENT_INDEX = '7';

    /**
     * @param SignalDTO $signal Signal being routed
     * @return list<Destination> The one agent this file addresses
     */
    protected function additionalDestinations(SignalDTO $signal): array
    {
        return [new AgentDestination(self::AGENT_TYPE, self::AGENT_INDEX)];
    }
}

/**
 * Placement lookup answering one location for one agent id, and "here" for anything else.
 */
final class DaemonManagerAgentSignalPeerTestPlacement implements WorkerPlacement
{
    /**
     * @param string $placedAgentId Agent id this lookup has an answer for
     * @param AgentLocation $location Where that agent runs
     */
    public function __construct(private readonly string $placedAgentId, private readonly AgentLocation $location)
    {
    }

    public function locate(string $agentType, ?string $agentIndex): AgentLocation
    {
        $agentId = $agentIndex !== null ? "{$agentType}:{$agentIndex}" : $agentType;

        return $agentId === $this->placedAgentId ? $this->location : AgentLocation::here();
    }
}

final class DaemonManagerAgentSignalPeerTestAgentManagerDaemon extends AgentManagerDaemon
{
    /**
     * Every agent these cases address counts as up, so the drain hands it the frame rather than
     * holding the frame for a start report no worker of this test will send (HIL-629).
     *
     * @param string $agentId Agent the drain asks about
     * @return bool Always true
     */
    public function isAgentStarted(string $agentId): bool
    {
        return true;
    }

    /**
     * @param string $agentType Agent type that was asked for
     * @param ?string $agentIndex Agent index that was asked for
     * @return AgentDaemonInterface Never returned; these cases start no agent
     * @throws AgentDaemonCreationFailedException Always
     */
    protected function createAgentDaemon(string $agentType, ?string $agentIndex): AgentDaemonInterface
    {
        throw new AgentDaemonCreationFailedException('not used in test');
    }
}
