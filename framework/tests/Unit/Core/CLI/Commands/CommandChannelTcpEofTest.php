<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Core\CLI\Commands;

use Hilos\API\AsyncCommandClient;
use Hilos\Constants\AppEnv;
use Hilos\Constants\CommandChannelWindows;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\ExitCode;
use Hilos\Core\CLI\Commands\AnalyticsTestSessionlessRequestCommand;
use Hilos\Core\CLI\Commands\AnalyticsTestSettingChangesCommand;
use Hilos\Core\CLI\Commands\ClusterCordonCommand;
use Hilos\Core\CLI\Commands\ClusterJoinCommand;
use Hilos\Core\CLI\Commands\ClusterUncordonCommand;
use Hilos\Core\CLI\Commands\ClusterVoteGrantCommand;
use Hilos\Core\CLI\Commands\CommandChannelFailure;
use Hilos\Core\CLI\Commands\CommandChannelResult;
use Hilos\Database\Settings\SettingsCatalogConstants;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Exception\SocketReadException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

final class CommandChannelTcpEofTest extends TestCase
{
    private const string HOST = '127.0.0.1';
    private const string NODE_ID = 's1';
    private const string UNKNOWN = 'Node s1: placement outcome unknown';
    private const array CORDON_REPLY = [
        'nodeId' => self::NODE_ID,
        'result' => 'applied',
        'mode' => 'blocked',
        'revision' => 7,
        'confirmed' => true,
    ];
    private const array UNCORDON_REPLY = [
        'nodeId' => self::NODE_ID,
        'result' => 'applied',
        'mode' => 'open',
        'revision' => 8,
        'confirmed' => true,
        'drain' => 'none',
        'workReadiness' => 'ready',
        'browserEntrance' => 'open',
    ];
    private const array JOIN_REPLY = [
        'nodeId' => self::NODE_ID,
        'result' => 'admitted',
        'name' => 'East',
        'role' => 'slave',
        'acceptedStart' => 'S1',
        'hasVote' => false,
        'workReadiness' => 'ready',
    ];
    private const array VOTE_STATUS_REPLY = [
        'nodeId' => self::NODE_ID,
        'result' => 'unknown',
        'voterSet' => null,
        'quorumSize' => null,
    ];

