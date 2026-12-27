<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\API\AsyncCommandClient;
use Hilos\Constants\AppEnv;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\ExitCode;
use Hilos\Core\CLI\CliManager;
use Hilos\Core\CLI\Commands\ClusterCordonCommand;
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

final class ClusterCordonCommandTest extends TestCase
{
    private const string NAME = 'cluster:cordon';
    private const string NODE_ID = 'Worker-1';
    private const string UNKNOWN = 'Node Worker-1: placement outcome unknown';
    private const string UNCONFIRMED = 'Node Worker-1: placement block applied, placement mode unconfirmed';
    private const string HOST = '127.0.0.1';
    private const int PORT = 8094;
    private const string ADDRESS = self::HOST . ':' . self::PORT;
    private const array APPLIED = [
        'nodeId' => self::NODE_ID,
        'result' => 'applied',
        'mode' => 'blocked',
        'revision' => 7,
        'confirmed' => true,
    ];

    public function testRegisteredAsADatabaseFreeDaemonCommandAndListedInHelp(): void
    {
        $cli = new CliManager(['cli.php']);
        self::assertSame(ClusterCordonCommand::class, $cli->commandClasses()[self::NAME]);
        self::assertSame(CommandExecutionSite::DAEMON, $cli->executions()[self::NAME]->site);
        self::assertFalse($cli->requiresDatabase(self::NAME));

        ob_start();
        try {
            self::assertSame(ExitCode::SUCCESS, $cli->run());
            self::assertMatchesRegularExpression('/Daemon Management:\\n(?:  [^\\n]+\\n)*  cluster:cordon +Block new placements/', ob_get_contents());
        } finally {
            ob_end_clean();
        }

        $help = new CliManager(['cli.php', 'help', self::NAME]);
        $longOption = new CliManager(['cli.php', self::NAME, '--help']);
        $shortOption = new CliManager(['cli.php', self::NAME, '-h']);
        $commandHelp = new ClusterCordonCommand()->getHelp();
        self::assertStringContainsString('Command: cluster:cordon <nodeId>', $commandHelp);
        self::assertStringContainsString('php cli.php cluster:cordon s1', $commandHelp);
        self::assertMatchesRegularExpression('/Exit codes:\\n  0 .+\\n  1 .+\\n  2 .+\\n  3 .+/', $commandHelp);
        $this->expectOutputString(str_repeat("\n" . $commandHelp . "\n", 3));
        self::assertSame(ExitCode::SUCCESS, $help->run());
        self::assertSame(ExitCode::SUCCESS, $longOption->answerWithoutRunning());
        self::assertSame(ExitCode::SUCCESS, $shortOption->answerWithoutRunning());
    }

    public function testUndeclaredOptionIsRejectedByTheCliManager(): void
    {
        $cli = $this->getMockBuilder(CliManager::class)
            ->setConstructorArgs([['cli.php', self::NAME, self::NODE_ID, '--node=other']])
            ->onlyMethods(['writeToStandardError'])
            ->getMock();
        $cli->expects(self::once())->method('writeToStandardError')
            ->with('Unknown option --node for cluster:cordon; see php cli.php help cluster:cordon');

        $this->expectOutputString('');
        self::assertSame(ExitCode::INVALID_ARGUMENT, $cli->answerWithoutRunning());
    }

    /** @return array<string, array{list<string>}> Invalid positional arguments */
    public static function invalidArguments(): array
    {
        return [
            'missing' => [[]],
            'empty' => [['']],
            'blank' => [[" \t "]],
            'extra' => [[self::NODE_ID, 'other']],
        ];
    }

    /** @param list<string> $args Positional arguments as entered */
    #[DataProvider('invalidArguments')]
    public function testInvalidArgumentsStopBeforeSending(array $args): void
    {
        $command = $this->createPartialMock(ClusterCordonCommand::class, ['sendCommand', 'writeToStandardError']);
        $command->expects(self::never())->method('sendCommand');
        $command->expects(self::once())->method('writeToStandardError')->with('Usage: php cli.php cluster:cordon <nodeId>');

        $this->expectOutputString('');
        self::assertSame(ExitCode::INVALID_ARGUMENT, $command->execute([], $args));
    }

