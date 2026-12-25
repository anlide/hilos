<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Cluster\Leadership;
use Hilos\Cluster\Peer\DTO\PeerAgentRestartDTO;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\NodePlacementReading;
use Hilos\Cluster\Placement\PlacementExecutor;
use Hilos\Cluster\Placement\PlacementMesh;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Cluster\Placement\ResourceProfile;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Daemon\AgentStartSink;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Agent\Exception\AgentDaemonCreationFailedException;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\Destination\Destination;
use Hilos\Core\Router\Destination\RemoteAgentDestination;
use Hilos\Core\Router\Destination\UnknownAgentDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Hilos;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Client\CommandClient;
use Hilos\Socket\Command\CommandReplyOrigins;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use Hilos\Socket\Server\CommandServer;
use Hilos\Socket\Server\HttpServer;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Tests\Unit\Cluster\Peer\PeerWaiterScenario;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

/**
 * What the daemon answers an operator whose command reaches nobody (HIL-730).
 *
 * Three ways a command dies inside the master, and until this ticket all three ended in a log
 * line the operator cannot see: no agent owns the name, nothing placed the agent that does, or
 * the node holding it has no live link. The terminal waited out its five-second budget and
 * blamed the daemon for not answering — a hang standing in for a "no".
 *
 * The cases here drive the private drain the way {@see DaemonManagerLostSignalLogTest} does,
 * and read the answer where an operator would: at the command server, which is what writes a
 * reply back to the held CLI connection. Reflection reaches the drain because the code-style
 * rule grants tests that exception.
 *
 * The fourth silence — a handler that neither threw nor replied — is deliberately absent: it
 * is not known at any point in this walk, and the ticket says so.
 */
final class DaemonManagerCommandRefusalTest extends TestCase
{
    private const string CORRELATION_ID = 'corr-730';

    protected function tearDown(): void
    {
        Hilos::$sr = null;

        parent::tearDown();
    }

    public function testACommandNoAgentOwnsIsRefusedByName(): void
    {
        $manager = new DaemonManagerCommandRefusalTestManager();
        $this->queueCommand(DaemonManagerCommandRefusalTestRouter::UNOWNED_COMMAND);

        $manager->drainQueue();

        $this->assertSame(
            'No agent in this installation answers protected-mode:open',
            $manager->refusalMessage(),
        );
    }

    /**
     * The reply is matched back to its request by correlation id and by nothing else, so an id
     * that does not survive the refusal reaches a terminal that is holding a different one.
     */
    public function testTheRefusalCarriesTheCorrelationIdOfTheRequest(): void
    {
        $manager = new DaemonManagerCommandRefusalTestManager();
        $this->queueCommand(DaemonManagerCommandRefusalTestRouter::UNOWNED_COMMAND);

        $manager->drainQueue();

        $this->assertSame([self::CORRELATION_ID], $manager->deliveredCorrelationIds());
        $this->assertSame(self::CORRELATION_ID, $manager->lastReply()?->correlationId);
        $this->assertSame(CommandConstants::STATUS_ERROR, $manager->lastReply()?->status);
    }

    /**
     * Nothing is held for a request that named no correlation id, so a reply built for it would
     * address nobody — the same clause the group refusal beside it carries.
     */
    public function testARequestWithNoCorrelationIdIsLeftAloneRatherThanAnswered(): void
    {
        $manager = new DaemonManagerCommandRefusalTestManager();
        $this->queueCommand(DaemonManagerCommandRefusalTestRouter::UNOWNED_COMMAND, '');

        $manager->drainQueue();

        $this->assertSame([], $manager->deliveredCorrelationIds());
    }

    /**
     * Two ways the addressed agent goes missing, and they are worded apart because they are
     * fixed apart: one is a placement that never happened, the other a link that broke.
     *
     * The unplaced one is refused when its wait ends rather than at once: the command is held for
     * the agent while the placement it asked for can still bring it up (HIL-629). A not-placed
     * verdict is what ends that wait (HIL-1041).
     */
    public function testACommandWhoseAgentNothingPlacedIsRefusedAsUnplaced(): void
    {
        $manager = new DaemonManagerCommandRefusalTestManager();
        $this->queueCommand(DaemonManagerCommandRefusalTestRouter::UNPLACED_COMMAND);

        $manager->drainQueue();
        $this->assertNull($manager->refusalMessage());

        $manager->reportNotPlaced(DaemonManagerCommandRefusalTestRouter::AGENT_TYPE);
        $manager->drainQueue();

        $this->assertSame(
            'No node of this cluster runs the agent that answers cluster:nodes',
            $manager->refusalMessage(),
        );
    }