    /** @return iterable<string, array> Command inputs, peer endings and expected channel observations */
    public static function exchanges(): iterable
    {
        $cordon = [CordonOverTcp::class, [self::NODE_ID], self::CORDON_REPLY];
        $uncordon = [UncordonOverTcp::class, [self::NODE_ID], self::UNCORDON_REPLY];
        $join = [JoinOverTcp::class, [self::NODE_ID], self::JOIN_REPLY];
        $vote = [VoteGrantOverTcp::class, [self::NODE_ID], self::VOTE_STATUS_REPLY];
        $unread = ['Node s1: the voter set could not be read, no vote was requested'];
        $sessionless = [SessionlessRequestOverTcp::class, [str_repeat('a', 32), str_repeat('b', 64)], ['result' => 'match']];
        $settings = [SettingChangesOverTcp::class, [SettingsCatalogConstants::STUB_KEY_EXAMPLE_STRING], ['count' => 2]];

        foreach ([CommandTcpReply::EmptyEof, CommandTcpReply::PartialEof] as $ending) {
            yield "cordon {$ending->name}" => [...$cordon, $ending, CommandChannelFailure::UNREACHABLE, '', [self::UNKNOWN]];
            yield "uncordon {$ending->name}" => [...$uncordon, $ending, CommandChannelFailure::UNREACHABLE, '', [self::UNKNOWN]];
            yield "join {$ending->name}" => [...$join, $ending, CommandChannelFailure::UNREACHABLE, '', ['Node s1: admission outcome unknown']];
            yield "vote grant {$ending->name}" => [
                ...$vote, $ending, CommandChannelFailure::UNREACHABLE, '', $unread, 'firstRequest' => 'cluster:vote:status',
            ];
            yield "sessionless request {$ending->name}" => [...$sessionless, $ending, null, '', [], 'waitsForReply' => true];
            yield "setting changes {$ending->name}" => [...$settings, $ending, null, '', [], 'waitsForReply' => true];
        }

        yield 'cordon silent' => [...$cordon, CommandTcpReply::Silent, null, '', [], 'waitsForReply' => true];
        yield 'cordon complete' => [...$cordon, CommandTcpReply::Complete, null, "Node s1: placement blocked (revision 7)\n", []];
        yield 'uncordon complete' => [
            ...$uncordon, CommandTcpReply::Complete, null, "Node s1: placement open (revision 8) drain=none work=ready browsers=open\n", [],
        ];
        yield 'join silent' => [...$join, CommandTcpReply::Silent, null, '', [], 'waitsForReply' => true];
        yield 'join just before deadline' => [
            ...$join, CommandTcpReply::Complete, null, "Node East (s1): admitted start=S1 role=slave vote=no work=ready\n", [],
            'elapsedAtRead' => 14.999,
        ];
        $timeout = [CommandChannelFailure::TIMEOUT, '', [
            'The daemon did not answer cluster:join within 15s', 'Node s1: admission outcome unknown',
        ]];
        yield 'join silent at deadline' => [...$join, CommandTcpReply::Silent, ...$timeout, 'elapsedAtRead' => 15.0];
        yield 'join at deadline' => [...$join, CommandTcpReply::Complete, ...$timeout, 'elapsedAtRead' => 15.0];
        yield 'join after deadline' => [...$join, CommandTcpReply::Complete, ...$timeout, 'elapsedAtRead' => 15.001];
        yield 'vote grant at deadline' => [
            ...$vote, CommandTcpReply::Complete, CommandChannelFailure::TIMEOUT, '',
            ['The daemon did not answer cluster:vote:status within 15s', ...$unread],
            'elapsedAtRead' => 15.0, 'firstRequest' => 'cluster:vote:status',
        ];
        yield 'sessionless request complete' => [...$sessionless, CommandTcpReply::Complete, null, "{\"result\":\"match\"}\n", []];
        yield 'setting changes complete' => [...$settings, CommandTcpReply::Complete, null, "{\"count\":2}\n", []];
    }

    /**
     * @param class-string $commandClass CLI command with the controlled TCP client
     * @param list<string> $args Positional arguments
     * @param array<string, mixed> $replyPayload Peer reply fields
     * @param CommandTcpReply $ending Peer behavior after the request
     * @param ?CommandChannelFailure $failure Expected channel failure
     * @param string $stdout Expected output
     * @param list<string> $stderr Expected extra diagnostics
     * @param bool $waitsForReply Whether the reader should still be waiting
     * @param float $elapsedAtRead Seconds spent waiting at the complete or silent receive step
     * @param ?string $firstRequest Wire name of the command's first request, null for its own name
     */
    #[DataProvider('exchanges')]
    public function testReadsTheReplyThroughTheCommandChannel(
        string $commandClass,
        array $args,
        array $replyPayload,
        CommandTcpReply $ending,
        ?CommandChannelFailure $failure,
        string $stdout,
        array $stderr,
        bool $waitsForReply = false,
        float $elapsedAtRead = 0.0,
        ?string $firstRequest = null,
    ): void {
        $listener = stream_socket_server('tcp://' . self::HOST . ':0', $errno, $error);
        self::assertIsResource($listener, $error);
        $env = Hilos::$env;
        $client = null;

        try {
            $address = stream_socket_get_name($listener, false);
            self::assertIsString($address);
            $port = (int)substr($address, strrpos($address, ':') + 1);
            $client = new CommandTcpTestClient(self::HOST, $port, $listener, $ending, $replyPayload, $waitsForReply, $elapsedAtRead);
            $command = new $commandClass($client);

            foreach ([
                EnvConstants::APP_ENV->name => AppEnv::TEST->value,
                EnvConstants::HILOS_DAEMON_HOST->name => self::HOST,
                EnvConstants::COMMAND_PORT->name => (string)$port,
            ] as $name => $value) {
                putenv("{$name}={$value}");
            }
            Hilos::$env = new EnvAccessor();

            $this->expectOutputString($stdout);
            $exitCode = $command->execute([], $args);

            self::assertFalse($client->tickLimitReached, 'The fixture exhausted its ticks before the exchange settled');
            self::assertSame(1, $client->requestsStarted);
            self::assertNotNull($client->receivedRequest);
            self::assertSame($firstRequest ?? $command->getName(), $client->receivedRequest->command);
            self::assertSame($ending !== CommandTcpReply::Silent, $client->writeClosed);
            self::assertSame($failure === CommandChannelFailure::UNREACHABLE, $client->readFailed);

            if ($waitsForReply) {
                self::assertTrue($client->isBusy(), 'The real client should still be receiving');
                self::assertFalse($client->hasResult());
                self::assertTrue($client->waitingCheckpointReached, 'The client must tick after the peer ending is visible');
                self::assertSame(15.0, CommandChannelWindows::CALLER_WAIT_SECONDS);

                return;
            }

            self::assertSame($failure, $command->result->failure);
            self::assertSame($failure === null ? ExitCode::SUCCESS : ExitCode::ERROR, $exitCode);
            if ($failure === CommandChannelFailure::TIMEOUT && $ending === CommandTcpReply::Complete) {
                self::assertEquals(CommandReplyDTO::ok($client->receivedRequest->correlationId, $replyPayload), $client->consumeResult());
            }
            self::assertSame($ending === CommandTcpReply::Silent, $client->isInFlight());

            if ($failure === CommandChannelFailure::UNREACHABLE) {
                array_unshift($stderr, "Cannot reach the daemon command channel at {$address}");
            }
            self::assertSame($stderr, $command->stderr);
            self::assertSame($failure === null ? $client->reply?->toArray() : null, $command->result->reply?->toArray());
        } finally {
            Hilos::$env = $env;
            $client?->reset();
            $client?->closePeer();
            fclose($listener);
        }
    }
}