    /** @return array<string, array{bool, int, int, string}> Correlation match, configured port, block revision and stdout */
    public static function correlations(): array
    {
        return [
            'matching correlation' => [true, self::PORT, 7, "Node Worker-1: placement blocked (revision 7)\n"],
            'first blocked revision at the lowest TCP port' => [true, 1, 1, "Node Worker-1: placement blocked (revision 1)\n"],
            'reply left from a previous request at the highest TCP port' => [false, 65535, 7, ''],
        ];
    }

    /**
     * @param bool $matches Whether the reply echoes the sent correlation
     * @param int $port Valid port configured for this call
     * @param int $revision Block revision reported by the daemon
     * @param string $stdout Expected command output
     */
    #[DataProvider('correlations')]
    public function testOneRequestUsesTheTrimmedIdAndRequiresAMatchingReply(
        bool $matches,
        int $port,
        int $revision,
        string $stdout,
    ): void {
        $client = $this->createMock(AsyncCommandClient::class);
        $sent = null;
        $client->expects(self::once())->method('startRequest')->willReturnCallback(static function (CommandRequestDTO $request) use (&$sent): void {
            $sent = $request;
        });
        $client->method('hasResult')->willReturn(true);
        $client->expects(self::once())->method('consumeResult')->willReturnCallback(
            static function () use (&$sent, $matches, $revision): CommandReplyDTO {
                return CommandReplyDTO::ok($matches ? $sent->correlationId : 'previous-command', [...self::APPLIED, 'revision' => $revision]);
            },
        );

        $command = $this->createPartialMock(ClusterCordonCommand::class, ['createCommandClient', 'writeToStandardError']);
        $command->expects(self::once())->method('createCommandClient')->with(self::HOST, $port)->willReturn($client);
        $stderr = [];
        $command->method('writeToStandardError')->willReturnCallback(static function (string $text) use (&$stderr): void {
            $stderr[] = $text;
        });

        $this->expectOutputString($stdout);
        self::assertSame($matches ? ExitCode::SUCCESS : ExitCode::ERROR, $this->withChannelEnvironment(
            (string)$port,
            static fn (): int => $command->execute([], [" \t" . self::NODE_ID . ' ']),
        ));
        self::assertSame(self::NAME, $sent->command);
        self::assertSame(['nodeId' => self::NODE_ID], $sent->payload);
        self::assertSame($matches ? [] : ['The daemon reply did not match the cluster:cordon request', self::UNKNOWN], $stderr);
    }

    public function testReportsTheDaemonRefusal(): void
    {
        $reply = CommandReplyDTO::error('cid', 'Node Worker-1: no_quorum (placement open, revision 2)');
        $this->assertError(
            CommandChannelResult::replied($reply, self::ADDRESS),
            ['Refused: Node Worker-1: no_quorum (placement open, revision 2)'],
        );
    }

    /** @return array<string, array{CommandChannelResult, string}> Channel failures and their standard diagnostics */
    public static function channelFailures(): array
    {
        return [
            'timeout' => [CommandChannelResult::timedOut(self::ADDRESS), 'The daemon did not answer cluster:cordon within 15s'],
            'unreachable' => [CommandChannelResult::unreachable(self::ADDRESS), 'Cannot reach the daemon command channel at ' . self::ADDRESS],
        ];
    }

    /**
     * @param CommandChannelResult $response Channel result
     * @param string $diagnostic Standard channel diagnostic
     */
    #[DataProvider('channelFailures')]
    public function testChannelFailureAlsoReportsAnUnknownOutcome(CommandChannelResult $response, string $diagnostic): void
    {
        $this->assertError($response, [$diagnostic, self::UNKNOWN]);
    }

    /** @return array<string, array{string}> Invalid command port settings */
    public static function invalidPorts(): array
    {
        return [
            'zero' => ['0'],
            'negative' => ['-1'],
            'above TCP range' => ['65536'],
            'noninteger' => ['default'],
        ];
    }

