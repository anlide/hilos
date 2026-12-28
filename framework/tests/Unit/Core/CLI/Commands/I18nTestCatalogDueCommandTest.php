<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Core\CLI\Commands;

use Hilos\Constants\AppEnv;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandChannelWindows;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\ExitCode;
use Hilos\Core\CLI\CliManager;
use Hilos\Core\CLI\Commands\AbstractCommandChannelTestCommand;
use Hilos\Core\CLI\Commands\CommandChannelResult;
use Hilos\Core\CLI\Commands\CommandExecutionSite;
use Hilos\Core\CLI\Commands\DatabaseFreeCommand;
use Hilos\Core\CLI\Commands\I18nTestCatalogDueCommand;
use Hilos\Core\CLI\Exception\TestOnlyCommandOnProductionException;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\I18n\I18nTestCommandConstants;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class I18nTestCatalogDueCommandTest extends TestCase
{
    private const string NAME = CliCommands::I18N_TEST_CATALOG_DUE;
    private const string ADDRESS = '127.0.0.1:8094';
    private const int PREVIOUS_DUE_AT = 1_761_900_000_123;
    private const int NEXT_DUE_AT = 1_761_899_999_000;
    private const int EQUAL_DUE_AT = 1_761_899_000_000;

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
        $command = new I18nTestCatalogDueCommand();

        self::assertSame(I18nTestCatalogDueCommand::class, $cli->commandClasses()[self::NAME]);
        self::assertSame(CommandExecutionSite::DAEMON, $cli->executions()[self::NAME]->site);
        self::assertFalse($cli->requiresDatabase(self::NAME));
        self::assertInstanceOf(DatabaseFreeCommand::class, $command);
        self::assertSame(self::NAME, $command->getName());
        self::assertSame([], $command::OPTIONS);
        self::assertStringContainsString('Command: ' . self::NAME, $command->getHelp());
        self::assertStringContainsString('php cli.php ' . self::NAME, $command->getHelp());
    }

    /** @return array<string, array{?string}> Refused environment values */
    public static function refusedEnvironments(): array
    {
        return [
            'prod' => [AppEnv::PROD->value],
            'staging' => [AppEnv::STAGING->value],
            'unrecognized' => ['sandbox'],
            'unset' => [null],
        ];
    }

    /**
     * @param ?string $appEnv Environment value, or null to unset it
     */
    #[DataProvider('refusedEnvironments')]
    public function testRefusedEnvironmentStopsBeforeSending(?string $appEnv): void
    {
        putenv($appEnv === null ? EnvConstants::APP_ENV->name : EnvConstants::APP_ENV->name . '=' . $appEnv);
        Hilos::$env = new EnvAccessor();
        $command = new I18nTestCatalogDueCommandSpy(CommandChannelResult::replied(
            CommandReplyDTO::ok('cid', [
                I18nTestCommandConstants::FIELD_PREVIOUS_DUE_AT => null,
                I18nTestCommandConstants::FIELD_NEXT_DUE_AT => self::NEXT_DUE_AT,
            ]),
            self::ADDRESS,
        ));

        $this->expectOutputString('');
        $this->expectException(TestOnlyCommandOnProductionException::class);
        try {
            $command->execute([], []);
        } finally {
            self::assertSame([], $command->sentRequests);
            self::assertSame([], $command->standardError);
        }
    }

    public function testExtraArgumentAndUnknownOptionAreRefusedBeforeSending(): void
    {
        $command = new I18nTestCatalogDueCommandSpy(CommandChannelResult::unreachable(self::ADDRESS));

        $this->expectOutputString('');
        self::assertSame(ExitCode::INVALID_ARGUMENT, $command->execute([], ['later']));
        self::assertSame([], $command->sentRequests);
        self::assertSame(['Usage: ' . self::NAME], $command->standardError);

        $manager = new I18nCatalogDueCliManager(['cli.php', self::NAME, '--unknown=1'], $command);
        self::assertSame(ExitCode::INVALID_ARGUMENT, $manager->answerWithoutRunning());
        self::assertSame(
            'Unknown option --unknown for ' . self::NAME . '; see php cli.php help ' . self::NAME,
            $manager->standardError,
        );
        self::assertSame([], $command->sentRequests);
    }

    /** @return array<string, array{string, ?int, int, string}> Allowed environment, due moments and JSON line */
    public static function successfulReplies(): array
    {
        $nullJson = '{"previousDueAt":null,"nextDueAt":' . self::NEXT_DUE_AT . "}\n";
        $movedJson = '{"previousDueAt":' . self::PREVIOUS_DUE_AT . ',"nextDueAt":' . self::NEXT_DUE_AT . "}\n";
        $equalJson = '{"previousDueAt":' . self::EQUAL_DUE_AT . ',"nextDueAt":' . self::EQUAL_DUE_AT . "}\n";

        return [
            'test and missing due' => [AppEnv::TEST->value, null, self::NEXT_DUE_AT, $nullJson],
            'dev and moved due' => [AppEnv::DEV->value, self::PREVIOUS_DUE_AT, self::NEXT_DUE_AT, $movedJson],
            'local and equal due' => [AppEnv::LOCAL->value, self::EQUAL_DUE_AT, self::EQUAL_DUE_AT, $equalJson],
        ];
    }

    /**
     * @param string $appEnv Admitted environment
     * @param ?int $previousDueAt Due moment before the command, or null when none was set
     * @param int $nextDueAt Due moment after the command
     * @param string $json Exact stdout line
     */
    #[DataProvider('successfulReplies')]
    public function testAllowedEnvironmentSendsOnceAndPrintsOneJsonLine(
        string $appEnv,
        ?int $previousDueAt,
        int $nextDueAt,
        string $json,
    ): void {
        putenv(EnvConstants::APP_ENV->name . '=' . $appEnv);
        Hilos::$env = new EnvAccessor();
        $command = new I18nTestCatalogDueCommandSpy(CommandChannelResult::replied(
            CommandReplyDTO::ok('cid', [
                I18nTestCommandConstants::FIELD_PREVIOUS_DUE_AT => $previousDueAt,
                I18nTestCommandConstants::FIELD_NEXT_DUE_AT => $nextDueAt,
            ]),
            self::ADDRESS,
        ));

        $this->expectOutputString($json);
        self::assertSame(ExitCode::SUCCESS, $command->execute([], []));
        self::assertSame([
            [
                'command' => self::NAME,
                'payload' => [],
                'waitSeconds' => null,
            ],
        ], $command->sentRequests);
        self::assertSame([], $command->standardError);
    }

    /** @return array<string, array{?CommandChannelResult, string, int}> Channel, daemon or config failure */
    public static function failedRoundTrips(): array
    {
        $seconds = (int)CommandChannelWindows::CALLER_WAIT_SECONDS;

        return [
            'refusal' => [
                CommandChannelResult::replied(
                    CommandReplyDTO::error('cid', 'test:i18n:catalog:due takes no arguments'),
                    self::ADDRESS,
                ),
                'Refused: test:i18n:catalog:due takes no arguments',
                ExitCode::ERROR,
            ],
            'timeout' => [
                CommandChannelResult::timedOut(self::ADDRESS),
                'The daemon did not answer ' . self::NAME . " within {$seconds}s",
                ExitCode::ERROR,
            ],
            'unreachable' => [
                CommandChannelResult::unreachable(self::ADDRESS),
                'Cannot reach the daemon command channel at ' . self::ADDRESS,
                ExitCode::ERROR,
            ],
            'config' => [
                null,
                'Missing or invalid daemon command channel configuration',
                ExitCode::CONFIG_ERROR,
            ],
        ];
    }

    /**
     * @param ?CommandChannelResult $roundTrip Failure returned by the command channel, or null for a config error
     * @param string $diagnostic Shared error sentence
     * @param int $exitCode Exit the command returns
     */
    #[DataProvider('failedRoundTrips')]
    public function testReportsRefusalChannelFailureOrConfigErrorWithoutRetry(
        ?CommandChannelResult $roundTrip,
        string $diagnostic,
        int $exitCode,
    ): void {
        $this->expectOutputString('');
        if ($roundTrip === null) {
            putenv(EnvConstants::HILOS_DAEMON_HOST->name . '=127.0.0.1');
            putenv(EnvConstants::COMMAND_PORT->name . '=default');
            Hilos::$env = new EnvAccessor();
            $command = $this->createPartialMock(I18nTestCatalogDueCommand::class, ['writeToStandardError']);
            $command->expects(self::once())
                ->method('writeToStandardError')
                ->with($diagnostic);
            self::assertSame($exitCode, $command->execute([], []));

            return;
        }

        $command = new I18nTestCatalogDueCommandSpy($roundTrip);
        self::assertSame($exitCode, $command->execute([], []));
        self::assertCount(1, $command->sentRequests);
        self::assertSame([$diagnostic], $command->standardError);
    }

    /** @return array<string, array{array<string, mixed>}> Ok replies that break the due-moment contract */
    public static function invalidReplies(): array
    {
        return [
            'missing previous' => [[I18nTestCommandConstants::FIELD_NEXT_DUE_AT => self::NEXT_DUE_AT]],
            'missing next' => [[I18nTestCommandConstants::FIELD_PREVIOUS_DUE_AT => self::PREVIOUS_DUE_AT]],
            'string previous' => [[
                I18nTestCommandConstants::FIELD_PREVIOUS_DUE_AT => (string)self::PREVIOUS_DUE_AT,
                I18nTestCommandConstants::FIELD_NEXT_DUE_AT => self::NEXT_DUE_AT,
            ]],
            'string next' => [[
                I18nTestCommandConstants::FIELD_PREVIOUS_DUE_AT => self::PREVIOUS_DUE_AT,
                I18nTestCommandConstants::FIELD_NEXT_DUE_AT => (string)self::NEXT_DUE_AT,
            ]],
            'null next' => [[
                I18nTestCommandConstants::FIELD_PREVIOUS_DUE_AT => self::PREVIOUS_DUE_AT,
                I18nTestCommandConstants::FIELD_NEXT_DUE_AT => null,
            ]],
            'postponed due' => [[
                I18nTestCommandConstants::FIELD_PREVIOUS_DUE_AT => self::NEXT_DUE_AT,
                I18nTestCommandConstants::FIELD_NEXT_DUE_AT => self::PREVIOUS_DUE_AT,
            ]],
            'extra field' => [[
                I18nTestCommandConstants::FIELD_PREVIOUS_DUE_AT => null,
                I18nTestCommandConstants::FIELD_NEXT_DUE_AT => self::NEXT_DUE_AT,
                'started' => false,
            ]],
        ];
    }

    /** @param array<string, mixed> $payload Reply payload returned by the agent */
    #[DataProvider('invalidReplies')]
    public function testInvalidOkReplyProducesOnlyAFixedDiagnostic(array $payload): void
    {
        $command = new I18nTestCatalogDueCommandSpy(CommandChannelResult::replied(
            CommandReplyDTO::ok('cid', $payload),
            self::ADDRESS,
        ));

        $this->expectOutputString('');
        self::assertSame(ExitCode::ERROR, $command->execute([], []));
        self::assertCount(1, $command->sentRequests);
        self::assertSame(['Invalid catalog due reply'], $command->standardError);
    }
}

/** Replaces the command's socket and stderr for the unit cases. */
final class I18nTestCatalogDueCommandSpy extends I18nTestCatalogDueCommand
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

/** Registers the catalog-due spy so an undeclared option never reaches the channel. */
final class I18nCatalogDueCliManager extends CliManager
{
    public string $standardError = '';

    /**
     * @param list<string> $argv Terminal tokens
     * @param AbstractCommandChannelTestCommand $spy Channel spy registered under the real wire name
     */
    public function __construct(array $argv, public readonly AbstractCommandChannelTestCommand $spy)
    {
        parent::__construct($argv);
    }

    protected function registerProjectCommands(): void
    {
        $this->addCommand($this->spy);
    }

    /** @param string $text Option refusal */
    protected function writeToStandardError(string $text): void
    {
        $this->standardError = $text;
    }
}