/** Runs the CLI round-trip with the fixture's tick limit and captures its diagnostics. */
trait CommandTcpTestExecution
{
    public CommandChannelResult $result;
    public array $stderr = [];

    public function __construct(private readonly CommandTcpTestClient $client)
    {
    }

    /**
     * Captures the CLI result while the fixture controls when polling stops.
     *
     * @param string $command Daemon command name
     * @param array $payload Daemon command arguments
     * @param ?float $waitSeconds Original caller budget
     * @return CommandChannelResult Outcome produced by the CLI channel
     */
    protected function sendCommand(string $command, array $payload, ?float $waitSeconds = null): CommandChannelResult
    {
        return $this->result = parent::sendCommand($command, $payload, $waitSeconds);
    }

    /** @return float Command wait clock advanced by the receive step */
    protected function commandChannelSeconds(): float
    {
        return 100.0 + $this->client->elapsedSeconds;
    }

    protected function createCommandClient(string $host, int $port): AsyncCommandClient
    {
        return $this->client;
    }

    protected function writeToStandardError(string $text): void
    {
        $this->stderr[] = $text;
    }
}

final class CordonOverTcp extends ClusterCordonCommand
{
    use CommandTcpTestExecution;
}

final class UncordonOverTcp extends ClusterUncordonCommand
{
    use CommandTcpTestExecution;
}

final class JoinOverTcp extends ClusterJoinCommand
{
    use CommandTcpTestExecution;
}

final class VoteGrantOverTcp extends ClusterVoteGrantCommand
{
    use CommandTcpTestExecution;
}

final class SessionlessRequestOverTcp extends AnalyticsTestSessionlessRequestCommand
{
    use CommandTcpTestExecution;
}

final class SettingChangesOverTcp extends AnalyticsTestSettingChangesCommand
{
    use CommandTcpTestExecution;
}

enum CommandTcpReply
{
    case EmptyEof;
    case PartialEof;
    case Complete;
    case Silent;
}

/** Advances the real client and its loopback peer in one process. */
final class CommandTcpTestClient extends AsyncCommandClient
{
    private const int TICK_LIMIT = 32;

    public int $requestsStarted = 0;
    public ?CommandRequestDTO $receivedRequest = null;
    public ?CommandReplyDTO $reply = null;
    public bool $writeClosed = false;
    public bool $readFailed = false;
    public bool $tickLimitReached = false;
    public bool $waitingCheckpointReached = false;
    public float $elapsedSeconds = 0.0;

