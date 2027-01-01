<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Tests\Unit\Cluster\Consensus\FakeConsensusMesh;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestVoting;
use Closure;
use Hilos\Cluster\Admission\NodeAdmissionControl;
use Hilos\Cluster\Admission\NodeAdmissionMesh;
use Hilos\Cluster\ClusterCommandConstants;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\ClusterLeaderCommandEnd;
use Hilos\Cluster\ClusterLeaderCommands;
use Hilos\Cluster\Consensus\ClusterConsensusConfig;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\Consensus\VoterChangeOutcome;
use Hilos\Cluster\Consensus\VoterChangeRefusal;
use Hilos\Cluster\Consensus\VoterPair;
use Hilos\Cluster\Consensus\VoterSetControl;
use Hilos\Cluster\Consensus\VoterSetRecord;
use Hilos\Cluster\Exception\ClusterException;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\NullLeadershipObserver;
use Hilos\Cluster\Peer\DTO\PeerCommandReplyDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerNodeDrainDTO;
use Hilos\Cluster\Peer\DTO\PeerNodeDrainStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementModeDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementModeStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerVoterRecordStatusDTO;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Topic\MembershipLeadership;
use Hilos\Cluster\Placement\NodeDrainControl;
use Hilos\Cluster\Placement\NodeDrainMesh;
use Hilos\Cluster\Placement\NodeDrainState;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeControl;
use Hilos\Cluster\Placement\NodePlacementModeMesh;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Tests\Unit\Cluster\Peer\ScriptedPeerNetwork;
use Hilos\Tests\Unit\Cluster\Peer\ScriptedPeerPipe;
use Hilos\Tests\Unit\Fixtures\PageAgentRestartTestManager;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\SignalSource;
use Hilos\Constants\SignalTypeConstants;
use PHPUnit\Framework\Attributes\TestWith;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandChannelWindows;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Daemon\AbandonedCommandSink;
use Hilos\Core\Daemon\AgentRestartDoor;
use Hilos\Core\Daemon\CronFireTestDoor;
use Hilos\Core\Daemon\AccountOperationProbeTestDoor;
use Hilos\Auth\AccountOperation\Testing\AccountOperationProbeRequest;
use Hilos\Core\Daemon\DaemonNodeReportTestDoor;
use Hilos\Core\Daemon\TestOrmForgetDoor;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Socket\Client\CommandClient;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Server\CommandServer;
use Hilos\Tests\Fixtures\TimerRegistrationFixture;
use Hilos\Utils\Helpers\TimeHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Socket;

/** Native due-now deadlines exercise the guarded client portion without waiting for expiry. */
final class CommandClientDeadlineTest extends TestCase
{
    private EventLoop $loop;
    private ?EnvAccessor $previousEnv;
    private ?SignalRouter $previousRouter;
    private ?ClusterContext $previousCluster;
    private string|false $previousAppEnv;
    private string|false $previousReadSize;
    /** @var list<CommandClient> */
    private array $clients = [];
    /** @var list<Socket> */
    private array $sockets = [];

    /** @return iterable<string, array{string, ?string, ?string, ?string}> All held entrances */
    public static function doors(): iterable
    {
        yield 'agent command' => ['fixture:hold', null, null, null];
        yield 'ORM forget' => [CliCommands::ORM_TEST_FORGET, TestOrmForgetDoor::class, 'setTestOrmForgetDoor', 'requestOrmForget'];
        yield 'node report' => [CliCommands::DAEMON_TEST_NODE_REPORT, DaemonNodeReportTestDoor::class,
            'setDaemonNodeReportTestDoor', 'requestNodeReport'];
        yield 'cron fire' => [CliCommands::CRON_TEST_FIRE, CronFireTestDoor::class, 'setCronFireTestDoor', 'requestCronFire'];
        yield 'account operation probe' => [CliCommands::ACCOUNT_TEST_OPERATION_PROBE, AccountOperationProbeTestDoor::class,
            'setAccountOperationProbeTestDoor', 'requestAccountOperationProbe'];
        yield 'cron pause' => [CliCommands::CRON_TEST_PAUSE, CronFireTestDoor::class, 'setCronFireTestDoor', 'requestCronSchedule'];
        yield 'cron cancel pause' => [CliCommands::CRON_TEST_CANCEL_PAUSE, CronFireTestDoor::class,
            'setCronFireTestDoor', 'requestCronSchedule'];
        yield 'agent restart' => [CliCommands::AGENT_RESTART, AgentRestartDoor::class, 'setAgentRestartDoor', 'requestAgentRestart'];
    }

    /**
     * @param string $command Held command
     * @param ?class-string $doorClass Special master door, absent for ordinary agent routing
     * @param ?string $setter Server door binding
     * @param ?string $method Door entrance
     */
    #[DataProvider('doors')]
    public function testEveryHoldArmsTheOriginalChannelWindow(string $command, ?string $doorClass, ?string $setter, ?string $method): void
    {
        [$client, $server, $peer] = $this->client();
        $sink = $this->createMock(AbandonedCommandSink::class);
        $sink->expects(self::once())->method($doorClass === null ? 'onAgentCommandAbandoned' : 'onCommandAbandoned')->with('held');
        $server->setAbandonedCommandSink($sink);
        if ($doorClass !== null) {
            $door = $this->createMock($doorClass);
            $door->expects(self::once())->method($method)->willReturnCallback(function () use ($client): void {
                self::assertInstanceOf(EventLoopTimer::class, $this->timer($client));
                self::assertSame($this->deadline($client), $this->timer($client)->getDeadline());
            });
            $server->$setter($door);
        }
        $before = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        $this->send($peer, new CommandRequestDTO('held', $command, $command === CliCommands::ACCOUNT_TEST_OPERATION_PROBE ? [
            CommandConstants::FIELD_AGENT_ID => 'holder:42',
            AccountOperationProbeRequest::ACTION => 'inspect',
        ] : [
            CommandConstants::FIELD_AGENT_ID => null,
            CommandConstants::FIELD_RULE_NAME => 'fixture-rule',
        ]));
        $this->poll();
        $deadline = $this->deadline($client);
        self::assertGreaterThanOrEqual($before + CommandChannelWindows::CHANNEL_HELD_SECONDS, $deadline);
        self::assertSame($deadline, $this->timer($client)->getDeadline());
        self::assertFalse($this->loop->hasReadyWork(), 'A future hold is not runnable');
        $this->sendBytes($peer, '{');
        $this->poll();
        self::assertSame($deadline, $this->deadline($client), 'Unrelated input does not renew a hold');
        self::assertSame($deadline, $this->timer($client)->getDeadline());
        $this->makeDue($client);
        $this->poll();
        $reply = $this->replies($peer);
        self::assertCount(1, $reply);
        self::assertSame(['message' => 'Command timed out'], $reply[0]->payload);
        self::assertNull($this->timer($client)->getDeadline());
        self::assertNull($this->deadline($client));
        self::assertFalse($this->loop->hasReadyWork());
    }

