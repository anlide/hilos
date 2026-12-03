<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Cluster\ClusterCommandConstants;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\PeerSessionInspector;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\EnvConstants;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Socket\Client\CommandClient;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Server\CommandServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Socket;

/** Exercises the master's direct command reply with a substituted peer-session port. */
final class CommandClientLinkCutTest extends TestCase
{
    private ?EnvAccessor $previousEnv = null;

    private ?ClusterContext $previousCluster = null;

    private ClusterContext $cluster;

    private string|false $previousAppEnv = false;

    private string|false $previousClusterEnabled = false;

    private string|false $previousReadBufferSize = false;

    /** @var list<Socket> Sockets backing the command parser */
    private array $sockets = [];

    /** @return array<string, array{array<string, mixed>}> Requests that omit a usable nodeId */
    public static function invalidNodeIds(): array
    {
        return [
            'omitted' => [[]],
            'empty' => [[CommandConstants::FIELD_NODE_ID => '']],
            'number' => [[CommandConstants::FIELD_NODE_ID => 2]],
        ];
    }

    /** @return array<string, array{bool}> Ways the local node can lack a peer-session port */
    public static function unavailablePorts(): array
    {
        return [
            'no cluster context' => [false],
            'port not registered' => [true],
        ];
    }

    /** @param array<string, mixed> $payload Request without a usable nodeId */
    #[DataProvider('invalidNodeIds')]
    public function testMissingNodeIdIsRefusedBeforeCallingThePort(array $payload): void
    {
        $inspector = $this->createMock(PeerSessionInspector::class);
        $inspector->expects(self::never())->method('cutPeerLink');
        $this->cluster->registerPeerSessionInspector($inspector);

        $reply = $this->ask($payload);

        self::assertSame(CommandConstants::STATUS_ERROR, $reply->status);
        self::assertSame('Missing nodeId', $reply->payload[CommandConstants::FIELD_MESSAGE]);
    }

    /** @param bool $hasClusterContext Whether the daemon has a cluster context */
    #[DataProvider('unavailablePorts')]
    public function testMissingPeerSessionPortIsRefused(bool $hasClusterContext): void
    {
        Hilos::$cluster = $hasClusterContext ? $this->cluster : null;

        $reply = $this->ask([CommandConstants::FIELD_NODE_ID => 'm2']);

        self::assertSame(CommandConstants::STATUS_ERROR, $reply->status);
        self::assertSame(
            'This node is not in a cluster: there is no peer link to cut',
            $reply->payload[CommandConstants::FIELD_MESSAGE],
        );
    }

    /** The cluster can be disabled while the peer-session port is still registered. */
    public function testDisabledClusterIsRefusedBeforeCallingTheRegisteredPort(): void
    {
        $inspector = $this->createMock(PeerSessionInspector::class);
        $inspector->expects(self::never())->method('cutPeerLink');
        $this->cluster->registerPeerSessionInspector($inspector);
        putenv(EnvConstants::CLUSTER_ENABLED->name . '=false');

        $reply = $this->ask([CommandConstants::FIELD_NODE_ID => 'm2']);

        self::assertSame(CommandConstants::STATUS_ERROR, $reply->status);
        self::assertSame(
            'This node is not in a cluster: there is no peer link to cut',
            $reply->payload[CommandConstants::FIELD_MESSAGE],
        );
    }

    /** The port reports domain absence when the peer has no working link. */
    public function testNoWorkingLinkIsRefused(): void
    {
        $inspector = $this->createMock(PeerSessionInspector::class);
        $inspector->expects(self::once())->method('cutPeerLink')->with('m2')->willReturn(null);
        $this->cluster->registerPeerSessionInspector($inspector);

        $reply = $this->ask([CommandConstants::FIELD_NODE_ID => 'm2']);

        self::assertSame(CommandConstants::STATUS_ERROR, $reply->status);
        self::assertSame('No working link to m2', $reply->payload[CommandConstants::FIELD_MESSAGE]);
    }