    public function testACommandWhoseNodeHasNoLiveLinkIsRefusedAsUnreachable(): void
    {
        $manager = new DaemonManagerCommandRefusalTestManager();
        $this->queueCommand(DaemonManagerCommandRefusalTestRouter::REMOTE_COMMAND);

        $manager->drainQueue();

        $this->assertSame(
            'The node running the agent for cluster:reload is unreachable',
            $manager->refusalMessage(),
        );
    }

    /**
     * The refusals are for commands that reached nobody; one that found its agent must arrive
     * there and leave the terminal waiting on the agent's own answer.
     */
    public function testACommandThatReachesItsAgentIsNotRefused(): void
    {
        $manager = new DaemonManagerCommandRefusalTestManager();
        $this->queueCommand(DaemonManagerCommandRefusalTestRouter::OWNED_COMMAND);

        $manager->drainQueue();

        $this->assertSame([DaemonManagerCommandRefusalTestRouter::AGENT_TYPE], $manager->deliveredTo());
        $this->assertSame([], $manager->deliveredCorrelationIds());
    }

    public function testARefusedRelayAnswersTheOriginalConsoleAfterItsRouteWasForgotten(): void
    {
        $console = new DaemonManagerCommandRefusalTestManager();
        $consoleRouter = Hilos::$sr;
        $relay = new DaemonManagerCommandRefusalTestManager();
        PeerWaiterScenario::run($relay, static function (PeerWaiterScenario $peer) use ($console, $consoleRouter, $relay): void {
            $peer->network->addNode('console', router: $consoleRouter);
            $peer->network->within('console', static fn () => Hilos::$cluster->registerClientSignalSink($console));
            $returnLink = $peer->network->link('console', 'a');
            $peer->network->run();
            $origins = new ReflectionProperty(DaemonManager::class, 'commandReplyOrigins')->getValue($relay);
            $command = DaemonManagerCommandRefusalTestRouter::REMOTE_COMMAND;
            $forward = static function (string $id) use ($command, $peer, $origins): void {
                $origins->note($id, 'console', microtime(true));
                $signal = new SignalDTO(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::COMMAND_REQUEST),
                    new SignalName($command), new CommandRequestDTO($id, $command, originNodeId: 'console'));
                self::assertTrue($peer->server->sendSignalToNode('b', 'reader', null, $signal, placementRecoveryRelay: true));
            };
            $forward('written');
            self::assertSame($peer->session->counters()->sent, $peer->session->writtenThrough());
            $peer->cut();
            $forward(self::CORRELATION_ID);
            $returnLink->cut();
            $peer->network->run();
            $origins->forgetNode('console');
            self::assertNull($origins->take(self::CORRELATION_ID, microtime(true)));
            $peer->network->link('console', 'a');
            $peer->network->run();

            $peer->end();
            $peer->network->run();
            $relay->drainQueue();
            $peer->network->run();
            self::assertSame([], $relay->deliveredCorrelationIds());
            self::assertSame([self::CORRELATION_ID], $console->deliveredCorrelationIds());
            self::assertSame('The node running the agent for cluster:reload is unreachable', $console->refusalMessage());
        });
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testQueuedPeerRefusalsReachTheConsoleWhenItsSessionResumes(bool $callerLeft): void
    {
        $console = new DaemonManagerCommandRefusalTestManager();
        if ($callerLeft) {
            $console->leaveCommandUnheld('restart');
        }
        $consoleRouter = Hilos::$sr;
        $relay = new DaemonManagerCommandRefusalTestManager();
        $previousApp = Hilos::appClass();
        $appClass = new ReflectionProperty(Hilos::class, 'appClass');
        $appClass->setValue(null, DaemonManagerCommandRefusalTestHilos::class);
        $log = tempnam(sys_get_temp_dir(), 'command-restart');
        self::assertIsString($log);
        Logger::setLogFile($log);
        try {
            PeerWaiterScenario::run($relay, function (PeerWaiterScenario $peer) use ($console, $consoleRouter, $relay, $callerLeft, $log): void {
                $peer->network->addNode('console', router: $consoleRouter);
                $peer->network->within('console', static fn () => Hilos::$cluster->registerClientSignalSink($console));
                $returnLink = $peer->network->link('console', 'a');
                $peer->network->run();
                $this->installRestartLeader($peer, $relay);
                $peer->cut();
                $command = DaemonManagerCommandRefusalTestRouter::REMOTE_COMMAND;
                $peer->send(new SignalDTO(
                    new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::COMMAND_REQUEST),
                    new SignalName($command), new CommandRequestDTO(self::CORRELATION_ID, $command, originNodeId: 'console'),
                ));
                $before = $peer->session->counters()->sent;
                $outcomes = [];
                $peer->network->within('console', static function () use ($peer, &$outcomes): void {
                    $peer->network->server('console')->request('a', new PeerAgentRestartDTO('restart', 'console', 'reader', null, null, false),
                        static function (PeerRequestOutcome $outcome) use (&$outcomes): void {
                            $outcomes[] = $outcome;
                        });
                });
                $peer->network->run();
                self::assertSame($before + 1, $peer->session->counters()->sent);
                self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Done)], $outcomes);
                self::assertSame([], $console->deliveredCorrelationIds());
                $peer->end();
                $peer->network->run();
                self::assertSame(2, Hilos::$sr->getQueuedSignalCount());
                Hilos::$cluster->registerMembershipObserver($relay);
                $returnLink->cut();
                $peer->network->run();
                $origins = new ReflectionProperty(DaemonManager::class, 'commandReplyOrigins')->getValue($relay);
                // The cut is no leave: the console's session waits, and so do its reply routes. The refusals do not need them.
                self::assertSame('console', $origins->take(self::CORRELATION_ID, microtime(true)));
                self::assertSame('console', $origins->take('restart', microtime(true)));
                $relay->drainQueue();
                self::assertSame([], $relay->deliveredCorrelationIds());
                self::assertSame([], $console->deliveredCorrelationIds());
                $peer->network->link('console', 'a');
                $peer->network->run();
                $lateReply = 'Command channel: reply to #restart arrived with nobody holding it';
                self::assertSame($callerLeft ? 1 : 0, substr_count((string)file_get_contents($log), $lateReply));
                self::assertSame($callerLeft ? [self::CORRELATION_ID] : [self::CORRELATION_ID, 'restart'], $console->deliveredCorrelationIds());
                if (!$callerLeft) {
                    self::assertEquals(CommandReplyDTO::error('restart', 'Node b is silent'), $console->lastReply());
                }
            });
        } finally {
            $appClass->setValue(null, $previousApp);
            Logger::resetLogFile();
            unlink($log);
        }
    }

    /**
     * @param PeerWaiterScenario $peer Network whose local master will forward the in-place restart
     * @param DaemonManagerCommandRefusalTestManager $relay Master receiving the initial peer request
     */
    private function installRestartLeader(PeerWaiterScenario $peer, DaemonManagerCommandRefusalTestManager $relay): void
    {
        $leader = $this->createStub(Leadership::class);
        $leader->method('amLeader')->willReturn(true);
        $leader->method('leaderId')->willReturn('a');
        Hilos::$cluster->registerLeadership($leader);
        $mesh = $this->createStub(PlacementMesh::class);
        $mesh->method('onlineNodeIds')->willReturn(['b']);
        $mesh->method('nodeCapabilities')->willReturn(['slots=10']);
        $mesh->method('nodePlacementReading')->willReturn(NodePlacementReading::Open);
        $executor = $this->createStub(PlacementExecutor::class);
        $executor->method('placementProfile')->willReturn(ResourceProfile::none());
        $placement = new ClusterPlacement('a', $mesh, $executor);
        $placement->registry()->put(new PlacementRecord('reader', null, 'b', PlacementState::Started));
        Hilos::$cluster->registerPlacement($placement);
        new ReflectionProperty(PeerServer::class, 'placement')->setValue($peer->server, $placement);
        new ReflectionProperty(PeerServer::class, 'agentRestartDoor')->setValue($peer->server, $relay);
    }

    public function testRemoteDelegateCanAddressTheOriginalConsoleWithoutSeeingItsCommand(): void
    {
        $origin = new DaemonManagerCommandRefusalTestManager();
        $fifo = Hilos::$sr;
        $remote = new DaemonManagerCommandRefusalTestManager();
        PeerWaiterScenario::run($remote, static function (PeerWaiterScenario $peer) use ($origin, $fifo, $remote): void {
            $peer->network->addNode('console', router: $fifo);
            $peer->network->within('console', static fn () => Hilos::$cluster->registerClientSignalSink($origin));
            $peer->network->link('console', 'a');
            $peer->network->run();
            $attempt = CommandReplyOrigins::issueAttempt('console');
            self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
            socket_set_nonblock($pair[0]);
            socket_set_nonblock($pair[1]);
            $commands = new CommandServer('localhost', 0);
            $client = new CommandClient($pair[0], $commands);
            try {
                $peer->network->within('console', static fn () => $commands->holdAttempt($attempt, $client));
                $reply = CommandReplyDTO::ok('shared', ['confirmed' => true]);
                Hilos::$sr->queueSignal(new SignalSource(SignalSource::AGENT, 'delegate'), new SignalType(SignalTypeConstants::COMMAND_REPLY),
                    new SignalName('shared'), $reply->forAttempt($attempt));
                $remote->drainQueue();
                $peer->network->run();
                $client->write();
                self::assertSame($reply->toJson() . "\n", socket_read($pair[1], 8192));
                self::assertSame([], $remote->deliveredCorrelationIds());
            } finally {
                $client->close();
                socket_close($pair[1]);
            }
        });
    }

    public function testAForwardedCommandReplyWritesToTheLocalHeldConnection(): void
    {
        $manager = new DaemonManagerCommandRefusalTestManager();
        $reply = CommandReplyDTO::error(self::CORRELATION_ID, 'No such user: 7');

        $manager->deliverCommandReply(new SignalDTO(
            new SignalSource(SignalSource::AGENT),
            new SignalType(SignalTypeConstants::COMMAND_REPLY),
            new SignalName(self::CORRELATION_ID),
            $reply,
        ));

        $this->assertSame([self::CORRELATION_ID], $manager->deliveredCorrelationIds());
        $this->assertSame($reply, $manager->lastReply());
    }

    /**
     * A parked HTTP request dies inside the master in the same three places a command does, and
     * gets the same answer from the same two methods: a 503, because nobody is there to decide.
     */
    public function testAnHttpRequestNoAgentAnswersIsRefusedWith503(): void
    {
        $manager = new DaemonManagerCommandRefusalTestManager();
        $this->queueHttpRequest(DaemonManagerCommandRefusalTestRouter::UNOWNED_PATH);

        $manager->drainQueue();

        $this->assertServiceUnavailable($manager);
    }

    public function testAnHttpRequestWhoseNodeHasNoLiveLinkIsRefusedWith503(): void
    {
        $manager = new DaemonManagerCommandRefusalTestManager();
        $this->queueHttpRequest(DaemonManagerCommandRefusalTestRouter::REMOTE_PATH);

        $manager->drainQueue();

        $this->assertServiceUnavailable($manager);
    }

    public function testAnHttpRequestWhoseAgentNothingPlacedIsRefusedWith503WhenTheVerdictComes(): void
    {
        $manager = new DaemonManagerCommandRefusalTestManager();
        $this->queueHttpRequest(DaemonManagerCommandRefusalTestRouter::UNPLACED_PATH);

        $manager->drainQueue();
        $this->assertSame([], $manager->httpReplies());

        $manager->reportNotPlaced(DaemonManagerCommandRefusalTestRouter::AGENT_TYPE);
        $manager->drainQueue();

        $this->assertServiceUnavailable($manager);
    }

    public function testAnHttpRequestThatReachesItsAgentIsNotRefused(): void
    {
        $manager = new DaemonManagerCommandRefusalTestManager();
        $this->queueHttpRequest(DaemonManagerCommandRefusalTestRouter::OWNED_PATH);

        $manager->drainQueue();

        $this->assertSame([DaemonManagerCommandRefusalTestRouter::AGENT_TYPE], $manager->deliveredTo());
        $this->assertSame([], $manager->httpReplies());
    }

    /**
     * Asserts the one reply the drain wrote to the parked connection is the master's 503.
     *
     * @param DaemonManagerCommandRefusalTestManager $manager Manager whose drain ran
     */
    private function assertServiceUnavailable(DaemonManagerCommandRefusalTestManager $manager): void
    {
        $replies = $manager->httpReplies();
        $this->assertCount(1, $replies);
        $this->assertSame(self::CORRELATION_ID, $replies[0]->correlationId);
        $this->assertSame(HttpConstants::HTTP_SERVICE_UNAVAILABLE, $replies[0]->status);
        $this->assertSame('{"error":"Service Unavailable"}', $replies[0]->body);
        $this->assertSame([], $manager->deliveredCorrelationIds(), 'an HTTP refusal is not written to the command channel');
    }

    /**
     * Queues one parked HTTP request for the given path, as the master's HTTP client does.
     *
     * @param string $path Requested path
     */
    private function queueHttpRequest(string $path): void
    {
        Hilos::$sr->queueSignal(
            new SignalSource(SignalSource::DAEMON),
            new SignalType(SignalTypeConstants::HTTP_REQUEST),
            new SignalName(HttpConstants::METHOD_GET . ' ' . $path),
            new HttpRequestDTO(self::CORRELATION_ID, HttpConstants::METHOD_GET, $path, [], null, null),
        );
    }

    /**
     * Queues one command request, the shape every case here shares apart from its name.
     *
     * @param string $command Command name the request asks for
     * @param string $correlationId Correlation id the request carries
     */
    private function queueCommand(string $command, string $correlationId = self::CORRELATION_ID): void
    {
        Hilos::$sr->queueSignal(
            new SignalSource(SignalSource::DAEMON),
            new SignalType(SignalTypeConstants::COMMAND_REQUEST),
            new SignalName($command),
            new CommandRequestDTO($correlationId, $command),
        );
    }
}

