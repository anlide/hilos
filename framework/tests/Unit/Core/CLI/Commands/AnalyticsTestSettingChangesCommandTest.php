<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Core\CLI\Commands;

use Hilos\Constants\AppEnv;
use Hilos\Constants\CommandChannelWindows;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\ExitCode;
use Hilos\Core\CLI\CliManager;
use Hilos\Core\CLI\Commands\AnalyticsTestSettingChangesCommand;
use Hilos\Core\CLI\Commands\CommandChannelResult;
use Hilos\Core\CLI\Commands\CommandExecutionSite;
use Hilos\Core\CLI\Exception\TestOnlyCommandOnProductionException;
use Hilos\Database\Settings\SettingsCatalogConstants;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AnalyticsTestSettingChangesCommandTest extends TestCase
{
    private const string NAME = 'test:analytics:setting-changes';
    private const string SETTING_KEY = SettingsCatalogConstants::STUB_KEY_EXAMPLE_STRING;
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
        $command = new AnalyticsTestSettingChangesCommand();

        self::assertSame(AnalyticsTestSettingChangesCommand::class, $cli->commandClasses()[self::NAME]);
        self::assertSame(CommandExecutionSite::DAEMON, $cli->executions()[self::NAME]->site);
        self::assertFalse($cli->requiresDatabase(self::NAME));
        self::assertSame(self::NAME, $command->getName());
        self::assertSame([], $command::OPTIONS);
        self::assertStringContainsString(self::NAME . ' <settingKey>', $command->getHelp());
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
        $command = new AnalyticsTestSettingChangesCommandSpy(CommandChannelResult::replied(
            CommandReplyDTO::ok('cid', ['count' => 1]),
            self::ADDRESS,
        ));

        if ($admitted) {
            $this->expectOutputString("{\"count\":1}\n");
            self::assertSame(ExitCode::SUCCESS, $command->execute([], [self::SETTING_KEY]));
            self::assertCount(1, $command->sentRequests);
            self::assertSame([], $command->standardError);

            return;
        }

        $this->expectOutputString('');
        $this->expectException(TestOnlyCommandOnProductionException::class);
        try {
            $command->execute([], [self::SETTING_KEY]);
        } finally {
            self::assertSame([], $command->sentRequests);
            self::assertSame([], $command->standardError);
        }
    }

    /** @return array<string, array{list<string>, string}> Invalid arguments and their diagnostic */
    public static function invalidArguments(): array
    {
        $usage = 'Usage: test:analytics:setting-changes <settingKey>';

        return [
            'no arguments' => [[], $usage],
            'extra argument' => [[self::SETTING_KEY, SettingsCatalogConstants::STUB_KEY_EXAMPLE_INTEGER], $usage],
            'unknown setting key' => [['unknown_test_setting'], 'Invalid test setting key'],
        ];
    }

    /**
     * @param list<string> $args Arguments as entered on the CLI
     * @param string $diagnostic Fixed error sentence
     */
    #[DataProvider('invalidArguments')]
    public function testInvalidArgumentsAreReportedBeforeSending(array $args, string $diagnostic): void
    {
        $command = new AnalyticsTestSettingChangesCommandSpy(CommandChannelResult::unreachable(self::ADDRESS));

        $this->expectOutputString('');
        self::assertSame(ExitCode::INVALID_ARGUMENT, $command->execute([], $args));
        self::assertSame([], $command->sentRequests);
        self::assertSame([$diagnostic], $command->standardError);
    }

    /** @return array<string, array{string, int}> Test setting keys and counts returned by the daemon */
    public static function counts(): array
    {
        return [
            'zero' => [self::SETTING_KEY, 0],
            'one' => [SettingsCatalogConstants::STUB_KEY_EXAMPLE_INTEGER, 1],
            'several' => [SettingsCatalogConstants::STUB_KEY_EXAMPLE_BOOLEAN, 7],
        ];
    }

    /**
     * @param string $settingKey Exact setting key as entered on the CLI
     * @param int $count Number of changes returned by the analytics agent
     */
    #[DataProvider('counts')]
    public function testSendsOneProbeAndPrintsExactlyOneJsonLine(string $settingKey, int $count): void
    {
        $command = new AnalyticsTestSettingChangesCommandSpy(CommandChannelResult::replied(
            CommandReplyDTO::ok('cid', ['count' => $count]),
            self::ADDRESS,
        ));

        $this->expectOutputString("{\"count\":{$count}}\n");
        self::assertSame(ExitCode::SUCCESS, $command->execute([], [$settingKey]));
        self::assertSame([
            [
                'command' => self::NAME,
                'payload' => ['settingKey' => $settingKey],
                'waitSeconds' => null,
            ],
        ], $command->sentRequests);
        self::assertSame([], $command->standardError);
    }

    /** @return array<string, array{CommandChannelResult, string}> Channel or daemon failure and its diagnostic */
    public static function failedRoundTrips(): array
    {
        $seconds = (int)CommandChannelWindows::CALLER_WAIT_SECONDS;

        return [
            'refusal' => [
                CommandChannelResult::replied(CommandReplyDTO::error('cid', 'Cannot read analytics setting changes'), self::ADDRESS),
                'Refused: Cannot read analytics setting changes',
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
        $command = new AnalyticsTestSettingChangesCommandSpy($roundTrip);

        $this->expectOutputString('');
        self::assertSame(ExitCode::ERROR, $command->execute([], [self::SETTING_KEY]));
        self::assertSame([$diagnostic], $command->standardError);
    }

    /** @return array<string, array{array<string, mixed>}> Ok replies with a missing or invalid count or an extra field */
    public static function invalidReplies(): array
    {
        return [
            'missing count' => [[]],
            'extra field' => [['count' => 1, 'settingKey' => self::SETTING_KEY]],
            'string count' => [['count' => '1']],
            'negative count' => [['count' => -1]],
        ];
    }

    /** @param array<string, mixed> $payload Reply payload returned by the agent */
    #[DataProvider('invalidReplies')]
    public function testInvalidOkReplyProducesOnlyAFixedDiagnostic(array $payload): void
    {
        $command = new AnalyticsTestSettingChangesCommandSpy(CommandChannelResult::replied(
            CommandReplyDTO::ok('cid', $payload),
            self::ADDRESS,
        ));

        $this->expectOutputString('');
        self::assertSame(ExitCode::ERROR, $command->execute([], [self::SETTING_KEY]));
        self::assertSame(['Invalid analytics setting changes reply'], $command->standardError);
    }

    /** @return array<string, array{string, array<string, mixed>}> Statuses and payloads that cannot be relayed as refusals */
    public static function invalidRefusals(): array
    {
        return [
            'unknown status' => ['pending', ['message' => 'Still processing']],
            'missing message' => [CommandConstants::STATUS_ERROR, []],
            'nonstring message' => [CommandConstants::STATUS_ERROR, ['message' => 1]],
            'extra field' => [CommandConstants::STATUS_ERROR, ['message' => 'Unavailable', 'settingKey' => self::SETTING_KEY]],
        ];
    }

    /**
     * @param string $status Reply status returned by the agent
     * @param array<string, mixed> $payload Reply payload returned by the agent
     */
    #[DataProvider('invalidRefusals')]
    public function testInvalidRefusalProducesOnlyAFixedDiagnostic(string $status, array $payload): void
    {
        $command = new AnalyticsTestSettingChangesCommandSpy(CommandChannelResult::replied(
            new CommandReplyDTO('cid', $status, $payload),
            self::ADDRESS,
        ));

        $this->expectOutputString('');
        self::assertSame(ExitCode::ERROR, $command->execute([], [self::SETTING_KEY]));
        self::assertSame(['Invalid analytics setting changes reply'], $command->standardError);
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
        $command = $this->createPartialMock(AnalyticsTestSettingChangesCommand::class, ['writeToStandardError']);
        $command->expects(self::once())
            ->method('writeToStandardError')
            ->with('Missing or invalid daemon command channel configuration');

        $this->expectOutputString('');
        self::assertSame(ExitCode::CONFIG_ERROR, $command->execute([], [self::SETTING_KEY]));
    }
}

/** Replaces the command's socket and stderr for the unit cases. */
final class AnalyticsTestSettingChangesCommandSpy extends AnalyticsTestSettingChangesCommand
{
    /** @var list<array{command: string, payload: array<string, mixed>, waitSeconds: ?float}> Captured requests */
    public array $sentRequests = [];

    /** @var list<string> Captured diagnostics */
    public array $standardError = [];

    /** @param CommandChannelResult $response Result to deliver */
    public function __construct(private readonly CommandChannelResult $response)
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
        $this->sentRequests[] = [
            'command' => $command,
            'payload' => $payload,
            'waitSeconds' => $waitSeconds,
        ];

        return $this->response;
    }

    /** @param string $text Diagnostic sentence */
    protected function writeToStandardError(string $text): void
    {
        $this->standardError[] = $text;
    }
}