    /** @var ?resource Accepted peer connection */
    private $peer = null;
    private string $requestBuffer = '';
    private int $ticks = 0;

    /**
     * @param string $host Loopback host
     * @param int $port Ephemeral port assigned to the listener
     * @param resource $listener Loopback TCP listener
     * @param CommandTcpReply $ending Peer behavior after reading the request
     * @param array $replyPayload Payload for partial and complete reply lines
     * @param bool $waitsForReply Whether to stop at the waiting checkpoint
     * @param float $elapsedAtRead Elapsed seconds at a complete or silent read
     */
    public function __construct(
        string $host,
        int $port,
        private $listener,
        private readonly CommandTcpReply $ending,
        private readonly array $replyPayload,
        private readonly bool $waitsForReply,
        private readonly float $elapsedAtRead,
    ) {
        parent::__construct($host, $port);
    }

    public function startRequest(CommandRequestDTO $request): void
    {
        $this->requestsStarted++;
        parent::startRequest($request);
    }

    /** Advances the real client and stops a waiting probe after a receive step. */
    public function tick(): void
    {
        if (++$this->ticks > self::TICK_LIMIT) {
            $this->tickLimitReached = true;
            throw new RuntimeException('Command TCP fixture tick limit reached');
        }

        $atWaitingCheckpoint = $this->waitsForReply && $this->receivedRequest !== null && $this->peerEndingIsVisible();
        try {
            parent::tick();
        } catch (SocketReadException $failure) {
            $this->readFailed = true;
            throw $failure;
        }

        if ($this->hasResult() || ($this->ending === CommandTcpReply::Silent && $this->receivedRequest !== null)) {
            $this->elapsedSeconds = $this->elapsedAtRead;
        }
        if ($atWaitingCheckpoint) {
            // The CLI catches this stop signal. The test checks the client state after the real tick.
            $this->waitingCheckpointReached = true;
            throw new RuntimeException('Command TCP waiting checkpoint reached');
        }
        if ($this->receivedRequest === null) {
            $this->advancePeer();
        }
    }

    public function closePeer(): void
    {
        if ($this->peer !== null) {
            fclose($this->peer);
            $this->peer = null;
        }
    }

    private function peerEndingIsVisible(): bool
    {
        if ($this->ending === CommandTcpReply::Silent) {
            return true;
        }

        // Observe delivered EOF without consuming reply bytes or adding an accessor to the client.
        $socket = (new ReflectionProperty(AsyncCommandClient::class, 'socket'))->getValue($this);

        return $this->writeClosed && is_resource($socket) && feof($socket);
    }

    private function advancePeer(): void
    {
        if ($this->peer === null) {
            $read = [$this->listener];
            $write = [];
            $except = [];
            if (stream_select($read, $write, $except, 0, 0) !== 1) {
                return;
            }
            $peer = stream_socket_accept($this->listener, 0);
            if ($peer === false) {
                return;
            }
            $this->peer = $peer;
            stream_set_blocking($this->peer, false);
        }

        $chunk = fgets($this->peer);
        if ($chunk === false) {
            return;
        }
        $this->requestBuffer .= $chunk;
        if (!str_ends_with($this->requestBuffer, "\n")) {
            return;
        }

        $this->receivedRequest = CommandRequestDTO::fromJson($this->requestBuffer);
        if ($this->ending === CommandTcpReply::Silent) {
            return;
        }

        $this->reply = CommandReplyDTO::ok($this->receivedRequest->correlationId, $this->replyPayload);
        $bytes = match ($this->ending) {
            CommandTcpReply::EmptyEof => '',
            CommandTcpReply::PartialEof => substr($this->reply->toJson(), 0, -1),
            CommandTcpReply::Complete => $this->reply->toJson() . "\n",
        };
        if ($bytes !== '' && fwrite($this->peer, $bytes) !== strlen($bytes)) {
            return;
        }
        $this->writeClosed = stream_socket_shutdown($this->peer, STREAM_SHUT_WR);
    }
}