/** Agent catalog for the restart that the leader forwards to the current host. */
abstract class DaemonManagerCommandRefusalTestHilos extends Hilos
{
    public const array AGENTS = ['reader' => [AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY]];
}

/**
 * Daemon manager carrying the two stand-in servers the drain needs: a worker server, without
 * which it returns before looking at the queue, and a command server, which is where a refusal
 * is written back to the operator.
 */
final class DaemonManagerCommandRefusalTestManager extends DaemonManager
{
    /** The stand-in worker server the drain finds and delivers through */
    private DaemonManagerCommandRefusalTestWorkerServer $workerServer;

    /** The stand-in command server the refusals are written to */
    private DaemonManagerCommandRefusalTestCommandServer $commandServer;

    /** The stand-in HTTP server the refusals of a parked request are written to */
    private DaemonManagerCommandRefusalTestHttpServer $httpServer;

    public function __construct()
    {
        parent::__construct();

        $this->workerServer = new DaemonManagerCommandRefusalTestWorkerServer();
        $this->registerServer($this->workerServer);

        $this->commandServer = new DaemonManagerCommandRefusalTestCommandServer();
        $this->registerServer($this->commandServer);

        $this->httpServer = new DaemonManagerCommandRefusalTestHttpServer();
        $this->registerServer($this->httpServer);
    }

