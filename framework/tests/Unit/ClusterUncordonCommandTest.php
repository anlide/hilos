<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\API\AsyncCommandClient;
use Hilos\Constants\AppEnv;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\ExitCode;
use Hilos\Core\CLI\CliManager;
use Hilos\Core\CLI\Commands\ClusterUncordonCommand;
use Hilos\Core\CLI\Commands\CommandChannelResult;
use Hilos\Core\CLI\Commands\CommandExecutionSite;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Exception\SocketReadException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ClusterUncordonCommandTest extends TestCase
{
    private const string NAME = 'cluster:uncordon';
    private const string NODE_ID = 'Worker-1';
    private const string CANCEL_DRAIN = '--cancel-drain';
    private const string HOST = '127.0.0.1';
    private const string PORT = '8094';
    private const string ADDRESS = self::HOST . ':' . self::PORT;
    private const string UNKNOWN = 'Node Worker-1: placement outcome unknown';
    private const string OPEN = 'Node Worker-1: placement open (revision 8) drain=none work=ready browsers=open';
    private const array APPLIED = [
        'nodeId' => self::NODE_ID,
        'result' => 'applied',
        'mode' => 'open',
        'revision' => 8,
        'confirmed' => true,
        'drain' => 'none',
        'workReadiness' => 'ready',
        'browserEntrance' => 'open',
    ];

    public function testDatabaseFreeDaemonCommandAppearsInHelp(): void
    {
        $cli = new CliManager(['cli.php']);
        self::assertSame(ClusterUncordonCommand::class, $cli->commandClasses()[self::NAME]);
        self::assertSame(CommandExecutionSite::DAEMON, $cli->executions()[self::NAME]->site);
        self::assertFalse($cli->requiresDatabase(self::NAME));

        ob_start();
        try {
            self::assertSame(ExitCode::SUCCESS, $cli->run());
            self::assertMatchesRegularExpression(
                '/Daemon Management:\n(?:  [^\n]+\n)*  cluster:uncordon +Lift the placement block/',
                ob_get_contents(),
            );
        } finally {
            ob_end_clean();
        }

        $help = new ClusterUncordonCommand()->getHelp();
        self::assertStringContainsString('Command: cluster:uncordon <nodeId> [--cancel-drain]', $help);
        self::assertStringContainsString('Node s1: placement open (revision 8) drain=none work=ready browsers=open', $help);
        self::assertMatchesRegularExpression('/Exit codes:\n  0 .+\n  1 .+\n  2 .+\n  3 .+/', $help);
        $this->expectOutputString(str_repeat("\n" . $help . "\n", 4));
        self::assertSame(ExitCode::SUCCESS, new CliManager(['cli.php', 'help', self::NAME])->run());
        foreach (['--help', '-h'] as $option) {
            self::assertSame(ExitCode::SUCCESS, new CliManager(['cli.php', self::NAME, $option])->answerWithoutRunning());
        }
        self::assertSame(
            ExitCode::SUCCESS,
            new CliManager(['cli.php', self::NAME, self::CANCEL_DRAIN . '=', '--help'])->answerWithoutRunning(),
        );
    }

    /** @return iterable<string, array{list<string>, string}> Arguments and their diagnostic */
    public static function invalidArguments(): iterable
    {
        $usage = 'Usage: php cli.php cluster:uncordon <nodeId> [--cancel-drain]';
        $bareFlagRequired = 'Use --cancel-drain without a value';
        yield 'missing id' => [[], $usage];
        yield 'empty id' => [[''], $usage];
        yield 'blank id' => [[" \t "], $usage];
        yield 'extra id' => [[self::NODE_ID, 'other'], $usage];
        yield 'undeclared option' => [
            [self::NODE_ID, '--node=other'], 'Unknown option --node for cluster:uncordon; see php cli.php help cluster:uncordon',
        ];
        $emptyOption = self::CANCEL_DRAIN . '=';
        $valuedOption = self::CANCEL_DRAIN . '=false';
        yield 'option with empty value' => [[self::NODE_ID, $emptyOption], $bareFlagRequired];
        yield 'option with a value' => [[self::NODE_ID, $valuedOption], $bareFlagRequired];
        yield 'value before bare flag' => [[self::NODE_ID, $valuedOption, self::CANCEL_DRAIN], $bareFlagRequired];
        yield 'value after bare flag' => [[self::NODE_ID, self::CANCEL_DRAIN, $valuedOption], $bareFlagRequired];
        yield 'empty value before bare flag' => [[self::NODE_ID, $emptyOption, self::CANCEL_DRAIN], $bareFlagRequired];
        yield 'empty value after bare flag' => [[self::NODE_ID, self::CANCEL_DRAIN, $emptyOption], $bareFlagRequired];
    }

    /**
     * @param list<string> $args Arguments and options as entered
     * @param string $diagnostic Expected refusal before sending
     */
    #[DataProvider('invalidArguments')]
    public function testInvalidArgumentsAndOptionsStopBeforeSending(array $args, string $diagnostic): void
    {
        $stderr = [];
        $command = $this->createPartialMock(ClusterUncordonCommand::class, ['sendCommand', 'writeToStandardError']);
        $command->expects(self::never())->method('sendCommand');
        $command->method('writeToStandardError')->willReturnCallback(static function (string $text) use (&$stderr): void {
            $stderr[] = $text;
        });
        $cli = $this->cliWithCommand(['cli.php', self::NAME, ...$args], $command, $stderr);

        $this->expectOutputString('');
        self::assertSame(ExitCode::INVALID_ARGUMENT, $cli->answerWithoutRunning() ?? $cli->run());
        self::assertSame([$diagnostic], $stderr);
    }

    /**
     * @param string $host Configured command host
     * @param string $port Configured command port
     */
    #[TestWith(['http://127.0.0.1', self::PORT])]
    #[TestWith(['::1', self::PORT])]
    #[TestWith([self::HOST, '0'])]
    #[TestWith([self::HOST, '65536'])]
    #[TestWith([self::HOST, 'default'])]
    public function testInvalidChannelSettingsStopBeforeConnecting(string $host, string $port): void
    {
        $command = $this->createPartialMock(ClusterUncordonCommand::class, ['createCommandClient', 'writeToStandardError']);
        $command->expects(self::never())->method('createCommandClient');
        $command->expects(self::once())->method('writeToStandardError')->with('Missing or invalid daemon command channel configuration');

        $this->expectOutputString('');
        self::assertSame(ExitCode::CONFIG_ERROR, $this->withChannelEnvironment($host, $port, static fn () => $command->execute([], [self::NODE_ID])));
    }

    /** @return iterable<string, array{list<string>, ?bool, list<string>}> Options, correlation match or EOF, and diagnostics */
    public static function exchanges(): iterable
    {
        yield 'without consent' => [[], true, []];
        yield 'with consent' => [[self::CANCEL_DRAIN], true, []];
        yield 'repeated bare flag' => [[self::CANCEL_DRAIN, self::CANCEL_DRAIN], true, []];
        yield 'reply from a previous request' => [[], false, ['The daemon reply did not match the cluster:uncordon request', self::UNKNOWN]];
        yield 'disconnected before replying' => [
            [self::CANCEL_DRAIN], null, ['Cannot reach the daemon command channel at ' . self::ADDRESS, self::UNKNOWN],
        ];
    }

    /**
     * @param list<string> $options Consent flags as entered
     * @param ?bool $matches Whether the reply matches the request, or null to simulate EOF
     * @param list<string> $expectedStderr Diagnostics in order
     */
    #[DataProvider('exchanges')]
    public function testOneRequestUsesTheTrimmedIdAndExplicitConsent(array $options, ?bool $matches, array $expectedStderr): void
    {
        $sent = null;
        $client = $this->createMock(AsyncCommandClient::class);
        $client->expects(self::once())->method('startRequest')->willReturnCallback(static function (CommandRequestDTO $request) use (&$sent): void {
            $sent = $request;
        });
        $client->expects(self::once())->method('failOnReplyEof');
        $client->method('hasResult')->willReturn($matches !== null);
        if ($matches === null) {
            $client->expects(self::once())->method('tick')->willThrowException(new SocketReadException(0, 'Daemon closed the connection'));
            $client->expects(self::never())->method('consumeResult');
        } else {
            $client->expects(self::once())->method('consumeResult')->willReturnCallback(
                static function () use (&$sent, $matches): CommandReplyDTO {
                    return CommandReplyDTO::ok($matches ? $sent->correlationId : 'previous-command', self::APPLIED);
                },
            );
        }

        $stderr = [];
        $command = $this->createPartialMock(ClusterUncordonCommand::class, ['createCommandClient', 'writeToStandardError']);
        $command->expects(self::once())->method('createCommandClient')->with(self::HOST, (int)self::PORT)->willReturn($client);
        $command->method('writeToStandardError')->willReturnCallback(static function (string $text) use (&$stderr): void {
            $stderr[] = $text;
        });
        $argv = ['cli.php', self::NAME, " \t" . self::NODE_ID . ' ', ...$options];
        $cli = $this->cliWithCommand($argv, $command, $stderr);

        self::assertNull($cli->answerWithoutRunning());
        if ($matches) {
            $this->expectOutputString(self::OPEN . "\n");
        } else {
            $this->expectOutputString('');
        }
        self::assertSame($matches ? ExitCode::SUCCESS : ExitCode::ERROR, $this->withChannelEnvironment(self::HOST, self::PORT, $cli->run(...)));
        self::assertSame(self::NAME, $sent->command);
        self::assertSame(['nodeId' => self::NODE_ID, 'cancelDrain' => $options !== []], $sent->payload);
        self::assertSame($expectedStderr, $stderr);
    }

    /** @return iterable<string, array{bool, array<string, mixed>, int, string}> Consent, changed fields, code and result line */
    public static function appliedReplies(): iterable
    {
        yield 'no drain' => [false, [], ExitCode::SUCCESS, self::OPEN];
        yield 'completed drain' => [false, ['drain' => 'complete'], ExitCode::SUCCESS,
            'Node Worker-1: placement open (revision 8) drain=complete work=ready browsers=open'];
        yield 'in progress drain canceled' => [true, ['drain' => 'in_progress'], ExitCode::SUCCESS,
            'Node Worker-1: placement open (revision 8) drain=canceled work=ready browsers=open'];
        yield 'partial drain canceled' => [true, ['drain' => 'partial'], ExitCode::SUCCESS,
            'Node Worker-1: placement open (revision 8) drain=canceled work=ready browsers=open'];
        yield 'unread drain with consent' => [true, ['drain' => null], ExitCode::SUCCESS,
            'Node Worker-1: placement open (revision 8) drain=unknown work=ready browsers=open'];
        yield 'already open with no capacity or browser port' => [
            false, ['revision' => 0, 'workReadiness' => 'no_declared_capacity', 'browserEntrance' => null], ExitCode::SUCCESS,
            'Node Worker-1: placement open (revision 0) drain=none work=no_declared_capacity browsers=none',
        ];
        foreach (['closed', 'starting', 'leaving'] as $entrance) {
            yield "entrance {$entrance}" => [false, ['browserEntrance' => $entrance], ExitCode::ERROR,
                "Node Worker-1: placement open (revision 8) drain=none work=ready browsers={$entrance}"];
        }
        yield 'applied without confirmation' => [
            false, ['confirmed' => false, 'mode' => 'blocked', 'workReadiness' => 'waiting_placement_mode', 'browserEntrance' => null],
            ExitCode::ERROR, 'Node Worker-1: placement block lifted, placement mode unconfirmed',
        ];
    }

    /**
     * @param bool $cancelDrain Whether the command was authorized to cancel a drain
     * @param array<string, mixed> $changes Fields to replace in an applied reply
     * @param int $exitCode Expected command exit code
     * @param string $line Expected result line
     */
    #[DataProvider('appliedReplies')]
    public function testAppliedReplyReportsPlacementDrainAndBrowserReadiness(bool $cancelDrain, array $changes, int $exitCode, string $line): void
    {
        $reply = CommandReplyDTO::ok('cid', [...self::APPLIED, ...$changes]);
        $response = CommandChannelResult::replied($reply, self::ADDRESS);
        if ($exitCode === ExitCode::SUCCESS) {
            $this->assertExchange($cancelDrain, $response, $exitCode, $line . "\n", []);
        } else {
            $this->assertExchange($cancelDrain, $response, $exitCode, '', [$line]);
        }
    }

    /** @param string $message Daemon's reason and any recovery instruction */
    #[TestWith(['Node Worker-1: no_quorum'])]
    #[TestWith([
        'Node Worker-1: drain_active (drain in_progress, placement blocked, revision 7).'
        . ' To cancel the drain and reopen the node, repeat with --cancel-drain',
    ])]
    #[TestWith([
        'Node Worker-1: drain_unconfirmed (placement blocked, revision 7).'
        . ' To cancel the drain and reopen the node, repeat with --cancel-drain',
    ])]
    public function testRefusalPreservesTheDaemonMessage(string $message): void
    {
        $reply = CommandReplyDTO::error('cid', $message);
        $this->assertExchange(false, CommandChannelResult::replied($reply, self::ADDRESS), ExitCode::ERROR, '', ["Refused: {$message}"]);
    }

    /** @return iterable<string, array{CommandChannelResult, list<string>}> Nonterminal or inconsistent replies and diagnostics */
    public static function unknownReplies(): iterable
    {
        yield 'timeout' => [CommandChannelResult::timedOut(self::ADDRESS), ['The daemon did not answer cluster:uncordon within 15s', self::UNKNOWN]];
        $incomplete = self::APPLIED;
        unset($incomplete['browserEntrance']);
        yield 'missing browser entrance field' => [
            CommandChannelResult::replied(CommandReplyDTO::ok('cid', $incomplete), self::ADDRESS), [self::UNKNOWN],
        ];
        foreach ([
            'unknown result' => ['result' => 'unknown', 'browserEntrance' => null],
            'not applied' => ['result' => 'refused'],
            'other node' => ['nodeId' => 'Worker-2'],
            'other case' => ['nodeId' => 'worker-1'],
            'other mode' => ['mode' => 'blocked'],
            'negative revision' => ['revision' => -1],
            'missing revision value' => ['revision' => null],
            'string revision' => ['revision' => '8'],
            'nonboolean confirmation' => ['confirmed' => 1],
            'unexpected field' => ['message' => 'No quorum'],
            'unfinished drain without consent' => ['drain' => 'in_progress'],
            'unread drain without consent' => ['drain' => null],
            'unknown drain status' => ['drain' => 'pending'],
            'work contradicts open mode' => ['workReadiness' => 'placement_blocked'],
            'missing work status' => ['workReadiness' => null],
            'unknown entrance' => ['browserEntrance' => 'offline'],
            'invalid entrance type' => ['browserEntrance' => 0],
        ] as $case => $changes) {
            $reply = CommandReplyDTO::ok('cid', [...self::APPLIED, ...$changes]);
            yield $case => [CommandChannelResult::replied($reply, self::ADDRESS), [self::UNKNOWN]];
        }
        foreach ([[], ['message' => 1], ['message' => ' '], [...self::APPLIED, 'message' => 'No quorum']] as $payload) {
            $reply = new CommandReplyDTO('cid', CommandConstants::STATUS_ERROR, $payload);
            yield [CommandChannelResult::replied($reply, self::ADDRESS), [self::UNKNOWN]];
        }
    }

    /**
     * @param CommandChannelResult $response Response to deliver once
     * @param list<string> $stderr Expected diagnostic lines
     */
    #[DataProvider('unknownReplies')]
    public function testUncertainOrContradictoryReplyIsReportedAsUnknown(CommandChannelResult $response, array $stderr): void
    {
        $this->assertExchange(false, $response, ExitCode::ERROR, '', $stderr);
    }

    /**
     * @param bool $cancelDrain Whether the operator supplied the flag
     * @param CommandChannelResult $response Response to deliver once
     * @param int $exitCode Expected exit code
     * @param string $stdout Expected stdout
     * @param list<string> $expectedStderr Expected diagnostics in order
     */
    private function assertExchange(bool $cancelDrain, CommandChannelResult $response, int $exitCode, string $stdout, array $expectedStderr): void
    {
        $stderr = [];
        $command = $this->createPartialMock(ClusterUncordonCommand::class, ['sendCommand', 'writeToStandardError']);
        $command->expects(self::once())->method('sendCommand')
            ->with(self::NAME, ['nodeId' => self::NODE_ID, 'cancelDrain' => $cancelDrain], null)->willReturn($response);
        $command->method('writeToStandardError')->willReturnCallback(static function (string $text) use (&$stderr): void {
            $stderr[] = $text;
        });

        $this->expectOutputString($stdout);
        self::assertSame($exitCode, $command->execute($cancelDrain ? ['cancel-drain' => true] : [], [self::NODE_ID]));
        self::assertSame($expectedStderr, $stderr);
    }

    /**
     * @param list<string> $argv Operator arguments
     * @param ClusterUncordonCommand $command Command double for this invocation
     * @param list<string> $stderr Diagnostics collected by the manager and command
     * @return CliManager Manager using the real argument parser
     */
    private function cliWithCommand(array $argv, ClusterUncordonCommand $command, array &$stderr): CliManager
    {
        return new class ($argv, $command, $stderr) extends CliManager {
            /**
             * @param list<string> $argv Operator arguments
             * @param ClusterUncordonCommand $command Command double for this invocation
             * @param list<string> $stderr Collected diagnostics
             */
            public function __construct(array $argv, ClusterUncordonCommand $command, private array &$stderr)
            {
                parent::__construct($argv);
                $this->addCommand($command);
            }

            /** @param string $text Diagnostic emitted by the manager */
            protected function writeToStandardError(string $text): void
            {
                $this->stderr[] = $text;
            }
        };
    }

    /**
     * @param string $host Command channel host to read through the real accessor
     * @param string $port Command port to read through the real accessor
     * @param callable(): int $run Command invocation
     * @return int CLI exit code in production configuration
     */
    private function withChannelEnvironment(string $host, string $port, callable $run): int
    {
        $previousEnv = Hilos::$env;
        $previousValues = [];
        try {
            foreach ([
                EnvConstants::APP_ENV->name => AppEnv::PROD->value,
                EnvConstants::HILOS_DAEMON_HOST->name => $host,
                EnvConstants::COMMAND_PORT->name => $port,
            ] as $name => $value) {
                $previousValues[$name] = getenv($name);
                putenv("{$name}={$value}");
            }
            Hilos::$env = new EnvAccessor();

            return $run();
        } finally {
            Hilos::$env = $previousEnv;
            foreach ($previousValues as $name => $value) {
                putenv($value === false ? $name : "{$name}={$value}");
            }
        }
    }
}