    /** @param string $port Command port as it appears in the environment */
    #[DataProvider('invalidPorts')]
    public function testInvalidPortIsRejectedBeforeOpeningTheChannel(string $port): void
    {
        $command = $this->createPartialMock(ClusterCordonCommand::class, ['createCommandClient', 'writeToStandardError']);
        $command->expects(self::never())->method('createCommandClient');
        $command->expects(self::once())->method('writeToStandardError')
            ->with('Missing or invalid daemon command channel configuration');

        $this->expectOutputString('');
        self::assertSame(ExitCode::CONFIG_ERROR, $this->withChannelEnvironment(
            $port,
            static fn (): int => $command->execute([], [self::NODE_ID]),
        ));
    }

    #[TestWith(['http://127.0.0.1'])]
    #[TestWith(['localhost:8094'])]
    #[TestWith(['[not-an-ip]'])]
    #[TestWith(['::1'])]
    public function testInvalidHostIsRejectedBeforeCreatingTheClient(string $host): void
    {
        $command = $this->createPartialMock(ClusterCordonCommand::class, ['createCommandClient', 'writeToStandardError']);
        $command->expects(self::never())->method('createCommandClient');
        $command->expects(self::once())->method('writeToStandardError')
            ->with('Missing or invalid daemon command channel configuration');

        $this->expectOutputString('');
        self::assertSame(ExitCode::CONFIG_ERROR, $this->withChannelEnvironment(
            (string)self::PORT,
            static fn (): int => $command->execute([], [self::NODE_ID]),
            $host,
        ));
    }

    #[TestWith(['Daemon-1.example.'])]
    #[TestWith(['daemon_internal'])]
    #[TestWith(['127.0.0.1'])]
    #[TestWith(['[::1]'])]
    #[TestWith(['[2001:DB8::1]'])]
    #[TestWith(['[fe80::1%eth0]'])]
    public function testAnUnreachableDaemonAtAValidHostIsAChannelFailure(string $host): void
    {
        $client = $this->createMock(AsyncCommandClient::class);
        $client->expects(self::once())->method('startRequest')->willThrowException(new SocketConnectException(0, 'Connection refused'));
        $command = $this->createPartialMock(ClusterCordonCommand::class, ['createCommandClient', 'writeToStandardError']);
        $command->expects(self::once())->method('createCommandClient')->with($host, self::PORT)->willReturn($client);
        $stderr = [];
        $command->method('writeToStandardError')->willReturnCallback(static function (string $text) use (&$stderr): void {
            $stderr[] = $text;
        });

        $this->expectOutputString('');
        self::assertSame(ExitCode::ERROR, $this->withChannelEnvironment(
            (string)self::PORT,
            static fn (): int => $command->execute([], [self::NODE_ID]),
            $host,
        ));
        self::assertSame(['Cannot reach the daemon command channel at ' . $host . ':' . self::PORT, self::UNKNOWN], $stderr);
    }