    /**
     * @return list<HttpReplyDTO> Replies the drain wrote to parked HTTP connections, in order
     */
    public function httpReplies(): array
    {
        return $this->httpServer->replies;
    }

    /**
     * Runs the private queue drain the daemon loop runs at the end of each iteration.
     */
    public function drainQueue(): void
    {
        new ReflectionClass(DaemonManager::class)->getMethod('dispatchSignals')->invoke($this);
    }

    /**
     * Answers the frames held for an agent the leader could not place.
     *
     * @param string $agentType Agent that was not placed
     * @throws InvalidArgumentException When a refusal answering a command cannot be named
     */
    public function reportNotPlaced(string $agentType): void
    {
        $this->onAgentNotPlaced($agentType, null, 'unplaced: no capable node');
    }

    /**
     * @return list<string> Correlation ids the drain wrote a reply for, in order
     */
    public function deliveredCorrelationIds(): array
    {
        return $this->commandServer->deliveredCorrelationIds;
    }

    /** @param string $correlationId Original command whose caller has left */
    public function leaveCommandUnheld(string $correlationId): void
    {
        $this->commandServer->unheldCorrelationId = $correlationId;
    }

    /**
     * @return ?CommandReplyDTO Last reply the drain wrote, or null when it wrote none
     */
    public function lastReply(): ?CommandReplyDTO
    {
        return $this->commandServer->replies === []
            ? null
            : $this->commandServer->replies[count($this->commandServer->replies) - 1];
    }