    /** @param bool $timeout Whether the old caller reaches its held deadline or closes */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testLatePeerReplyAfterTheFirstCallerLeavesCannotSettleTheRetry(bool $timeout): void
    {
        $manager = new PageAgentRestartTestManager();
        [$first, $server, $firstPeer] = $this->client();
        [, , $secondPeer] = $this->client($server);
        $request = new CommandRequestDTO('retry', 'fixture:hold');
        $this->send($firstPeer, $request);
        $this->poll();
        $old = Hilos::$sr->getNextQueuedSignal();
        $this->send($secondPeer, $request);
        $this->poll();
        $new = Hilos::$sr->getNextQueuedSignal();
        self::assertNotSame($old->meta[SignalDTO::COMMAND_ATTEMPT_ID], $new->meta[SignalDTO::COMMAND_ATTEMPT_ID]);
        if ($timeout) {
            $this->makeDue($first);
            $this->poll();
            self::assertSame(['message' => 'Command timed out'], $this->replies($firstPeer)[0]->payload);
        } else {
            $socket = $first->getSocket();
            $this->sockets = array_filter($this->sockets, static fn (Socket $entry): bool => $entry !== $socket);
            $first->close();
        }
        foreach ([$old, $new] as $index => $accepted) {
            $outbound = new PeerSignalDTO('origin', 'remote', 'fixture', null, $accepted);
            $received = PeerDTO::fromWire($outbound->toJson());
            self::assertInstanceOf(PeerSignalDTO::class, $received);
            self::assertSame($request->command, $received->signal->data->command);
            self::assertSame($accepted->meta[SignalDTO::COMMAND_ATTEMPT_ID], $received->signal->meta[SignalDTO::COMMAND_ATTEMPT_ID]);
            $id = $received->signal->data->correlationId;
            $reply = CommandReplyDTO::ok($id, ['result' => $index]);
            $signal = new SignalDTO(new SignalSource(SignalSource::AGENT, 'fixture'), new SignalType(SignalTypeConstants::COMMAND_REPLY),
                new SignalName($id), $reply, $received->signal->meta);
            $frame = PeerDTO::fromWire(new PeerCommandReplyDTO('remote', 'origin', $signal)->toJson());
            self::assertInstanceOf(PeerCommandReplyDTO::class, $frame);
            ob_start();
            try {
                $manager->deliverCommandReply($frame->signal);
            } finally {
                $log = ob_get_clean();
            }
            self::assertSame($index === 0 ? 1 : 0, substr_count($log, 'Command channel: reply to #retry arrived with nobody holding it'));
            $this->poll();
            self::assertEquals($index === 0 ? [] : [$reply], $this->replies($secondPeer));
        }
    }

    public function testMasterRestartAndAgentCommandWithTheSameCorrelationKeepTheirOwnSockets(): void
    {
        [, $server, $agentPeer] = $this->client();
        [, , $masterPeer] = $this->client($server);
        $door = $this->createMock(AgentRestartDoor::class);
        $door->expects(self::once())->method('requestAgentRestart')->willReturnCallback(static function (CommandRequestDTO $request): void {
            self::assertSame('shared', $request->correlationId);
            self::assertNull($request->commandAttemptId);
        });
        $server->setAgentRestartDoor($door);
        $this->send($agentPeer, new CommandRequestDTO('shared', 'fixture:hold'));
        $this->poll();
        $this->send($masterPeer, new CommandRequestDTO('shared', CliCommands::AGENT_RESTART, [CommandConstants::FIELD_AGENT_ID => 'fixture']));
        $this->poll();
        $this->replyToNextAttempt($server, 'shared');
        $this->poll();
        self::assertEquals([CommandReplyDTO::ok('shared')], $this->replies($agentPeer));
        self::assertSame([], $this->replies($masterPeer));
        $reply = CommandReplyDTO::ok('shared', ['restarted' => true]);
        $server->deliver('shared', $reply);
        $this->poll();
        self::assertEquals([$reply], $this->replies($masterPeer));
        self::assertFalse(Hilos::$sr->hasQueuedSignals());
    }

    public function testExpiryReleasesTheBufferedPipelineAndAbandonsExactlyOnce(): void
    {
        [$client, $server, $peer] = $this->client();
        $sink = $this->createMock(AbandonedCommandSink::class);
        $sink->expects(self::once())->method('onAgentCommandAbandoned')->with('first');
        $server->setAbandonedCommandSink($sink);
        $this->send($peer, new CommandRequestDTO('first', 'fixture:hold'));
        $this->send($peer, new CommandRequestDTO('ping', CommandConstants::COMMAND_PING));
        $this->send($peer, new CommandRequestDTO('second', 'fixture:hold'));
        $this->poll();
        self::assertSame([], $this->replies($peer));
        Hilos::$sr->getNextQueuedSignal();
        $this->makeDue($client);
        $this->poll();
        $replies = $this->replies($peer);
        self::assertSame(['first', 'ping'], array_column($replies, 'correlationId'));
        self::assertFalse($replies[0]->isOk());
        self::assertTrue($replies[1]->isOk());
        self::assertNotNull($this->deadline($client));
        self::assertFalse($this->loop->hasReadyWork());
        $this->replyToNextAttempt($server, 'second');
        $this->poll();
        self::assertSame(['second'], array_column($this->replies($peer), 'correlationId'));
        self::assertNull($this->timer($client)->getDeadline());
    }

    public function testRebindKeepsTheOriginalDeadlineAndClosesTheOldTimer(): void
    {
        [$client, $server, $peer] = $this->client();
        $this->send($peer, new CommandRequestDTO('held', 'fixture:hold'));
        $this->poll();
        $deadline = $this->deadline($client);
        $oldTimer = $this->timer($client);
        $other = new EventLoop();
        try {
            $this->bind($client, $other);
            self::assertSame($deadline, $this->timer($client)->getDeadline());
            self::assertNull($oldTimer->getDeadline());
            self::assertSame(0, $this->loop->registeredCount());
            $this->loop->tick();
            self::assertSame([], $this->replies($peer));
            $this->replyToNextAttempt($server, 'held');
            for ($pass = 0; $pass < 8; ++$pass) {
                $other->tick();
            }
            self::assertSame(['held'], array_column($this->replies($peer), 'correlationId'));
        } finally {
            $client->detachEventLoop();
            $other->close();
        }
    }

    public function testCancelingAnActivatedTimerCannotExpireTheNextHold(): void
    {
        [$client, $server, $peer] = $this->client();
        $this->send($peer, new CommandRequestDTO('first', 'fixture:hold'));
        $this->send($peer, new CommandRequestDTO('second', 'fixture:hold'));
        $this->poll();
        $this->makeDue($client);
        $this->loop->createReadyWork(function () use ($server): void {
            $this->replyToNextAttempt($server, 'first');
        })->markReady();
        $this->poll();
        $replies = $this->replies($peer);
        self::assertSame(['first'], array_column($replies, 'correlationId'));
        self::assertTrue($replies[0]->isOk());
        self::assertNotNull($this->deadline($client));
        self::assertFalse($this->loop->hasReadyWork());
        $this->replyToNextAttempt($server, 'second');
        $this->poll();
        self::assertTrue($this->replies($peer)[0]->isOk());
    }

    public function testSynchronousDoorReplyReleasesTheHoldBeforeTheBufferedNextRequest(): void
    {
        [$client, $server, $peer] = $this->client();
        $door = $this->createMock(DaemonNodeReportTestDoor::class);
        $door->expects(self::once())->method('requestNodeReport')->willReturnCallback(
            static fn (CommandRequestDTO $request) => $server->deliver($request->correlationId, CommandReplyDTO::ok($request->correlationId)),
        );
        $server->setDaemonNodeReportTestDoor($door);
        $this->send($peer, new CommandRequestDTO('sync', CliCommands::DAEMON_TEST_NODE_REPORT));
        $this->send($peer, new CommandRequestDTO('ping', CommandConstants::COMMAND_PING));
        $this->poll();
        self::assertSame(['sync', 'ping'], array_column($this->replies($peer), 'correlationId'));
        self::assertNull($this->deadline($client));
        self::assertNull($this->timer($client)->getDeadline());
        self::assertFalse($this->loop->hasReadyWork());
    }

    /** @param bool $expires Whether the socket window closes inside admission */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testSynchronousJoinHoldsBeforeAdmissionAndReleasesItsBufferedPing(bool $expires): void
    {
        putenv('APP_ENV=production');
        [$client, $server, $console] = $this->client();
        $mesh = $this->createMock(NodeAdmissionMesh::class);
        $mesh->expects(self::once())->method('isStartupKnownNode')->with('a')->willReturn(true);
        $mesh->expects(self::once())->method('isVoter')->with('a')->willReturnCallback(function () use ($client, $server, $expires): bool {
            self::assertNotNull($this->deadline($client));
            self::assertSame($this->deadline($client), $this->timer($client)->getDeadline());
            $this->heldAttempt($client, $server);
            if ($expires) {
                $this->makeDue($client);
            }
            return true;
        });
        $this->withCordonLeader($this->createStub(NodePlacementModeMesh::class), function () use ($mesh, $client, $server, $console, $expires): void {
            Hilos::$cluster->registerNodeAdmissionControl(new NodeAdmissionControl('a', $mesh));
            $this->send($console, new CommandRequestDTO('join', CliCommands::CLUSTER_JOIN, [CommandConstants::FIELD_NODE_ID => 'a']));
            $this->send($console, new CommandRequestDTO('ping', CommandConstants::COMMAND_PING));
            $this->poll();
            self::assertEquals([
                CommandReplyDTO::ok('join', $expires ? ['nodeId' => 'a', 'result' => 'unknown'] : [
                    'nodeId' => 'a', 'result' => 'already_admitted', 'name' => 'Node a', 'role' => 'master',
                    'acceptedStart' => Hilos::$cluster->registry()->node('a')->start, 'hasVote' => true, 'workReadiness' => 'no_declared_capacity',
                ]),
                CommandReplyDTO::ok('ping'),
            ], $this->replies($console));
            self::assertNull($this->deadline($client));
            self::assertNull($this->timer($client)->getDeadline());
            self::assertSame([], new ReflectionProperty(CommandServer::class, 'heldAgentRequests')->getValue($server));
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        });
    }

