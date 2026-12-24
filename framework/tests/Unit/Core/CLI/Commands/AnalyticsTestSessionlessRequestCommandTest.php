<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Core\CLI\Commands;

use Hilos\Constants\AppEnv;
use Hilos\Constants\CommandChannelWindows;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\ExitCode;
use Hilos\Core\Analytics\AnalyticsCommandConstants;
use Hilos\Core\CLI\CliManager;
use Hilos\Core\CLI\Commands\AnalyticsTestSessionlessRequestCommand;
use Hilos\Core\CLI\Commands\CommandChannelResult;
use Hilos\Core\CLI\Commands\CommandExecutionSite;
use Hilos\Core\CLI\Exception\TestOnlyCommandOnProductionException;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AnalyticsTestSessionlessRequestCommandTest extends TestCase
{
    private const string NAME = 'test:analytics:sessionless-request';
    private const string PROBE_ID = '0123456789abcdef0123456789abcdef';
    private const string DIGEST = 'abcdef0123456789abcdef0123456789abcdef0123456789abcdef0123456789';
    private const array ARGUMENTS = [self::PROBE_ID, self::DIGEST];
    private const string ADDRESS = '127.0.0.1:8094';

    private ?EnvAccessor $previousEnv = null;

    /** Sets the test environment for cases that exercise the command body. */
    protected function setUp(): void
    {
        $this->previousEnv = Hilos::$env;
        putenv(EnvConstants::APP_ENV->name . '=' . AppEnv::TEST->value);
        Hilos::$env = new EnvAccessor();
    }

    /** Restores the environment accessor after each case. */
    protected function tearDown(): void
    {
        Hilos::$env = $this->previousEnv;
    }

    public function testRegisteredAsADatabaseFreeDaemonCommand(): void
    {
        $cli = new CliManager(['cli.php']);
        $command = new AnalyticsTestSessionlessRequestCommand();

        self::assertSame(AnalyticsTestSessionlessRequestCommand::class, $cli->commandClasses()[self::NAME]);
        self::assertSame(CommandExecutionSite::DAEMON, $cli->executions()[self::NAME]->site);
        self::assertFalse($cli->requiresDatabase(self::NAME));
        self::assertSame(self::NAME, $command->getName());
        self::assertStringContainsString(self::NAME . ' <probeId> <expectedIpSha256>', $command->getHelp());
    }

    /** @return array<string, array{?string, bool}> Environment and whether the probe may be sent */
    public static function environments(): array
    {
        return [
            'test' => [AppEnv::TEST->value, true],
            'dev' => [AppEnv::DEV->value, true],
            'local' => [AppEnv::LOCAL->value, true],
            'prod' => [AppEnv::PROD->value, false],
            'staging' => [AppEnv::STAGING->value, false],
            'unrecognized' => ['sandbox', false],
            'unset' => [null, false],
        ];
    }

    /**
     * @param ?string $appEnv Environment value, or null to unset it
     * @param bool $admitted Whether the request should reach the channel
     */
    #[DataProvider('environments')]
    public function testEnvironmentGateRunsBeforeSending(?string $appEnv, bool $admitted): void
    {
        putenv($appEnv === null ? EnvConstants::APP_ENV->name : EnvConstants::APP_ENV->name . '=' . $appEnv);
        $command = new AnalyticsTestSessionlessRequestCommandSpy(CommandChannelResult::replied(
            CommandReplyDTO::ok('cid', [AnalyticsCommandConstants::FIELD_RESULT => 'match']),
            self::ADDRESS,
        ));

        if ($admitted) {
            $this->expectOutputString("{\"result\":\"match\"}\n");
            self::assertSame(ExitCode::SUCCESS, $command->execute([], self::ARGUMENTS));
            self::assertSame(self::NAME, $command->sentRequest['command'] ?? null);
            self::assertSame([], $command->standardError);

            return;
        }

        $this->expectOutputString('');
        $this->expectException(TestOnlyCommandOnProductionException::class);
        try {
            $command->execute([], self::ARGUMENTS);
        } finally {
            self::assertNull($command->sentRequest);
            self::assertSame([], $command->standardError);
        }
    }

    /** @return array<string, array{list<string>, string}> Invalid arguments and their diagnostic */
    public static function invalidArguments(): array
    {
        $usage = 'Usage: test:analytics:sessionless-request <probeId> <expectedIpSha256>';
        $formatError = 'Invalid probe id or expected address digest';

        return [
            'no arguments' => [[], $usage],
            'missing digest' => [[self::PROBE_ID], $usage],
            'extra argument' => [[...self::ARGUMENTS, 'extra'], $usage],
            'short identifier' => [['0123', self::DIGEST], $formatError],
            'uppercase digest' => [[self::PROBE_ID, strtoupper(self::DIGEST)], $formatError],
        ];
    }

    /**
     * @param list<string> $args Arguments as entered on the CLI
     * @param string $diagnostic Fixed error sentence
     */
    #[DataProvider('invalidArguments')]
    public function testInvalidArgumentsAreReportedBeforeSending(array $args, string $diagnostic): void
    {
        $command = new AnalyticsTestSessionlessRequestCommandSpy();

        $this->expectOutputString('');
        self::assertSame(ExitCode::INVALID_ARGUMENT, $command->execute([], $args));
        self::assertNull($command->sentRequest);
        self::assertSame([$diagnostic], $command->standardError);
    }

    /** @return array<string, array{string}> Recognized observations */
    public static function observations(): array
    {
        return [
            'absent' => ['absent'],
            'match' => ['match'],
            'mismatch' => ['mismatch'],
            'duplicate' => ['duplicate'],
        ];
    }

    /** @param string $observation Result returned by the analytics agent */
    #[DataProvider('observations')]
    public function testSendsTheProbeAndPrintsExactlyOneJsonLine(string $observation): void
    {
        $command = new AnalyticsTestSessionlessRequestCommandSpy(CommandChannelResult::replied(
            CommandReplyDTO::ok('cid', [AnalyticsCommandConstants::FIELD_RESULT => $observation]),
            self::ADDRESS,
        ));

        $this->expectOutputString("{\"result\":\"{$observation}\"}\n");
        self::assertSame(ExitCode::SUCCESS, $command->execute([], self::ARGUMENTS));
        self::assertSame([
            'command' => self::NAME,
            'payload' => ['probeId' => self::PROBE_ID, 'expectedIpSha256' => self::DIGEST],
            'waitSeconds' => null,
        ], $command->sentRequest);
        self::assertSame([], $command->standardError);
    }

    /** @return array<string, array{CommandChannelResult, string}> Channel or daemon failure and its diagnostic */
    public static function failedRoundTrips(): array
    {
        $seconds = (int)CommandChannelWindows::CALLER_WAIT_SECONDS;

        return [
            'refusal' => [
                CommandChannelResult::replied(CommandReplyDTO::error('cid', 'Cannot read analytics sessionless request'), self::ADDRESS),
                'Refused: Cannot read analytics sessionless request',
            ],
            'timeout' => [
                CommandChannelResult::timedOut(self::ADDRESS),
                'The daemon did not answer ' . self::NAME . " within {$seconds}s",
            ],
            'unreachable' => [
                CommandChannelResult::unreachable(self::ADDRESS),
                'Cannot reach the daemon command channel at ' . self::ADDRESS,
            ],
        ];
    }

    /**
     * @param CommandChannelResult $roundTrip Failure returned by the command channel
     * @param string $diagnostic Shared error sentence
     */
    #[DataProvider('failedRoundTrips')]
    public function testReportsRefusalOrChannelFailure(CommandChannelResult $roundTrip, string $diagnostic): void
    {
        $command = new AnalyticsTestSessionlessRequestCommandSpy($roundTrip);

        $this->expectOutputString('');
        self::assertSame(ExitCode::ERROR, $command->execute([], self::ARGUMENTS));
        self::assertSame([$diagnostic], $command->standardError);
    }

    /** @return array<string, array{array<string, mixed>}> Ok payloads that do not carry exactly one recognized string result */
    public static function invalidReplies(): array
    {
        return [
            'empty payload' => [[]],
            'wrong field' => [['observation' => 'match']],
            'unknown result' => [[AnalyticsCommandConstants::FIELD_RESULT => 'pending']],
            'extra field' => [[AnalyticsCommandConstants::FIELD_RESULT => 'match', AnalyticsCommandConstants::FIELD_PROBE_ID => self::PROBE_ID]],
            'nonstring result' => [[AnalyticsCommandConstants::FIELD_RESULT => 1]],
        ];
    }

    /** @param array<string, mixed> $payload Reply payload returned by the agent */
    #[DataProvider('invalidReplies')]
    public function testInvalidOkReplyProducesOnlyAFixedDiagnostic(array $payload): void
    {
        $command = new AnalyticsTestSessionlessRequestCommandSpy(CommandChannelResult::replied(
            CommandReplyDTO::ok('cid', $payload),
            self::ADDRESS,
        ));

        $this->expectOutputString('');
        self::assertSame(ExitCode::ERROR, $command->execute([], self::ARGUMENTS));
        self::assertSame(['Invalid analytics sessionless request reply'], $command->standardError);
    }

    /** @return array<string, array{string, array<string, mixed>}> Statuses and payloads that cannot be relayed as refusals */
    public static function invalidRefusals(): array
    {
        return [
            'unknown status' => ['pending', [CommandConstants::FIELD_MESSAGE => 'Still processing']],
            'missing message' => [CommandConstants::STATUS_ERROR, []],
            'nonstring message' => [CommandConstants::STATUS_ERROR, [CommandConstants::FIELD_MESSAGE => 1]],
            'extra field' => [CommandConstants::STATUS_ERROR, [CommandConstants::FIELD_MESSAGE => 'Unavailable', 'detail' => 'Busy']],
        ];
    }

    /**
     * @param string $status Reply status returned by the agent
     * @param array<string, mixed> $payload Reply payload returned by the agent
     */
    #[DataProvider('invalidRefusals')]
    public function testInvalidRefusalProducesOnlyAFixedDiagnostic(string $status, array $payload): void
    {
        $command = new AnalyticsTestSessionlessRequestCommandSpy(CommandChannelResult::replied(
            new CommandReplyDTO('cid', $status, $payload),
            self::ADDRESS,
        ));

        $this->expectOutputString('');
        self::assertSame(ExitCode::ERROR, $command->execute([], self::ARGUMENTS));
        self::assertSame(['Invalid analytics sessionless request reply'], $command->standardError);
    }

    /** @return array<string, array{string}> Invalid command port values as set in the environment */
    public static function invalidPorts(): array
    {
        return [
            'zero' => ['0'],
            'above TCP range' => ['65536'],
            'not an integer' => ['default'],
        ];
    }

    /** @param string $port Command port environment value */
    #[DataProvider('invalidPorts')]
    public function testInvalidPortProducesOnlyAFixedConfigurationDiagnostic(string $port): void
    {
        putenv(EnvConstants::HILOS_DAEMON_HOST->name . '=127.0.0.1');
        putenv(EnvConstants::COMMAND_PORT->name . '=' . $port);
        $command = $this->createPartialMock(AnalyticsTestSessionlessRequestCommand::class, ['writeToStandardError']);
        $command->expects(self::once())
            ->method('writeToStandardError')
            ->with('Missing or invalid daemon command channel configuration');

        $this->expectOutputString('');
        self::assertSame(ExitCode::CONFIG_ERROR, $command->execute([], self::ARGUMENTS));
    }
}

/** Replaces the command's socket and stderr for the unit cases. */
final class AnalyticsTestSessionlessRequestCommandSpy extends AnalyticsTestSessionlessRequestCommand
{
    /** @var ?array{command: string, payload: array<string, mixed>, waitSeconds: ?float} Captured request */
    public ?array $sentRequest = null;

    /** @var list<string> Captured diagnostics */
    public array $standardError = [];

    /** @param ?CommandChannelResult $response Result to deliver */
    public function __construct(private readonly ?CommandChannelResult $response = null)
    {
    }

    /**
     * @param string $command Wire name
     * @param array<string, mixed> $payload Request payload
     * @param ?float $waitSeconds Caller wait override
     * @return CommandChannelResult Canned response
     */
    protected function sendCommand(string $command, array $payload, ?float $waitSeconds = null): CommandChannelResult
    {
        $this->sentRequest = [
            'command' => $command,
            'payload' => $payload,
            'waitSeconds' => $waitSeconds,
        ];

        return $this->response ?? CommandChannelResult::unreachable('127.0.0.1:8094');
    }

    /** @param string $text Diagnostic sentence */
    protected function writeToStandardError(string $text): void
    {
        $this->standardError[] = $text;
    }
}
