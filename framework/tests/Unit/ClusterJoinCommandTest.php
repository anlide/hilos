<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\API\AsyncCommandClient;
use Hilos\Constants\AppEnv;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\ExitCode;
use Hilos\Core\CLI\CliManager;
use Hilos\Core\CLI\Commands\ClusterJoinCommand;
use Hilos\Core\CLI\Commands\CommandChannelResult;
use Hilos\Core\CLI\Commands\CommandExecutionSite;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Exception\SocketConnectException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ClusterJoinCommandTest extends TestCase
{
    private const string NAME = 'cluster:join';
    private const string NODE_ID = 'Worker-1';
    private const string HOST = '127.0.0.1';
    private const string ADDRESS = self::HOST . ':8094';
    private const string UNKNOWN = 'Node Worker-1: admission outcome unknown';
    private const array UNMATCHED = ['The daemon reply did not match the cluster:join request', self::UNKNOWN];
    private const string READY = 'Node East (Worker-1): admitted start=S1 role=slave vote=no work=ready';
    private const array ACCEPTED = [
        'nodeId' => self::NODE_ID,
        'result' => 'admitted',
        'name' => 'East',
        'role' => 'slave',
        'acceptedStart' => 'S1',
        'hasVote' => false,
        'workReadiness' => 'ready',
    ];

    /** Checks registration and all three paths to the operator's help. */
    public function testDatabaseFreeDaemonCommandAppearsInHelp(): void
    {
        $cli = new CliManager(['cli.php']);
        self::assertSame(ClusterJoinCommand::class, $cli->commandClasses()[self::NAME]);
        self::assertSame(CommandExecutionSite::DAEMON, $cli->executions()[self::NAME]->site);
        self::assertFalse($cli->requiresDatabase(self::NAME));
        self::assertSame([], ClusterJoinCommand::OPTIONS);
        ob_start();
        try {
            self::assertSame(ExitCode::SUCCESS, $cli->run());
            self::assertMatchesRegularExpression('/Daemon Management:\n(?:  [^\n]+\n)*  cluster:join +Admit a prepared/', ob_get_contents());
        } finally {
            ob_end_clean();
        }

        $help = new ClusterJoinCommand()->getHelp();
        self::assertStringContainsString('Command: cluster:join <nodeId>', $help);
        self::assertStringContainsString('php cli.php cluster:join s1', $help);
        self::assertStringContainsString('nodeId and acceptedStart', $help);
        self::assertStringContainsString("target node's log", $help);
        self::assertStringContainsString('repeat the same command manually', $help);
        self::assertMatchesRegularExpression('/Exit codes:\n  0 .+\n  1 .+\n  2 .+\n  3 .+/', $help);
        $this->expectOutputString(str_repeat("\n" . $help . "\n", 3));
        self::assertSame(ExitCode::SUCCESS, new CliManager(['cli.php', 'help', self::NAME])->run());
        foreach (['--help', '-h'] as $flag) {
            self::assertSame(ExitCode::SUCCESS, new CliManager(['cli.php', self::NAME, $flag])->answerWithoutRunning());
        }
    }

    /** The manager answers before dispatch even when the positional target is present. */
    public function testUndeclaredOptionStopsAtTheCliGate(): void
    {
        $cli = $this->getMockBuilder(CliManager::class)
            ->setConstructorArgs([['cli.php', self::NAME, self::NODE_ID, '--node=other']])
            ->onlyMethods(['writeToStandardError'])
            ->getMock();
        $cli->expects(self::once())->method('writeToStandardError')
            ->with('Unknown option --node for cluster:join; see php cli.php help cluster:join');

        $this->expectOutputString('');
        self::assertSame(ExitCode::INVALID_ARGUMENT, $cli->answerWithoutRunning());
    }

    /** @param list<string> $args Positional arguments as entered */
    #[TestWith([[]])]
    #[TestWith([['']])]
    #[TestWith([[" \t "]])]
    #[TestWith([[self::NODE_ID, 'other']])]
    public function testInvalidTargetStopsBeforeSending(array $args): void
    {
        $command = $this->createPartialMock(ClusterJoinCommand::class, ['sendCommand', 'writeToStandardError']);
        $command->expects(self::never())->method('sendCommand');
        $command->expects(self::once())->method('writeToStandardError')->with('Usage: php cli.php cluster:join <nodeId>');

        $this->expectOutputString('');
        self::assertSame(ExitCode::INVALID_ARGUMENT, $command->execute([], $args));
    }

    /** @return iterable<string, array{string, string}> Invalid host and port settings */
    public static function invalidChannelSettings(): iterable
    {
        yield 'host includes port' => ['localhost:8094', '8094'];
        yield 'URL' => ['http://localhost', '8094'];
        yield 'unbracketed IPv6' => ['::1', '8094'];
        yield 'oversized label' => ['daemon.' . str_repeat('a', 64) . '.example', '8094'];
        yield 'zero port' => [self::HOST, '0'];
        yield 'negative port' => [self::HOST, '-1'];
        yield 'oversized port' => [self::HOST, '65536'];
        yield 'nonnumeric port' => [self::HOST, 'default'];
    }

    /**
     * @param string $host Configured daemon host
     * @param string $port Configured command port
     */
    #[DataProvider('invalidChannelSettings')]
    public function testInvalidChannelSettingsStopBeforeConnecting(string $host, string $port): void
    {
        $command = $this->createPartialMock(ClusterJoinCommand::class, ['createCommandClient', 'writeToStandardError']);
        $command->expects(self::never())->method('createCommandClient');
        $command->expects(self::once())->method('writeToStandardError')->with('Missing or invalid daemon command channel configuration');

        $this->expectOutputString('');
        self::assertSame(ExitCode::CONFIG_ERROR, $this->executeWithChannel($command, $host, $port));
    }

    /** @return iterable<string, array{string}> Supported address forms with the catalog port */
    public static function validHosts(): iterable
    {
        yield 'longest label' => ['daemon.' . str_repeat('a', 63) . '.example.'];
        yield 'local name' => ['daemon_internal'];
        yield 'international name' => ['узел.example'];
        yield 'IPv4' => [self::HOST];
        yield 'IPv6' => ['[::1]'];
        yield 'IPv6 with zone' => ['[fe80::1%eth0]'];
    }

    /** @param string $host A valid address at which the daemon is unavailable */
    #[DataProvider('validHosts')]
    public function testValidHostReachesTheChannelWithTheCatalogPort(string $host): void
    {
        $client = $this->createMock(AsyncCommandClient::class);
        $client->expects(self::once())->method('startRequest')->willThrowException(new SocketConnectException(0, 'Connection refused'));
        $command = $this->createPartialMock(ClusterJoinCommand::class, ['createCommandClient', 'writeToStandardError']);
        $command->expects(self::once())->method('createCommandClient')->with($host, 8094)->willReturn($client);
        $stderr = [];
        $command->method('writeToStandardError')->willReturnCallback(static function (string $text) use (&$stderr): void {
            $stderr[] = $text;
        });

        $this->expectOutputString('');
        self::assertSame(ExitCode::ERROR, $this->executeWithChannel($command, $host, ''));
        self::assertSame(["Cannot reach the daemon command channel at {$host}:8094", self::UNKNOWN], $stderr);
    }

    /** @return iterable<string, array{CommandReplyDTO, int, string, list<string>}> Decision, exit code and both output streams */
    public static function decisions(): iterable
    {
        yield 'new run' => [CommandReplyDTO::ok('cid', self::ACCEPTED), ExitCode::SUCCESS, self::READY . "\n", []];
        yield 'accepted voter' => [
            CommandReplyDTO::ok('cid', [
                ...self::ACCEPTED, 'name' => 'West', 'result' => 'already_admitted', 'role' => 'master', 'hasVote' => true,
            ]),
            ExitCode::SUCCESS, "Node West (Worker-1): already_admitted start=S1 role=master vote=yes work=ready\n", [],
        ];
        yield 'new start' => [
            CommandReplyDTO::ok('cid', [...self::ACCEPTED, 'result' => 'rejoined', 'acceptedStart' => 'S2']),
            ExitCode::SUCCESS, "Node East (Worker-1): rejoined start=S2 role=slave vote=no work=ready\n", [],
        ];
        foreach (['waiting_placement_mode', 'placement_blocked', 'no_declared_capacity'] as $work) {
            yield $work => [
                CommandReplyDTO::ok('cid', [...self::ACCEPTED, 'workReadiness' => $work]),
                ExitCode::ERROR, '', ["Node East (Worker-1): admitted start=S1 role=slave vote=no work={$work}"],
            ];
        }
        yield 'handshake in progress' => [
            CommandReplyDTO::ok('cid', ['nodeId' => self::NODE_ID, 'result' => 'pending']),
            ExitCode::ERROR, '', ['Node Worker-1: admission pending. Repeat the same command.'],
        ];
        foreach (['no_quorum', 'not_delivered', 'handshake_refused (configuration mismatch)'] as $reason) {
            yield $reason => [
                CommandReplyDTO::error('cid', "Node Worker-1: {$reason}"),
                ExitCode::ERROR, '', ["Refused: Node Worker-1: {$reason}"],
            ];
        }
    }

    /**
     * @param CommandReplyDTO $reply Leader decision
     * @param int $exitCode Expected command exit
     * @param string $stdout Entire success stream
     * @param list<string> $stderr Diagnostic lines in order
     */
    #[DataProvider('decisions')]
    public function testOnlyReadyAcceptanceSucceeds(CommandReplyDTO $reply, int $exitCode, string $stdout, array $stderr): void
    {
        $this->assertExchange(CommandChannelResult::replied($reply, self::ADDRESS), $exitCode, $stdout, $stderr);
    }

    /** @return iterable<string, array{CommandChannelResult, list<string>}> Unconfirmed outcomes and expected diagnostics */
    public static function unconfirmed(): iterable
    {
        yield 'timeout' => [
            CommandChannelResult::timedOut(self::ADDRESS), ['The daemon did not answer cluster:join within 15s', self::UNKNOWN],
        ];
        yield 'unreachable' => [
            CommandChannelResult::unreachable(self::ADDRESS), ['Cannot reach the daemon command channel at ' . self::ADDRESS, self::UNKNOWN],
        ];
        foreach ([
            'unknown' => ['nodeId' => self::NODE_ID, 'result' => 'unknown'],
            'different case' => [...self::ACCEPTED, 'nodeId' => 'worker-1'],
            'missing start' => array_diff_key(self::ACCEPTED, ['acceptedStart' => true]),
            'blank start' => [...self::ACCEPTED, 'acceptedStart' => ' '],
            'numeric start' => [...self::ACCEPTED, 'acceptedStart' => 1],
            'blank name' => [...self::ACCEPTED, 'name' => ' '],
            'missing name' => [...self::ACCEPTED, 'name' => null],
            'unknown role' => [...self::ACCEPTED, 'role' => 'worker'],
            'numeric role' => [...self::ACCEPTED, 'role' => 1],
            'numeric vote' => [...self::ACCEPTED, 'hasVote' => 0],
            'unknown readiness' => [...self::ACCEPTED, 'workReadiness' => 'open'],
            'missing readiness' => [...self::ACCEPTED, 'workReadiness' => null],
            'unexpected result' => [...self::ACCEPTED, 'result' => 'applied'],
            'message without error status' => ['message' => 'No quorum'],
            'extra refusal' => [...self::ACCEPTED, 'message' => 'No quorum'],
            'pending with a start' => ['nodeId' => self::NODE_ID, 'result' => 'pending', 'acceptedStart' => 'S1'],
            'pending for another node' => ['nodeId' => 'other', 'result' => 'pending'],
        ] as $case => $payload) {
            yield $case => [CommandChannelResult::replied(CommandReplyDTO::ok('cid', $payload), self::ADDRESS), [self::UNKNOWN]];
        }
        foreach ([
            'unknown status' => new CommandReplyDTO('cid', 'pending', self::ACCEPTED),
            'missing message' => new CommandReplyDTO('cid', CommandConstants::STATUS_ERROR),
            'empty message' => CommandReplyDTO::error('cid', ' '),
            'numeric message' => new CommandReplyDTO('cid', CommandConstants::STATUS_ERROR, ['message' => 1]),
            'contradictory refusal' => new CommandReplyDTO('cid', CommandConstants::STATUS_ERROR, [...self::ACCEPTED, 'message' => 'No quorum']),
        ] as $case => $reply) {
            yield $case => [CommandChannelResult::replied($reply, self::ADDRESS), [self::UNKNOWN]];
        }
    }

    /**
     * @param CommandChannelResult $channel Failed round-trip or incomplete decision
     * @param list<string> $stderr Expected diagnostic lines
     */
    #[DataProvider('unconfirmed')]
    public function testLostOrInconsistentResultStaysUnknown(CommandChannelResult $channel, array $stderr): void
    {
        $this->assertExchange($channel, ExitCode::ERROR, '', $stderr);
    }

    /**
     * @param bool $matches Whether the reply belongs to this request
     * @param bool $refused Whether the reply carries a refusal
     * @param int $port Valid port at a boundary of the TCP range
     * @param int $exitCode Expected command exit
     * @param string $stdout Entire success stream
     * @param list<string> $expectedStderr Diagnostic lines in order
     */
    #[TestWith([true, false, 1, ExitCode::SUCCESS, self::READY . "\n", []])]
    #[TestWith([true, true, 65535, ExitCode::ERROR, '', ['Refused: Node Worker-1: no_leader']])]
    #[TestWith([false, false, 65535, ExitCode::ERROR, '', self::UNMATCHED])]
    #[TestWith([false, true, 1, ExitCode::ERROR, '', self::UNMATCHED])]
    public function testChannelChecksCorrelationBeforeEitherStatus(
        bool $matches,
        bool $refused,
        int $port,
        int $exitCode,
        string $stdout,
        array $expectedStderr,
    ): void {
        $sent = null;
        $client = $this->createMock(AsyncCommandClient::class);
        $client->expects(self::once())->method('startRequest')->willReturnCallback(static function (CommandRequestDTO $request) use (&$sent): void {
            $sent = $request;
        });
        $client->method('hasResult')->willReturn(true);
        $client->expects(self::once())->method('consumeResult')->willReturnCallback(
            static function () use (&$sent, $matches, $refused): CommandReplyDTO {
                $id = $matches ? $sent->correlationId : 'previous-command';
                return $refused ? CommandReplyDTO::error($id, 'Node Worker-1: no_leader') : CommandReplyDTO::ok($id, self::ACCEPTED);
            },
        );
        $stderr = [];
        $command = $this->createPartialMock(ClusterJoinCommand::class, ['createCommandClient', 'writeToStandardError']);
        $command->expects(self::once())->method('createCommandClient')->with(self::HOST, $port)->willReturn($client);
        $command->method('writeToStandardError')->willReturnCallback(static function (string $text) use (&$stderr): void {
            $stderr[] = $text;
        });

        $this->expectOutputString($stdout);
        self::assertSame($exitCode, $this->executeWithChannel($command, self::HOST, (string)$port));
        self::assertSame(self::NAME, $sent->command);
        self::assertSame(['nodeId' => self::NODE_ID], $sent->payload);
        self::assertSame($expectedStderr, $stderr);
    }

    /**
     * @param CommandChannelResult $channel Result of the single request
     * @param int $exitCode Expected exit code
     * @param string $stdout Expected success output
     * @param list<string> $expectedStderr Expected diagnostics in order
     */
    private function assertExchange(CommandChannelResult $channel, int $exitCode, string $stdout, array $expectedStderr): void
    {
        $stderr = [];
        $command = $this->createPartialMock(ClusterJoinCommand::class, ['sendCommand', 'writeToStandardError']);
        $command->expects(self::once())->method('sendCommand')->with(self::NAME, ['nodeId' => self::NODE_ID], null)->willReturn($channel);
        $command->method('writeToStandardError')->willReturnCallback(static function (string $text) use (&$stderr): void {
            $stderr[] = $text;
        });

        $this->expectOutputString($stdout);
        self::assertSame($exitCode, $command->execute([], [self::NODE_ID]));
        self::assertSame($expectedStderr, $stderr);
    }

    /**
     * @param ClusterJoinCommand $command Command using the shared channel
     * @param string $host Daemon host as configured
     * @param string $port Command port as configured
     * @return int Exit code in a production environment
     */
    private function executeWithChannel(ClusterJoinCommand $command, string $host, string $port): int
    {
        $previousEnv = Hilos::$env;
        try {
            foreach ([
                EnvConstants::APP_ENV->name => AppEnv::PROD->value,
                EnvConstants::HILOS_DAEMON_HOST->name => $host,
                EnvConstants::COMMAND_PORT->name => $port,
            ] as $name => $value) {
                putenv("{$name}={$value}");
            }
            Hilos::$env = new EnvAccessor();

            return $command->execute([], [" \t" . self::NODE_ID . ' ']);
        } finally {
            Hilos::$env = $previousEnv;
        }
    }
}