    /** @return array<string, array{string, array<string, mixed>, string}> Replies that do not confirm a block or prove a refusal */
    public static function unconfirmedReplies(): array
    {
        $ok = CommandConstants::STATUS_OK;
        $error = CommandConstants::STATUS_ERROR;
        $withoutMode = self::APPLIED;
        unset($withoutMode['mode']);
        $wrongKey = self::APPLIED;
        unset($wrongKey['revision']);
        $wrongKey['version'] = 7;

        return [
            'unknown status' => ['pending', self::APPLIED, self::UNKNOWN],
            'unknown outcome' => [$ok, [...self::APPLIED, 'result' => 'unknown'], self::UNKNOWN],
            'empty result' => [$ok, [], self::UNKNOWN],
            'unexpected refusal message in an ok reply' => [$ok, [...self::APPLIED, 'message' => 'No quorum'], self::UNKNOWN],
            'different node' => [$ok, [...self::APPLIED, 'nodeId' => 'Worker-2'], self::UNKNOWN],
            'different case' => [$ok, [...self::APPLIED, 'nodeId' => 'worker-1'], self::UNKNOWN],
            'wrong mode' => [$ok, [...self::APPLIED, 'mode' => 'open'], self::UNKNOWN],
            'string revision' => [$ok, [...self::APPLIED, 'revision' => '7'], self::UNKNOWN],
            'fractional revision' => [$ok, [...self::APPLIED, 'revision' => 7.5], self::UNKNOWN],
            'zero revision' => [$ok, [...self::APPLIED, 'revision' => 0], self::UNKNOWN],
            'nonboolean confirmation' => [$ok, [...self::APPLIED, 'confirmed' => 1], self::UNKNOWN],
            'missing refusal message' => [$error, [], self::UNKNOWN],
            'wrong refusal message type' => [$error, ['message' => 1], self::UNKNOWN],
            'blank refusal message' => [$error, ['message' => ' '], self::UNKNOWN],
            'contradictory refusal' => [$error, [...self::APPLIED, 'message' => 'No quorum'], self::UNKNOWN],
            'applied with a previous unconfirmed mode' => [
                $ok, [...self::APPLIED, 'mode' => 'open', 'revision' => 0, 'confirmed' => false], self::UNCONFIRMED,
            ],
            'applied without a mode reading' => [
                $ok, [...self::APPLIED, 'mode' => null, 'revision' => null, 'confirmed' => false], self::UNCONFIRMED,
            ],
            'missing mode' => [$ok, [...$withoutMode, 'confirmed' => false], self::UNKNOWN],
            'misnamed revision field' => [$ok, [...$wrongKey, 'confirmed' => false], self::UNKNOWN],
            'invalid unconfirmed mode' => [$ok, [...self::APPLIED, 'mode' => 'pending', 'confirmed' => false], self::UNKNOWN],
            'invalid unconfirmed revision' => [$ok, [...self::APPLIED, 'revision' => -1, 'confirmed' => false], self::UNKNOWN],
        ];
    }

    /**
     * @param string $status Reply status
     * @param array<string, mixed> $payload Placement report or message
     * @param string $diagnostic Expected statement about the outcome
     */
    #[DataProvider('unconfirmedReplies')]
    public function testUnconfirmedOrInconsistentReplyIsNeitherSuccessNorRefusal(string $status, array $payload, string $diagnostic): void
    {
        $this->assertError(CommandChannelResult::replied(new CommandReplyDTO('cid', $status, $payload), self::ADDRESS), [$diagnostic]);
    }

    /**
     * @param CommandChannelResult $response Channel result to deliver once
     * @param list<string> $expectedStderr Diagnostic lines in order
     */
    private function assertError(CommandChannelResult $response, array $expectedStderr): void
    {
        $command = $this->createPartialMock(ClusterCordonCommand::class, ['sendCommand', 'writeToStandardError']);
        $command->expects(self::once())->method('sendCommand')->with(self::NAME, ['nodeId' => self::NODE_ID], null)->willReturn($response);
        $stderr = [];
        $command->method('writeToStandardError')->willReturnCallback(static function (string $text) use (&$stderr): void {
            $stderr[] = $text;
        });

        $this->expectOutputString('');
        self::assertSame(ExitCode::ERROR, $command->execute([], [self::NODE_ID]));
        self::assertSame($expectedStderr, $stderr);
    }

    /**
     * @param string $port Command port to read through the real accessor
     * @param callable(): int $execute Command invocation
     * @return int CLI exit code
     */
    private function withChannelEnvironment(string $port, callable $execute, string $host = self::HOST): int
    {
        $previousEnv = Hilos::$env;
        $previousValues = [];
        $variables = [
            EnvConstants::APP_ENV->name => AppEnv::PROD->value,
            EnvConstants::HILOS_DAEMON_HOST->name => $host,
            EnvConstants::COMMAND_PORT->name => $port,
        ];
        try {
            foreach ($variables as $name => $value) {
                $previousValues[$name] = getenv($name);
                putenv("{$name}={$value}");
            }
            Hilos::$env = new EnvAccessor();

            return $execute();
        } finally {
            Hilos::$env = $previousEnv;
            foreach ($previousValues as $name => $value) {
                putenv($value === false ? $name : "{$name}={$value}");
            }
        }
    }
}