    /**
     * Reads the sentence an operator would see, out of the reply's message field.
     *
     * @return ?string Refusal message, or null when no reply carried one
     */
    public function refusalMessage(): ?string
    {
        $payload = $this->lastReply()?->payload ?? [];
        $message = $payload[CommandConstants::FIELD_MESSAGE] ?? null;

        return is_string($message) ? $message : null;
    }

    /**
     * @return list<string> Agent types the drain delivered to, in order
     */
    public function deliveredTo(): array
    {
        return $this->workerServer->deliveredAgentTypes;
    }

    protected function createSignalRouter(): SignalRouter
    {
        return new DaemonManagerCommandRefusalTestRouter();
    }

    protected function createAgentManagerDaemon(): AgentManagerDaemon
    {
        return new DaemonManagerCommandRefusalTestAgentManagerDaemon();
    }
}

/**
 * Router that answers each test command name with the destination shape its case is about, so
 * all three refusals are reachable without a cluster, a placement view or a project topology.
 */
final class DaemonManagerCommandRefusalTestRouter extends SignalRouter
{
    public const string UNOWNED_COMMAND = 'protected-mode:open';

    public const string UNPLACED_COMMAND = 'cluster:nodes';

    public const string REMOTE_COMMAND = 'cluster:reload';

    public const string OWNED_COMMAND = 'ping';