    /** @param bool $expires Whether the held deadline falls due before the leader's refusal arrives */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testJoinChecksTheHoldWhenTheReplyRunsBeforeTheTimer(bool $expires): void
    {
        [$client, $server, $console] = $this->client();
        $network = new ScriptedPeerNetwork();
        try {
            $pipe = $this->joinNetwork($network);
            $pipe->hold('a');
            $this->send($console, new CommandRequestDTO('join', CliCommands::CLUSTER_JOIN, [CommandConstants::FIELD_NODE_ID => 'missing']));
            $this->send($console, new CommandRequestDTO('ping', CommandConstants::COMMAND_PING));
            $network->within('s', $this->poll(...));
            $network->run();
            $this->heldAttempt($client, $server);
            self::assertSame([], $this->replies($console));

            if ($expires) {
                $this->makeDue($client);
            }
            $pipe->release('a');
            $network->run();
            // Only the peer callback has run. The command socket has not serviced its timer.
            self::assertNull($this->deadline($client));
            self::assertNull($this->timer($client)->getDeadline());
            self::assertSame([], new ReflectionProperty(CommandServer::class, 'heldAgentRequests')->getValue($server));
            $network->within('s', $this->poll(...));
            self::assertEquals([
                $expires ? CommandReplyDTO::ok('join', ['nodeId' => 'missing', 'result' => 'unknown'])
                    : CommandReplyDTO::error('join', 'Node missing: unknown_node'),
                CommandReplyDTO::ok('ping'),
            ], $this->replies($console));
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        } finally {
            $network->close();
        }
    }

    /** @param bool $timeout Whether the original caller waits until expiry or disconnects */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testLateJoinCannotCompleteARepeatWithTheSameCorrelationAndTarget(bool $timeout): void
    {
        [$first, $server, $firstConsole] = $this->client();
        [$second, , $secondConsole] = $this->client($server);
        $network = new ScriptedPeerNetwork();
        try {
            $pipe = $this->joinNetwork($network);
            $entry = $network->server('s');
            $pipe->hold('a');
            $request = new CommandRequestDTO('retry', CliCommands::CLUSTER_JOIN, [CommandConstants::FIELD_NODE_ID => 's']);
            $this->send($firstConsole, $request);
            $network->within('s', $this->poll(...));
            $network->run();
            $attempt = $this->heldAttempt($first, $server);
            self::assertSame([], $this->replies($firstConsole));
            if ($timeout) {
                $this->send($firstConsole, new CommandRequestDTO('ping', CommandConstants::COMMAND_PING));
                $this->makeDue($first);
                $network->within('s', $this->poll(...));
                self::assertEquals([
                    CommandReplyDTO::ok('retry', ['nodeId' => 's', 'result' => 'unknown']),
                    CommandReplyDTO::ok('ping'),
                ], $this->replies($firstConsole));
            } else {
                $socket = $first->getSocket();
                $this->sockets = array_filter($this->sockets, static fn (Socket $entry): bool => $entry !== $socket);
                $first->close();
            }
            self::assertNull($this->deadline($first));
            self::assertSame([], new ReflectionProperty(CommandServer::class, 'heldAgentRequests')->getValue($server));

            $pipe->hold('s');
            $this->send($secondConsole, $request);
            $network->within('s', $this->poll(...));
            self::assertNotSame($attempt, $this->heldAttempt($second, $server));
            $pipe->release('a');
            $network->run();
            $network->within('s', $this->poll(...));
            self::assertSame([], $this->replies($firstConsole));
            self::assertSame([], $this->replies($secondConsole));
            self::assertNotNull($this->deadline($second));

            $pipe->release('s');
            $network->run();
            $network->within('s', $this->poll(...));
            self::assertEquals([CommandReplyDTO::ok('retry', [
                'nodeId' => 's', 'result' => 'already_admitted', 'name' => 'Node s', 'role' => 'slave',
                'acceptedStart' => $entry->localStart(), 'hasVote' => false, 'workReadiness' => 'no_declared_capacity',
            ])], $this->replies($secondConsole));
            self::assertNull($this->deadline($second));
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        } finally {
            $network->close();
        }
    }