    /** A framework exception from the port is returned to the caller. */
    public function testPortFailureIsReturnedAsAnError(): void
    {
        $inspector = $this->createMock(PeerSessionInspector::class);
        $inspector->expects(self::once())->method('cutPeerLink')->with('m2')->willThrowException(new HilosException('Peer port unavailable'));
        $this->cluster->registerPeerSessionInspector($inspector);

        $reply = $this->ask([CommandConstants::FIELD_NODE_ID => 'm2']);

        self::assertSame(CommandConstants::STATUS_ERROR, $reply->status);
        self::assertSame('Peer port unavailable', $reply->payload[CommandConstants::FIELD_MESSAGE]);
    }

    /** The master confirms the requested cut with the session id from the port. */
    public function testScheduledCutReturnsThePeerAndSession(): void
    {
        $inspector = $this->createMock(PeerSessionInspector::class);
        $inspector->expects(self::once())->method('cutPeerLink')->with('m2')->willReturn('0123456789abcdef');
        $this->cluster->registerPeerSessionInspector($inspector);

        $reply = $this->ask([CommandConstants::FIELD_NODE_ID => 'm2']);

        self::assertSame(CommandConstants::STATUS_OK, $reply->status);
        self::assertSame([
            CommandConstants::FIELD_NODE_ID => 'm2',
            ClusterCommandConstants::FIELD_SESSION_ID => '0123456789abcdef',
        ], $reply->payload);
    }

    /** Prepares an admitted command environment with cluster mode enabled and no port. */
    protected function setUp(): void
    {
        $this->previousEnv = Hilos::$env;
        $this->previousCluster = Hilos::$cluster;
        $this->previousAppEnv = getenv('APP_ENV');
        $this->previousClusterEnabled = getenv(EnvConstants::CLUSTER_ENABLED->name);
        $this->previousReadBufferSize = getenv('SOCKET_READ_BUFFER_SIZE');
        putenv('APP_ENV=test');
        putenv(EnvConstants::CLUSTER_ENABLED->name . '=true');
        putenv('SOCKET_READ_BUFFER_SIZE=65536');
        Hilos::$env = new EnvAccessor();
        $this->cluster = new ClusterContext();
        Hilos::$cluster = $this->cluster;
    }

    /** Releases the socket pair and restores the process environment. */
    protected function tearDown(): void
    {
        foreach ($this->sockets as $socket) {
            socket_close($socket);
        }

        Hilos::$cluster = $this->previousCluster;
        Hilos::$env = $this->previousEnv;
        $this->previousAppEnv === false ? putenv('APP_ENV') : putenv('APP_ENV=' . $this->previousAppEnv);
        $this->previousClusterEnabled === false
            ? putenv(EnvConstants::CLUSTER_ENABLED->name)
            : putenv(EnvConstants::CLUSTER_ENABLED->name . '=' . $this->previousClusterEnabled);
        $this->previousReadBufferSize === false
            ? putenv('SOCKET_READ_BUFFER_SIZE')
            : putenv('SOCKET_READ_BUFFER_SIZE=' . $this->previousReadBufferSize);
    }

    /**
     * @param array<string, mixed> $payload Request payload
     * @return CommandReplyDTO Correlated master reply
     */
    private function ask(array $payload): CommandReplyDTO
    {
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $this->sockets));
        $client = new LinkCutTestCommandClient($this->sockets[0], new CommandServer('127.0.0.1', 0));
        $request = new CommandRequestDTO('corr-link-cut', CliCommands::CLUSTER_TEST_LINK_CUT, $payload);

        $reply = $client->answer($request);

        self::assertSame($request->correlationId, $reply->correlationId);

        return $reply;
    }
}

/** Exposes the buffered command round-trip without running a daemon loop. */
final class LinkCutTestCommandClient extends CommandClient
{
    /**
     * @param CommandRequestDTO $request Request passed through the command parser
     * @return CommandReplyDTO Reply queued by the master
     */
    public function answer(CommandRequestDTO $request): CommandReplyDTO
    {
        $this->readBuffer .= $request->toJson() . "\n";
        $this->processReadBuffer();

        return CommandReplyDTO::fromJson($this->writeBuffer);
    }
}