    public const string UNOWNED_PATH = '/_test/unowned';

    public const string UNPLACED_PATH = '/_test/unplaced';

    public const string REMOTE_PATH = '/_test/remote';

    public const string OWNED_PATH = '/_test/owned';

    public const string AGENT_TYPE = 'command_refusal_test_agent';

    /** Node the remote destination names, which no peer server of this test can reach */
    private const string ABSENT_NODE_ID = 'node-2';

    /**
     * @param SignalDTO $signal Signal being routed
     * @return list<Destination> The one destination this command's case needs, or none
     */
    protected function additionalDestinations(SignalDTO $signal): array
    {
        return match ($signal->signalName->getName()) {
            self::UNPLACED_COMMAND, HttpConstants::METHOD_GET . ' ' . self::UNPLACED_PATH
                => [new UnknownAgentDestination(self::AGENT_TYPE)],
            self::REMOTE_COMMAND, HttpConstants::METHOD_GET . ' ' . self::REMOTE_PATH
                => [new RemoteAgentDestination(self::ABSENT_NODE_ID, self::AGENT_TYPE)],
            self::OWNED_COMMAND, HttpConstants::METHOD_GET . ' ' . self::OWNED_PATH
                => [new AgentDestination(self::AGENT_TYPE)],
            default => [],
        };
    }
}

final class DaemonManagerCommandRefusalTestAgentManagerDaemon extends AgentManagerDaemon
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

    protected function createAgentDaemon(string $agentType, ?string $agentIndex): AgentDaemonInterface
    {
        throw new AgentDaemonCreationFailedException('not used in test');
    }
}

/**
 * A command server that records what the drain hands it instead of writing to a socket: the
 * held CLI connection is not what these cases are about, the sentence written to it is.
 */
final class DaemonManagerCommandRefusalTestCommandServer extends CommandServer
{
    /** @var list<string> Correlation ids the drain delivered a reply for, in order */
    public array $deliveredCorrelationIds = [];

    /** @var list<CommandReplyDTO> Replies the drain delivered, in order */
    public array $replies = [];

    public ?string $unheldCorrelationId = null;

    public function __construct()
    {
    }

    /**
     * @param string $correlationId Correlation id of the originating request
     * @param CommandReplyDTO $reply Reply the drain wrote back
     */
    public function deliver(string $correlationId, CommandReplyDTO $reply): void
    {
        if ($correlationId === $this->unheldCorrelationId) {
            parent::deliver($correlationId, $reply);
            return;
        }
        $this->deliveredCorrelationIds[] = $correlationId;
        $this->replies[] = $reply;
    }

    protected function onStart(): void
    {
    }
}

/**
 * An HTTP server that records what the drain hands it instead of writing to a parked connection.
 */
final class DaemonManagerCommandRefusalTestHttpServer extends HttpServer
{
    /** @var list<HttpReplyDTO> Replies the drain delivered, in order */
    public array $replies = [];

    public function __construct()
    {
    }

    /**
     * @param string $correlationId Correlation id of the parked request
     * @param HttpReplyDTO $reply Reply the drain wrote back
     */
    public function deliver(string $correlationId, HttpReplyDTO $reply): void
    {
        $this->replies[] = $reply;
    }

    protected function onStart(): void
    {
    }
}

/**
 * A worker server that records the handoff instead of starting a process, so the one case that
 * is about a command arriving can tell that it did.
 */
final class DaemonManagerCommandRefusalTestWorkerServer extends WorkerServer
{
    /** @var list<string> Agent types the drain handed a signal to, in order */
    public array $deliveredAgentTypes = [];

    public function __construct()
    {
    }

    /**
     * @param string $agentType Agent type the signal was routed to
     * @param ?string $agentIndex Agent index for a pooled agent, or null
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
        $this->deliveredAgentTypes[] = $agentType;
    }

    protected function onStart(): void
    {
    }
}