    public function testSynchronousCordonHoldsBeforeTheOutcomeAndReleasesItsBufferedPing(): void
    {
        putenv('APP_ENV=production');
        [$client, , $console] = $this->client();
        $mesh = $this->createMock(NodePlacementModeMesh::class);
        $mesh->expects(self::once())->method('applyPlacementModeOrder')->willReturnCallback(
            function (PeerPlacementModeDTO $order, Closure $complete) use ($client): void {
                self::assertNotNull($this->deadline($client));
                self::assertSame($this->deadline($client), $this->timer($client)->getDeadline());
                Hilos::$cluster->registry()->withdrawPlacementStatement('a');
                $complete(new PeerRequestOutcome(DeliveryOutcome::Done, reply: new PeerPlacementModeStatusDTO($order->mode, $order->revision)));
            },
        );
        $this->withCordonLeader($mesh, function () use ($client, $console): void {
            $this->send($console, new CommandRequestDTO('cordon', CliCommands::CLUSTER_CORDON, [CommandConstants::FIELD_NODE_ID => 'a']));
            $this->send($console, new CommandRequestDTO('ping', CommandConstants::COMMAND_PING));
            $this->poll();
            self::assertEquals([
                CommandReplyDTO::ok('cordon', ['nodeId' => 'a', 'result' => 'applied', 'mode' => 'open', 'revision' => 0, 'confirmed' => false]),
                CommandReplyDTO::ok('ping'),
            ], $this->replies($console));
            self::assertNull($this->deadline($client));
            self::assertNull($this->timer($client)->getDeadline());
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        });
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testLateCordonCannotAnswerAReusedCorrelationAfterExpiryOrDisconnect(bool $timeout): void
    {
        [$first, $server, $firstConsole] = $this->client();
        [$second, , $secondConsole] = $this->client($server);
        $mesh = $this->createMock(NodePlacementModeMesh::class);
        $pending = [];
        $mesh->expects(self::exactly(2))->method('orderPlacementMode')->willReturnCallback(
            static function (string $nodeId, PeerPlacementModeDTO $order, Closure $complete) use (&$pending): void {
                $pending[$nodeId] = $complete;
            },
        );
        $this->withCordonLeader($mesh, function () use ($first, $firstConsole, $second, $secondConsole, $timeout, &$pending): void {
            $this->send($firstConsole, new CommandRequestDTO('retry', CliCommands::CLUSTER_CORDON, [CommandConstants::FIELD_NODE_ID => 's']));
            $this->poll();
            self::assertArrayHasKey('s', $pending);
            self::assertSame([], $this->replies($firstConsole));
            self::assertNotNull($this->deadline($first));
            if ($timeout) {
                $this->send($firstConsole, new CommandRequestDTO('ping', CommandConstants::COMMAND_PING));
                $this->makeDue($first);
                $this->poll();
                self::assertEquals([
                    CommandReplyDTO::ok('retry', ['nodeId' => 's', 'result' => 'unknown', 'mode' => null, 'revision' => null, 'confirmed' => false]),
                    CommandReplyDTO::ok('ping'),
                ], $this->replies($firstConsole));
            } else {
                $socket = $first->getSocket();
                $this->sockets = array_filter($this->sockets, static fn (Socket $entry): bool => $entry !== $socket);
                $first->close();
                self::assertSame([], $this->replies($firstConsole));
            }
            self::assertNull($this->deadline($first));

            $this->send($secondConsole, new CommandRequestDTO('retry', CliCommands::CLUSTER_CORDON, [CommandConstants::FIELD_NODE_ID => 't']));
            $this->poll();
            self::assertArrayHasKey('t', $pending);
            $pending['s'](new PeerRequestOutcome(DeliveryOutcome::Done, reply: new PeerPlacementModeStatusDTO(NodePlacementMode::Blocked, 1)));
            $this->poll();
            self::assertSame([], $this->replies($firstConsole));
            self::assertSame([], $this->replies($secondConsole));
            self::assertNotNull($this->deadline($second));

            $pending['t'](new PeerRequestOutcome(DeliveryOutcome::Refused));
            $this->poll();
            self::assertEquals([
                CommandReplyDTO::error('retry', 'Node t: node_refused (placement open, revision 0)'),
            ], $this->replies($secondConsole));
            self::assertNull($this->deadline($second));
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        });
    }

    /** A drain in progress is given up only once the operator repeats the command with consent. */
    public function testSynchronousUncordonHoldsBeforeTheOutcomeAndCancelsADrainOnlyWithConsent(): void
    {
        putenv('APP_ENV=production');
        [$client, , $console] = $this->client();
        $mesh = $this->createMock(NodePlacementModeMesh::class);
        $mesh->expects(self::once())->method('applyPlacementModeOrder')->willReturnCallback(
            static function (PeerPlacementModeDTO $order, Closure $complete): void {
                Hilos::$cluster->registry()->notePlacementMode('a', $order->mode, $order->revision, 3.0);
                $complete(new PeerRequestOutcome(DeliveryOutcome::Done, reply: new PeerPlacementModeStatusDTO($order->mode, $order->revision)));
            },
        );
        $drains = $this->createMock(NodeDrainMesh::class);
        $drains->method('drainStart')->willReturn('run');
        $drains->expects(self::exactly(2))->method('requestDrain')->willReturnCallback(
            function (string $nodeId, PeerNodeDrainDTO $request, Closure $reply) use ($client): void {
                self::assertNotNull($this->deadline($client));
                self::assertSame($this->deadline($client), $this->timer($client)->getDeadline());
                $reply(new PeerRequestOutcome(DeliveryOutcome::Done, reply: new PeerNodeDrainStatusDTO('run', $request->revision, 1, 'in_progress')));
            },
        );
        $this->withCordonLeader($mesh, function () use ($client, $console): void {
            Hilos::$cluster->registry()->recordPeer(NodeIdentity::of('a', 'a', NodeRole::Master, []), 1.0, 'run');
            Hilos::$cluster->registry()->notePlacementMode('a', NodePlacementMode::Blocked, 7, 2.0);
            $this->send($console, new CommandRequestDTO('first', CliCommands::CLUSTER_UNCORDON, [CommandConstants::FIELD_NODE_ID => 'a']));
            $this->send($console, new CommandRequestDTO('second', CliCommands::CLUSTER_UNCORDON,
                [CommandConstants::FIELD_NODE_ID => 'a', 'cancelDrain' => true]));
            $this->send($console, new CommandRequestDTO('ping', CommandConstants::COMMAND_PING));
            $this->poll();
            self::assertEquals([
                CommandReplyDTO::error('first', 'Node a: drain_active (drain in_progress, placement blocked, revision 7).'
                    . ' To cancel the drain and reopen the node, repeat with --cancel-drain'),
                CommandReplyDTO::ok('second', ['nodeId' => 'a', 'result' => 'applied', 'mode' => 'open', 'revision' => 8, 'confirmed' => true,
                    'drain' => 'in_progress', 'workReadiness' => 'no_declared_capacity', 'browserEntrance' => null]),
                CommandReplyDTO::ok('ping'),
            ], $this->replies($console));
            self::assertNull($this->deadline($client));
            self::assertNull($this->timer($client)->getDeadline());
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        }, $drains);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testLateUncordonCannotAnswerAReusedCorrelationAfterExpiryOrDisconnect(bool $timeout): void
    {
        [$first, $server, $firstConsole] = $this->client();
        [$second, , $secondConsole] = $this->client($server);
        $mesh = $this->createMock(NodePlacementModeMesh::class);
        $pending = [];
        $mesh->expects(self::exactly(2))->method('orderPlacementMode')->willReturnCallback(
            static function (string $nodeId, PeerPlacementModeDTO $order, Closure $complete) use (&$pending): void {
                $pending[$nodeId] = $complete;
            },
        );
        $drains = $this->createStub(NodeDrainMesh::class);
        $drains->method('drainStart')->willReturn('run');
        $drains->method('requestDrain')->willReturnCallback(
            static function (string $nodeId, PeerNodeDrainDTO $request, Closure $reply): void {
                $reply(new PeerRequestOutcome(DeliveryOutcome::Done, reply: new PeerNodeDrainStatusDTO('run', $request->revision, 0, 'none')));
            },
        );
        $this->withCordonLeader($mesh, function () use ($first, $firstConsole, $second, $secondConsole, $timeout, &$pending): void {
            foreach (['s', 't'] as $nodeId) {
                Hilos::$cluster->registry()->recordPeer(NodeIdentity::of($nodeId, $nodeId, NodeRole::Slave, []), 1.0, 'run');
                Hilos::$cluster->registry()->notePlacementMode($nodeId, NodePlacementMode::Blocked, 1, 2.0);
            }
            $this->send($firstConsole, new CommandRequestDTO('retry', CliCommands::CLUSTER_UNCORDON, [CommandConstants::FIELD_NODE_ID => 's']));
            $this->poll();
            self::assertArrayHasKey('s', $pending);
            self::assertSame([], $this->replies($firstConsole));
            if ($timeout) {
                $this->makeDue($first);
                $this->poll();
                self::assertEquals([CommandReplyDTO::ok('retry', [
                    'nodeId' => 's', 'result' => 'unknown', 'mode' => null, 'revision' => null, 'confirmed' => false,
                    'drain' => null, 'workReadiness' => null, 'browserEntrance' => null,
                ])], $this->replies($firstConsole));
            } else {
                $socket = $first->getSocket();
                $this->sockets = array_filter($this->sockets, static fn (Socket $entry): bool => $entry !== $socket);
                $first->close();
            }
            self::assertNull($this->deadline($first));

            $this->send($secondConsole, new CommandRequestDTO('retry', CliCommands::CLUSTER_UNCORDON, [CommandConstants::FIELD_NODE_ID => 't']));
            $this->poll();
            self::assertArrayHasKey('t', $pending);
            $pending['s'](new PeerRequestOutcome(DeliveryOutcome::Done, reply: new PeerPlacementModeStatusDTO(NodePlacementMode::Open, 2)));
            $this->poll();
            self::assertSame([], $this->replies($firstConsole));
            self::assertSame([], $this->replies($secondConsole));
            self::assertNotNull($this->deadline($second));

            $pending['t'](new PeerRequestOutcome(DeliveryOutcome::Refused));
            $this->poll();
            self::assertEquals([
                CommandReplyDTO::error('retry', 'Node t: node_refused (placement blocked, revision 1)'),
            ], $this->replies($secondConsole));
            self::assertNull($this->deadline($second));
        }, $drains);
    }

    /** Neither record can be addressed: the start of 's' is not known, and 't' states less than it once did. */
    public function testUncordonOfANodeWithAnUnreadDrainNamesOnlyAConfirmedMode(): void
    {
        [, , $console] = $this->client();
        $mesh = $this->createMock(NodePlacementModeMesh::class);
        $mesh->expects(self::never())->method('orderPlacementMode');
        $this->withCordonLeader($mesh, function () use ($console): void {
            Hilos::$cluster->registry()->notePlacementMode('s', NodePlacementMode::Blocked, 2, 2.0);
            Hilos::$cluster->registry()->notePlacementMode('t', NodePlacementMode::Blocked, 2, 2.0);
            Hilos::$cluster->registry()->notePlacementMode('t', NodePlacementMode::Blocked, 1, 3.0);
            foreach (['s', 't'] as $nodeId) {
                $this->send($console, new CommandRequestDTO($nodeId, CliCommands::CLUSTER_UNCORDON, [CommandConstants::FIELD_NODE_ID => $nodeId]));
            }
            $this->poll();
            $wayOn = '. To cancel the drain and reopen the node, repeat with --cancel-drain';
            self::assertEquals([
                CommandReplyDTO::error('s', 'Node s: drain_unconfirmed (placement blocked, revision 2)' . $wayOn),
                CommandReplyDTO::error('t', 'Node t: drain_unconfirmed' . $wayOn),
            ], $this->replies($console));
        }, $this->createStub(NodeDrainMesh::class));
    }

    public function testCordonReportsUnknownWhenTheTargetCompletesWithoutItsPlacementStatus(): void
    {
        [$client, , $console] = $this->client();
        $mesh = $this->createMock(NodePlacementModeMesh::class);
        $pending = null;
        $mesh->expects(self::once())->method('orderPlacementMode')->with('s')->willReturnCallback(
            static function (string $nodeId, PeerPlacementModeDTO $order, Closure $complete) use (&$pending): void {
                $pending = $complete;
            },
        );
        $this->withCordonLeader($mesh, function () use ($client, $console, &$pending): void {
            $this->send($console, new CommandRequestDTO('cordon', CliCommands::CLUSTER_CORDON, [CommandConstants::FIELD_NODE_ID => 's']));
            $this->poll();
            self::assertInstanceOf(Closure::class, $pending);
            self::assertNotNull($this->deadline($client));
            self::assertSame([], $this->replies($console));

            $pending(new PeerRequestOutcome(DeliveryOutcome::Done));
            $this->poll();
            self::assertEquals([
                CommandReplyDTO::ok('cordon', ['nodeId' => 's', 'result' => 'unknown', 'mode' => 'open', 'revision' => 0, 'confirmed' => true]),
            ], $this->replies($console));
            self::assertNull($this->deadline($client));
            self::assertNull($this->timer($client)->getDeadline());
        });
    }

    public function testCordonReportsUnknownWhenTheLocalOrderCanHaveRunBeforeAThrow(): void
    {
        [$client, , $console] = $this->client();
        $mesh = $this->createMock(NodePlacementModeMesh::class);
        $mesh->expects(self::once())->method('applyPlacementModeOrder')->willReturnCallback(
            static function (PeerPlacementModeDTO $order, Closure $complete): void {
                $complete(new PeerRequestOutcome(DeliveryOutcome::Done, reply: new PeerPlacementModeStatusDTO($order->mode, $order->revision)));
                throw new RuntimeException('Could not finish publishing the mode');
            },
        );
        $this->withCordonLeader($mesh, function () use ($client, $console): void {
            $this->send($console, new CommandRequestDTO('cordon', CliCommands::CLUSTER_CORDON, [CommandConstants::FIELD_NODE_ID => 'a']));
            $this->send($console, new CommandRequestDTO('ping', CommandConstants::COMMAND_PING));
            $this->poll();
            self::assertEquals([
                CommandReplyDTO::ok('cordon', ['nodeId' => 'a', 'result' => 'unknown', 'mode' => null, 'revision' => null, 'confirmed' => false]),
                CommandReplyDTO::ok('ping'),
            ], $this->replies($console));
            self::assertNull($this->deadline($client));
        });
    }

    public function testCordonPropagatesFailureToArmTheHoldBeforeApplyingTheOrder(): void
    {
        [$client, , $console] = $this->client();
        $mesh = $this->createMock(NodePlacementModeMesh::class);
        $mesh->expects(self::never())->method('applyPlacementModeOrder');
        $failure = new RuntimeException('Native timer registration unavailable');
        $loop = TimerRegistrationFixture::loop(static function () use ($failure): never {
            throw $failure;
        });
        $this->timer($client)->close();
        new ReflectionProperty(CommandClient::class, 'heldTimer')->setValue(
            $client,
            $loop->createTimer(static fn () => self::fail('A failed timer cannot wake the client')),
        );
        try {
            $this->withCordonLeader($mesh, function () use ($client, $console, $failure): void {
                $this->send($console, new CommandRequestDTO('cordon', CliCommands::CLUSTER_CORDON, [CommandConstants::FIELD_NODE_ID => 'a']));
                try {
                    $this->poll();
                    self::fail('Arming the command deadline must fail the client portion');
                } catch (EventLoopException $caught) {
                    self::assertSame($failure, $caught->getPrevious());
                }
                $client->write();
                self::assertSame([], $this->replies($console));
            });
        } finally {
            $client->detachEventLoop();
            $loop->close();
        }
    }

    /** @param array<string, mixed> $payload Arguments entered by the operator */
    #[TestWith([[]])]
    #[TestWith([[CommandConstants::FIELD_NODE_ID => 42]])]
    #[TestWith([[CommandConstants::FIELD_NODE_ID => '  ']])]
    public function testCordonRefusesAMissingOrInvalidNodeId(array $payload): void
    {
        [, , $console] = $this->client();
        $this->send($console, new CommandRequestDTO('cordon', CliCommands::CLUSTER_CORDON, $payload));
        $this->send($console, new CommandRequestDTO('ping', CommandConstants::COMMAND_PING));
        $this->poll();
        self::assertEquals([
            CommandReplyDTO::error('cordon', 'Node id is missing or invalid (invalid_node_id)'),
            CommandReplyDTO::ok('ping'),
        ], $this->replies($console));
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    /**
     * @param array<string, mixed> $payload Arguments of the command
     * @param string $refusal Expected reason
     */
    #[TestWith([['nodeId' => 's', 'cancelDrain' => 'true'], 'Consent to cancel a drain must be true or false (invalid_cancel_drain)'])]
    #[TestWith([['nodeId' => 's', 'cancelDrain' => null], 'Consent to cancel a drain must be true or false (invalid_cancel_drain)'])]
    #[TestWith([['cancelDrain' => true], 'Node id is missing or invalid (invalid_node_id)'])]
    public function testUncordonRefusesAMalformedPayloadBeforeTheLeader(array $payload, string $refusal): void
    {
        [, , $console] = $this->client();
        $this->send($console, new CommandRequestDTO('uncordon', CliCommands::CLUSTER_UNCORDON, $payload));
        $this->send($console, new CommandRequestDTO('ping', CommandConstants::COMMAND_PING));
        $this->poll();
        self::assertEquals([CommandReplyDTO::error('uncordon', $refusal), CommandReplyDTO::ok('ping')], $this->replies($console));
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    public function testStandaloneCordonRefusesAValidTarget(): void
    {
        $flag = EnvConstants::CLUSTER_ENABLED->name;
        $previous = getenv($flag);
        putenv($flag . '=false');
        Hilos::$cluster = new ClusterContext();
        try {
            [, , $console] = $this->client();
            $this->send($console, new CommandRequestDTO('cordon', CliCommands::CLUSTER_CORDON, [CommandConstants::FIELD_NODE_ID => 's']));
            $this->poll();
            self::assertEquals([CommandReplyDTO::error('cordon', 'Node s: cluster_disabled')], $this->replies($console));
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        } finally {
            putenv($previous === false ? $flag : $flag . '=' . $previous);
        }
    }

    public function testCordonRefusesWhileTheClusterCommandEntryIsStarting(): void
    {
        $network = new ScriptedPeerNetwork();
        try {
            $network->addNode('s', NodeRole::Slave, router: Hilos::$sr);
            $network->within('s', function (): void {
                [, , $console] = $this->client();
                $this->send($console, new CommandRequestDTO('cordon', CliCommands::CLUSTER_CORDON, [CommandConstants::FIELD_NODE_ID => 's']));
                $this->poll();
                self::assertEquals([CommandReplyDTO::error('cordon', 'Node s: no_leader')], $this->replies($console));
                self::assertNull(Hilos::$sr->getNextQueuedSignal());
            });
        } finally {
            $network->close();
        }
    }

    public function testAGrantHoldsItsSocketUntilTheLeaderHasDecidedAndReleasesTheBufferedPing(): void
    {
        [$client, , $console] = $this->client();
        $this->withVoteLeader(function (ClusterCoordinator $coordinator, FakeConsensusMesh $mesh) use ($client, $console): void {
            $this->confirmRecord($mesh, 'b');
            $base = $coordinator->voterRecord();
            $asked = count($mesh->recordRequests);
            $this->send($console, $this->vote(CliCommands::CLUSTER_VOTE_GRANT, 1, 'd00000000000000d'));
            $this->send($console, new CommandRequestDTO('ping', CommandConstants::COMMAND_PING));
            $this->poll();
            self::assertSame(['d'], array_slice($mesh->askedForRecord(), $asked), 'The leader asks the candidate for its state');
            self::assertSame([], $this->replies($console));
            self::assertNotNull($this->deadline($client));

            $this->confirmRecord($mesh, 'd', ['a', 'b']);
            $coordinator->tick(1004.0);
            $this->poll();
            self::assertSame(2, $coordinator->voterRecord()->number, 'Precondition: the leader has written the record');
            self::assertSame([], $this->replies($console), 'A record that only its author has saved is not accepted');

            $this->confirmRecord($mesh, 'b');
            $this->poll();
            $written = new VoterSetRecord(1, 2, [...$base->voters, new VoterPair('d', PeerTestVoting::fileId('d'))], 'd00000000000000d');
            self::assertEquals([
                CommandReplyDTO::ok('vote', ['nodeId' => 'd', 'result' => 'accepted', 'voterSet' => $written->toArray(), 'quorumSize' => 2]),
                CommandReplyDTO::ok('ping'),
            ], $this->replies($console));
            self::assertNull($this->deadline($client));
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        });
    }

    /** @param bool $timeout Whether the original caller waits until expiry or disconnects */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testLateAnswerToAGrantCannotCompleteANewRequestWithTheSameCorrelation(bool $timeout): void
    {
        [$first, $server, $firstConsole] = $this->client();
        [$second, , $secondConsole] = $this->client($server);
        $network = new ScriptedPeerNetwork();
        try {
            $pipe = $this->joinNetwork($network);
            $network->within('a', $network->server('a')->bindVoterSetControl(...));
            $pipe->hold('a');
            $this->send($firstConsole, $this->vote(CliCommands::CLUSTER_VOTE_GRANT, 1, 'd00000000000000d'));
            $network->within('s', $this->poll(...));
            $network->run();
            $attempt = $this->heldAttempt($first, $server);
            self::assertSame([], $this->replies($firstConsole));
            if ($timeout) {
                $this->makeDue($first);
                $network->within('s', $this->poll(...));
                self::assertEquals([
                    CommandReplyDTO::ok('vote', ['nodeId' => 'd', 'result' => 'unknown', 'voterSet' => null, 'quorumSize' => null]),
                ], $this->replies($firstConsole));
            } else {
                $socket = $first->getSocket();
                $this->sockets = array_filter($this->sockets, static fn (Socket $entry): bool => $entry !== $socket);
                $first->close();
            }
            self::assertNull($this->deadline($first));

            $pipe->hold('s');
            $this->send($secondConsole, $this->vote(ClusterCommandConstants::VOTE_STATUS_COMMAND, null, 'd00000000000000d'));
            $network->within('s', $this->poll(...));
            self::assertNotSame($attempt, $this->heldAttempt($second, $server));
            $pipe->release('a');
            $network->run();
            $network->within('s', $this->poll(...));
            self::assertSame([], $this->replies($firstConsole));
            self::assertSame([], $this->replies($secondConsole), 'The refusal of the grant belongs to the caller that is gone');
            self::assertNotNull($this->deadline($second));

            $pipe->release('s');
            $network->run();
            $network->within('s', $this->poll(...));
            $record = $network->within('a', static fn (): array => Hilos::$cluster->leadership()->voterRecord()->toArray());
            self::assertEquals([
                CommandReplyDTO::ok('vote', ['nodeId' => 'd', 'result' => 'not_started', 'voterSet' => $record, 'quorumSize' => 1]),
            ], $this->replies($secondConsole));
            self::assertNull($this->deadline($second));
        } finally {
            $network->close();
        }
    }

    public function testAVoteRefusedByALeaderThatIsNotConfirmedOrNoLongerLeadsNamesNoVoterSet(): void
    {
        [, , $console] = $this->client();
        $this->withVoteLeader(function (ClusterCoordinator $coordinator, FakeConsensusMesh $mesh) use ($console): void {
            $unconfirmed = CommandReplyDTO::error(
                'vote', 'Node d: leader_unconfirmed. The leader has just been elected. Repeat the command.',
            );
            $this->send($console, $this->vote(CliCommands::CLUSTER_VOTE_GRANT, 1, 'd00000000000000d'));
            $this->send($console, $this->vote(ClusterCommandConstants::VOTE_STATUS_COMMAND, null, 'd00000000000000d'));
            $this->poll();
            self::assertEquals([$unconfirmed, $unconfirmed], $this->replies($console));

            $this->confirmRecord($mesh, 'b');
            $this->send($console, $this->vote(CliCommands::CLUSTER_VOTE_GRANT, 1, 'd00000000000000d'));
            $this->poll();
            self::assertSame([], $this->replies($console), 'Precondition: the candidate is being asked');
            $mesh->online = ['a'];
            $coordinator->noteMembershipChanged();
            $coordinator->tick(1004.0);
            $this->poll();
            self::assertEquals([CommandReplyDTO::error('vote', 'Node d: not_leader')], $this->replies($console));
        });
    }

    public function testALeaderWithoutTheControlOfTheVoterSetAnswersAVoteCommandAsNotLeader(): void
    {
        [, , $console] = $this->client();
        $mesh = $this->createMock(NodePlacementModeMesh::class);
        $mesh->expects(self::never())->method('orderPlacementMode');
        $this->withCordonLeader($mesh, function () use ($console): void {
            self::assertNull(Hilos::$cluster->voterSetControl());
            $this->send($console, $this->vote(CliCommands::CLUSTER_VOTE_GRANT, 1, 'd00000000000000d'));
            $this->send($console, $this->vote(ClusterCommandConstants::VOTE_STATUS_COMMAND, 1, 'd00000000000000d'));
            $this->poll();
            $notLeader = CommandReplyDTO::error('vote', 'Node d: not_leader');
            self::assertEquals([$notLeader, $notLeader], $this->replies($console));
        });
    }

    /**
     * @param string $command Vote command on the wire
     * @param array<string, mixed> $payload Fields beside the target
     */
    #[TestWith(['cluster:vote:grant', []], 'grant without a change')]
    #[TestWith(['cluster:vote:grant', ['voterSetNumber' => 1]], 'grant without an id')]
    #[TestWith(['cluster:vote:grant', ['changeId' => '0123456789abcdef']], 'grant without a number')]
    #[TestWith(['cluster:vote:grant', ['voterSetNumber' => null, 'changeId' => '0123456789abcdef']], 'grant with no number chosen')]
    #[TestWith(['cluster:vote:grant', ['voterSetNumber' => 0, 'changeId' => '0123456789abcdef']], 'number zero')]
    #[TestWith(['cluster:vote:grant', ['voterSetNumber' => '1', 'changeId' => '0123456789abcdef']], 'number supplied as text')]
    #[TestWith(['cluster:vote:grant', ['voterSetNumber' => 1, 'changeId' => '0123456789ABCDEF']], 'id in capital letters')]
    #[TestWith(['cluster:vote:grant', ['voterSetNumber' => 1, 'changeId' => '0123456789abcde']], 'id one digit short')]
    #[TestWith(['cluster:vote:grant', ['voterSetNumber' => 1, 'changeId' => '0123456789abcdef0']], 'id one digit long')]
    #[TestWith(['cluster:vote:grant', ['voterSetNumber' => 1, 'changeId' => 123]], 'id supplied as a number')]
    #[TestWith(['cluster:vote:revoke', ['voterSetNumber' => null, 'changeId' => '0123456789abcdef']], 'removal with no number chosen')]
    #[TestWith(['cluster:vote:revoke', ['voterSetNumber' => 0, 'changeId' => '0123456789abcdef']], 'removal from number zero')]
    #[TestWith(['cluster:vote:revoke', ['voterSetNumber' => 1, 'changeId' => '0123456789abcde']], 'removal with an id one digit short')]
    #[TestWith(['cluster:vote:status', ['changeId' => '0123456789abcdef']], 'status request without the number key')]
    #[TestWith(['cluster:vote:status', ['voterSetNumber' => 0, 'changeId' => '0123456789abcdef']], 'status request with number zero')]
    #[TestWith(['cluster:vote:status', ['voterSetNumber' => null]], 'status request without an id')]
    public function testAVoteCommandWithoutAValidChangeIsRefusedBeforeTheLeader(string $command, array $payload): void
    {
        [, , $console] = $this->client();
        $this->withVoteLeader(function (ClusterCoordinator $coordinator, FakeConsensusMesh $mesh) use ($console, $command, $payload): void {
            $this->confirmRecord($mesh, 'b');
            $asked = count($mesh->recordRequests);
            $this->send($console, new CommandRequestDTO('vote', $command, [CommandConstants::FIELD_NODE_ID => 'd'] + $payload));
            $this->send($console, new CommandRequestDTO('ping', CommandConstants::COMMAND_PING));
            $this->poll();
            self::assertEquals([
                CommandReplyDTO::error('vote', 'Voter set number or change id is missing or invalid (invalid_change)'),
                CommandReplyDTO::ok('ping'),
            ], $this->replies($console));
            self::assertCount($asked, $mesh->recordRequests);
        });
    }

    public function testAnOutcomeThatCannotBeToldLeavesTheLeaderRunningAndEndsAsUnknown(): void
    {
        $this->withVoteLeader(function (ClusterCoordinator $coordinator, FakeConsensusMesh $mesh): void {
            $this->confirmRecord($mesh, 'b');
            $told = [];
            Hilos::$cluster->leaderCommands()->grantVote('d', 1, 'd00000000000000d', TimeHelper::nowMs() + 30_000,
                static function (VoterChangeOutcome|ClusterLeaderCommandEnd $outcome) use (&$told): void {
                    $told[] = $outcome;
                    throw new RuntimeException('The answer could not be built');
                });
            self::assertSame([], $told);

            $this->confirmRecord($mesh, 'd', []);

            self::assertCount(2, $told);
            self::assertSame(VoterChangeRefusal::CandidateNotLinked, $told[0]->refusal);
            self::assertSame(ClusterLeaderCommandEnd::Unknown, $told[1], 'The caller is told that much');
            self::assertTrue($coordinator->amLeader());
        });
    }

    public function testARemovalWhosePublicationFailedAfterItsRecordWasSavedIsAnsweredAsAccepted(): void
    {
        [, , $console] = $this->client();
        $this->withVoteLeader(function (ClusterCoordinator $coordinator, FakeConsensusMesh $mesh) use ($console): void {
            $this->confirmRecord($mesh, 'b');
            $mesh->onVotingPublication = static fn (): never => throw new ClusterException('The voting fact could not be published');
            $this->expectOutputRegex("/Leader command cluster:vote:revoke for node b, change 'b00000000000000b':"
                . ' failed after its record was saved: The voting fact could not be published/');

            $this->send($console, $this->vote(CliCommands::CLUSTER_VOTE_REVOKE, 1, 'b00000000000000b', 'b'));
            $this->poll();
            $written = new VoterSetRecord(1, 2, [new VoterPair('a', PeerTestVoting::fileId('a'))], 'b00000000000000b');
            self::assertEquals($written, $coordinator->voterRecord(), 'The change has started');
            self::assertSame([], $this->replies($console), 'The failure of the publication is no answer');

            $coordinator->tick(1004.0);
            $this->poll();
            self::assertEquals([CommandReplyDTO::ok('vote', [
                'nodeId' => 'b', 'result' => 'accepted', 'voterSet' => $written->toArray(), 'quorumSize' => 1,
            ])], $this->replies($console));
        });
    }

    public function testDisconnectCancelsAnActivatedDeadlineAndCannotReattach(): void
    {
        [$client, $server, $peer] = $this->client();
        $sink = $this->createMock(AbandonedCommandSink::class);
        $sink->expects(self::once())->method('onAgentCommandAbandoned')->with('held');
        $server->setAbandonedCommandSink($sink);
        $this->send($peer, new CommandRequestDTO('held', 'fixture:hold'));
        $this->poll();
        $this->makeDue($client);
        $timer = $this->timer($client);
        $this->loop->createReadyWork($client->close(...))->markReady();
        $this->poll();
        $this->bind($client, $this->loop);
        self::assertNull($timer->getDeadline());
        self::assertNull($this->timer($client));
        self::assertSame(0, $this->loop->registeredCount());
        self::assertFalse($this->loop->hasReadyWork());
        $this->clients = [];
        $this->sockets = array_values(array_filter($this->sockets, static fn (Socket $socket): bool => $socket === $peer));
    }

    protected function setUp(): void
    {
        $this->previousEnv = Hilos::$env;
        $this->previousRouter = Hilos::$sr;
        $this->previousCluster = Hilos::$cluster;
        $this->previousAppEnv = getenv('APP_ENV');
        $this->previousReadSize = getenv('SOCKET_READ_BUFFER_SIZE');
        putenv('APP_ENV=test');
        putenv('SOCKET_READ_BUFFER_SIZE=65536');
        Hilos::$env = new EnvAccessor();
        Hilos::$sr = new SignalRouter();
        Hilos::$cluster = null;
        $this->loop = new EventLoop();
    }

    protected function tearDown(): void
    {
        foreach ($this->clients as $client) {
            $client->detachEventLoop();
        }
        $this->loop->close();
        foreach ($this->sockets as $socket) {
            socket_close($socket);
        }
        Hilos::$env = $this->previousEnv;
        Hilos::$sr = $this->previousRouter;
        Hilos::$cluster = $this->previousCluster;
        putenv($this->previousAppEnv === false ? 'APP_ENV' : 'APP_ENV=' . $this->previousAppEnv);
        putenv($this->previousReadSize === false ? 'SOCKET_READ_BUFFER_SIZE' : 'SOCKET_READ_BUFFER_SIZE=' . $this->previousReadSize);
    }

    /**
     * @param CommandClient $client Socket waiting for its own attempt
     * @param CommandServer $server Server holding this socket
     * @return string Attempt registered on both sides
     */
    private function heldAttempt(CommandClient $client, CommandServer $server): string
    {
        $attempt = new ReflectionProperty(CommandClient::class, 'heldAttemptId')->getValue($client);
        self::assertIsString($attempt);
        $held = new ReflectionProperty(CommandServer::class, 'heldAgentRequests')->getValue($server);
        self::assertSame([$attempt], array_keys($held));
        self::assertSame($client, $held[$attempt]['client']);
        return $attempt;
    }

    /**
     * @param ScriptedPeerNetwork Network shared by the leader and the command entry
     * @return ScriptedPeerPipe Established link from slave s to leader a
     */
    private function joinNetwork(ScriptedPeerNetwork $network): ScriptedPeerPipe
    {
        $network->addNode('a');
        $network->addNode('s', NodeRole::Slave, router: Hilos::$sr);
        $leader = $network->server('a');
        $entry = $network->server('s');
        $network->within('a', static function () use ($leader): void {
            $coordinator = PeerTestVoting::coordinator(new ClusterConsensusConfig('a', ['a'], 1, 1000, 1000, 100), $leader,
                new NullLeadershipObserver());
            new ReflectionProperty(PeerServer::class, 'coordinator')->setValue($leader, $coordinator);
            Hilos::$cluster->registerLeadership($coordinator);
            $leader->bindLeaderCommands();
            $coordinator->tick(1000.0);
            $coordinator->tick(1002.0);
        });
        $network->within('s', static function () use ($entry): void {
            $membership = new MembershipLeadership();
            new ReflectionProperty(PeerServer::class, 'membershipLeadership')->setValue($entry, $membership);
            Hilos::$cluster->registerLeadership($membership);
            $entry->bindLeaderCommands();
        });
        $pipe = $network->link('s', 'a');
        $network->run();
        return $pipe;
    }

    /** @param NodePlacementModeMesh $mesh Destination of the leader's placement mode orders
     * @param Closure(): void $exercise Socket test in the leader's process context
     * @param ?NodeDrainMesh $drains Route to the drain records, for the tests that lift a block
     */
    private function withCordonLeader(NodePlacementModeMesh $mesh, Closure $exercise, ?NodeDrainMesh $drains = null): void
    {
        $network = new ScriptedPeerNetwork();
        try {
            $network->addNode('a', router: Hilos::$sr);
            $server = $network->server('a');
            $network->within('a', static function () use ($server, $mesh, $exercise, $drains): void {
                $cluster = Hilos::$cluster;
                $coordinator = PeerTestVoting::coordinator(new ClusterConsensusConfig('a', ['a'], 1, 1000, 1000, 100), $server,
                    new NullLeadershipObserver());
                $cluster->registerLeadership($coordinator);
                $coordinator->tick(1000.0);
                $coordinator->tick(1002.0);
                foreach (['s', 't'] as $nodeId) {
                    $cluster->registry()->recordPeer(NodeIdentity::of($nodeId, $nodeId, NodeRole::Slave, []), 1.0);
                }
                foreach (['a', 's', 't'] as $nodeId) {
                    $cluster->registry()->notePlacementMode($nodeId, NodePlacementMode::Open, 0, 1.0);
                }
                $control = new NodePlacementModeControl('a', $mesh);
                $cluster->registerLeaderCommands(new ClusterLeaderCommands($cluster, 'a', $server, $control));
                if ($drains !== null) {
                    $cluster->registerNodeDrainControl(new NodeDrainControl('a', $control, $drains, new NodeDrainState('a', [])));
                }
                $exercise();
            });
        } finally {
            $network->close();
        }
    }

    /**
     * Master A has just been elected by A and B in term 1, over masters that answer by hand, and D is linked to
     * both without a vote. B has not saved the record of A yet.
     *
     * @param Closure(ClusterCoordinator, FakeConsensusMesh): void $exercise Socket test in the leader's process context
     */
    private function withVoteLeader(Closure $exercise): void
    {
        $network = new ScriptedPeerNetwork();
        try {
            $network->addNode('a', router: Hilos::$sr);
            $server = $network->server('a');
            $network->within('a', static function () use ($server, $exercise): void {
                $mesh = new FakeConsensusMesh();
                $mesh->online = ['a', 'b', 'd'];
                $coordinator = PeerTestVoting::coordinator(new ClusterConsensusConfig('a', ['a', 'b'], 2, 1000, 1000, 100), $mesh,
                    new NullLeadershipObserver());
                Hilos::$cluster->registerLeadership($coordinator);
                Hilos::$cluster->registerVoterSetControl(new VoterSetControl('a', $coordinator, $mesh, static fn (): array => ['b', 'd']));
                Hilos::$cluster->registerLeaderCommands(new ClusterLeaderCommands(
                    Hilos::$cluster, 'a', $server, new NodePlacementModeControl('a', $server),
                ));
                $coordinator->tick(1000.0);
                $coordinator->tick(1002.0);
                PeerTestVoting::elect($coordinator, 1, 'b');
                $coordinator->tick(1003.0);
                self::assertTrue($coordinator->amLeader());
                self::assertSame('b', array_last($mesh->askedForRecord()));
                $exercise($coordinator, $mesh);
            });
        } finally {
            $network->close();
        }
    }

    /**
     * @param FakeConsensusMesh $mesh Masters that answer by hand
     * @param string $nodeId Master that has saved the record it was asked for last
     * @param list<string> $linked Masters it says it is linked to
     */
    private function confirmRecord(FakeConsensusMesh $mesh, string $nodeId, array $linked = []): void
    {
        $request = array_find_key(array_reverse($mesh->recordRequests, true), static fn (array $sent): bool => $sent[0] === $nodeId);
        self::assertNotNull($request, "{$nodeId} was asked");
        $record = $mesh->recordRequests[$request][1];
        $mesh->answerRecordRequest($request, new PeerRequestOutcome(DeliveryOutcome::Done,
            reply: new PeerVoterRecordStatusDTO(PeerTestVoting::fileId($nodeId), $record->term, $record->term, $record->number, $linked)));
    }

    /**
     * @param string $command Vote command on the wire
     * @param ?int $number Number of the voter set the change starts from
     * @param string $changeId Identifier of the change
     * @param string $nodeId Master whose vote the command is about
     * @return CommandRequestDTO Command about that vote
     */
    private function vote(string $command, ?int $number, string $changeId, string $nodeId = 'd'): CommandRequestDTO
    {
        return new CommandRequestDTO('vote', $command, ['nodeId' => $nodeId, 'voterSetNumber' => $number, 'changeId' => $changeId]);
    }

    /**
     * @param ?CommandServer $server Existing listening server shared by a retry
     * @return array{CommandClient, CommandServer, Socket} Actual client and held registry over a socket pair
     */
    private function client(?CommandServer $server = null): array
    {
        $pair = [];
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        foreach ($pair as $socket) {
            self::assertTrue(socket_set_nonblock($socket));
            $this->sockets[] = $socket;
        }
        $server ??= new CommandServer('127.0.0.1', 0);
        $client = new CommandClient($pair[0], $server);
        $this->clients[] = $client;
        $this->bind($client, $this->loop);
        return [$client, $server, $pair[1]];
    }

    /** @param CommandClient $client Client portion to drive
     * @param EventLoop $loop Owning native base
     */
    private function bind(CommandClient $client, EventLoop $loop): void
    {
        $client->attachEventLoop($loop, static function () use ($client): void {
            $client->read();
            $client->onTick();
            $client->write();
        });
    }

    /** @param CommandClient $client Held client whose production deadline is brought to now */
    private function makeDue(CommandClient $client): void
    {
        $deadline = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND - 1;
        new ReflectionProperty(CommandClient::class, 'heldSince')->setValue($client, $deadline - CommandChannelWindows::CHANNEL_HELD_SECONDS);
        new ReflectionProperty(CommandClient::class, 'heldDeadline')->setValue($client, $deadline);
        $this->timer($client)->armAt($deadline);
    }

    /** @param CommandClient $client Actual held client
     * @return ?float Original monotonic deadline
     */
    private function deadline(CommandClient $client): ?float
    {
        return new ReflectionProperty(CommandClient::class, 'heldDeadline')->getValue($client);
    }

    /** @param CommandClient $client Actual held client
     * @return ?EventLoopTimer Owner's native deadline handle
     */
    private function timer(CommandClient $client): ?EventLoopTimer
    {
        return new ReflectionProperty(CommandClient::class, 'heldTimer')->getValue($client);
    }

    /**
     * @param CommandServer $server Server holding the original socket
     * @param string $id Expected external correlation
     */
    private function replyToNextAttempt(CommandServer $server, string $id): void
    {
        $request = Hilos::$sr->getNextQueuedSignal();
        self::assertSame($id, $request->data->correlationId);
        $server->deliverAttempt($request->meta[SignalDTO::COMMAND_ATTEMPT_ID], CommandReplyDTO::ok($id));
    }

    /** Nonblocking portions only; none waits for a future deadline. */
    private function poll(): void
    {
        for ($pass = 0; $pass < 12; ++$pass) {
            $this->loop->tick();
        }
    }

    /** @param Socket $peer Sending end
     * @param CommandRequestDTO $request Input command
     */
    private function send(Socket $peer, CommandRequestDTO $request): void
    {
        $this->sendBytes($peer, $request->toJson() . "\n");
    }

    /** @param Socket $peer Sending end
     * @param string $bytes Input bytes
     */
    private function sendBytes(Socket $peer, string $bytes): void
    {
        self::assertSame(strlen($bytes), socket_write($peer, $bytes));
    }

    /** @param Socket $peer Reading end
     * @return list<CommandReplyDTO> Every available command reply
     */
    private function replies(Socket $peer): array
    {
        $bytes = '';
        while (($chunk = @socket_read($peer, 65_536)) !== false && $chunk !== '') {
            $bytes .= $chunk;
        }
        socket_clear_error($peer);
        return array_map(
            CommandReplyDTO::fromJson(...),
            array_values(array_filter(explode("\n", $bytes))),
        );
    }
}
