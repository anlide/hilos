<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Core\CLI\Commands;

use Hilos\Constants\AppEnv;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandChannelWindows;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\ExitCode;
use Hilos\Core\CLI\CliManager;
use Hilos\Core\CLI\Commands\AnalyticsTestBrowserEntryCommand;
use Hilos\Core\CLI\Commands\CommandChannelResult;
use Hilos\Core\CLI\Commands\CommandExecutionSite;
use Hilos\Core\CLI\Exception\TestOnlyCommandOnProductionException;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\TestOnlyCommandRegistry;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** CLI entry point for the read-only browser entry count. */
final class AnalyticsTestBrowserEntryCommandTest extends TestCase
{
    private const array REQUEST = [
        'entryKeys' => [
            '0123456789abcdef0123456789abcdef',
            'fedcba9876543210fedcba9876543210',
            '0123456789abcdef0123456789abcdef',
        ],
        'referrerDomain' => 'example.org',
        'utmSource' => 'Newsletter',
        'utmMedium' => 'Email',
        'utmCampaign' => 'Winter',
        'utmTerm' => null,
        'utmContent' => 'Header',
    ];

    private const string ADDRESS = '127.0.0.1:8094';

    private ?EnvAccessor $previousEnv;
    private string|false $previousAppEnv;

    /** @return iterable<string, array{?AppEnv}> Environments that refuse the command */
    public static function refusedEnvironments(): iterable
    {
        yield 'environment unavailable' => [null];
        yield 'production' => [AppEnv::PROD];
    }

    /** @return iterable<string, array{list<string>}> Ordinary argument and request errors */
    public static function invalidArguments(): iterable
    {
        yield 'missing argument' => [[]];
        yield 'extra argument' => [[self::requestJson(), 'extra']];
        yield 'incomplete JSON' => [['{"utmSource":"Newsletter"']];
        yield 'top-level list' => [['[]']];
        yield 'missing source field' => [[json_encode(array_diff_key(self::REQUEST, ['utmTerm' => null]), JSON_THROW_ON_ERROR)]];
        yield 'entry key provided as a string' => [[json_encode([
            ...self::REQUEST,
            'entryKeys' => self::REQUEST['entryKeys'][0],
        ], JSON_THROW_ON_ERROR)]];
    }

    /** @return iterable<string, array{AppEnv, int}> Successful counts in admitted environments */
    public static function successfulCounts(): iterable
    {
        yield 'no match' => [AppEnv::TEST, 0];
        yield 'one match' => [AppEnv::DEV, 1];
        yield 'both distinct keys match' => [AppEnv::LOCAL, 2];
    }

    /** @return iterable<string, array{CommandChannelResult, string}> Expected errors without a count */
    public static function failedRoundTrips(): iterable
    {
        yield 'read refused' => [
            CommandChannelResult::replied(CommandReplyDTO::error('entry-check', 'Cannot read analytics browser entry'), self::ADDRESS),
            'Refused: Cannot read analytics browser entry',
        ];
        yield 'channel unreachable' => [
            CommandChannelResult::unreachable(self::ADDRESS),
            'Cannot reach the daemon command channel at ' . self::ADDRESS,
        ];
        yield 'reply timed out' => [
            CommandChannelResult::timedOut(self::ADDRESS),
            'The daemon did not answer test:analytics:browser-entry within ' . (int)CommandChannelWindows::CALLER_WAIT_SECONDS . 's',
        ];
    }

    /** @return iterable<string, array{array<string, mixed>}> Malformed successful replies */
    public static function invalidReplies(): iterable
    {
        yield 'empty reply' => [[]];
        yield 'wrong field' => [['utmSource' => 'Newsletter']];
        yield 'extra field' => [['count' => 1, 'utmSource' => 'Newsletter']];
        yield 'numeric string' => [['count' => '1']];
        yield 'float' => [['count' => 1.0]];
        yield 'negative count' => [['count' => -1]];
        yield 'count above distinct key count' => [['count' => 3]];
    }

    public function testRegistryDeclaresTheDatabaseFreeDaemonCommand(): void
    {
        $name = CliCommands::ANALYTICS_TEST_BROWSER_ENTRY;
        $manager = new CliManager([]);
        $command = new AnalyticsTestBrowserEntryCommand();

        self::assertTrue($manager->hasCommand($name));
        self::assertSame(AnalyticsTestBrowserEntryCommand::class, $manager->commandClasses()[$name]);
        self::assertSame($name, $command->getName());
        self::assertTrue(TestOnlyCommandRegistry::isTestOnly($name));
        self::assertSame(CommandExecutionSite::DAEMON, $manager->executions()[$name]->site);
        self::assertFalse($manager->requiresDatabase($name));
        self::assertSame([], AnalyticsTestBrowserEntryCommand::OPTIONS);
        self::assertStringContainsString("php cli.php test:analytics:browser-entry '<request JSON>'", $command->getHelp());
    }

    /** @param ?AppEnv $env Environment, or null when the accessor is unavailable */
    #[DataProvider('refusedEnvironments')]
    public function testEnvironmentRefusalPrecedesSending(?AppEnv $env): void
    {
        if ($env === null) {
            Hilos::$env = null;
        } else {
            putenv(EnvConstants::APP_ENV->name . '=' . $env->value);
        }
        $command = new AnalyticsTestBrowserEntryCommandSpy();

        $this->expectException(TestOnlyCommandOnProductionException::class);
        try {
            $command->execute([], [self::requestJson()]);
        } finally {
            self::assertSame([], $command->requests);
        }
    }

    /** @param list<string> $args Invalid positional arguments */
    #[DataProvider('invalidArguments')]
    public function testInvalidArgumentPrintsUsageWithoutSending(array $args): void
    {
        $command = new AnalyticsTestBrowserEntryCommandSpy();

        $this->expectOutputString("Usage: test:analytics:browser-entry '<request JSON>'\n");
        self::assertSame(ExitCode::INVALID_ARGUMENT, $command->execute([], $args));
        self::assertSame([], $command->requests);
        self::assertSame([], $command->stderr);
    }

    /**
     * @param AppEnv $env Admitted environment
     * @param int $count Count returned by the daemon
     */
    #[DataProvider('successfulCounts')]
    public function testSuccessSendsTheRequestOnceAndPrintsOneCountLine(AppEnv $env, int $count): void
    {
        putenv(EnvConstants::APP_ENV->name . '=' . $env->value);
        $reply = CommandReplyDTO::ok('entry-check', ['count' => $count]);
        $command = new AnalyticsTestBrowserEntryCommandSpy(CommandChannelResult::replied($reply, self::ADDRESS));

        $this->expectOutputString("{\"count\":{$count}}\n");
        self::assertSame(ExitCode::SUCCESS, $command->execute([], [self::requestJson()]));
        self::assertSame([[CliCommands::ANALYTICS_TEST_BROWSER_ENTRY, self::REQUEST, null]], $command->requests);
        self::assertSame([], $command->stderr);
    }

    /**
     * @param CommandChannelResult $result Refusal or transport failure
     * @param string $message Expected stderr diagnostic
     */
    #[DataProvider('failedRoundTrips')]
    public function testRefusalOrChannelFailureUsesStandardError(CommandChannelResult $result, string $message): void
    {
        $command = new AnalyticsTestBrowserEntryCommandSpy($result);

        $this->expectOutputString('');
        self::assertSame(ExitCode::ERROR, $command->execute([], [self::requestJson()]));
        self::assertSame([$message], $command->stderr);
    }

    /** @param array<string, mixed> $payload Malformed successful reply */
    #[DataProvider('invalidReplies')]
    public function testMalformedSuccessPrintsOnlyADiagnostic(array $payload): void
    {
        $reply = CommandReplyDTO::ok('entry-check', $payload);
        $command = new AnalyticsTestBrowserEntryCommandSpy(CommandChannelResult::replied($reply, self::ADDRESS));

        $this->expectOutputString('');
        self::assertSame(ExitCode::ERROR, $command->execute([], [self::requestJson()]));
        self::assertSame(['Invalid analytics browser entry reply'], $command->stderr);
    }

    public function testConfigurationFailureReturnsItsOwnExitCode(): void
    {
        $command = new AnalyticsTestBrowserEntryCommandSpy(new EnvException('Missing COMMAND_PORT'));

        $this->expectOutputString('');
        self::assertSame(ExitCode::CONFIG_ERROR, $command->execute([], [self::requestJson()]));
        self::assertSame(['Invalid daemon command channel configuration'], $command->stderr);
    }

    protected function setUp(): void
    {
        $this->previousEnv = Hilos::$env;
        $this->previousAppEnv = getenv(EnvConstants::APP_ENV->name);
        putenv(EnvConstants::APP_ENV->name . '=' . AppEnv::TEST->value);
        Hilos::$env = new EnvAccessor();
    }

    protected function tearDown(): void
    {
        Hilos::$env = $this->previousEnv;
        $name = EnvConstants::APP_ENV->name;
        putenv($this->previousAppEnv === false ? $name : $name . '=' . $this->previousAppEnv);
    }

    /** @return string Valid positional argument with one repeated entry key */
    private static function requestJson(): string
    {
        return json_encode(self::REQUEST, JSON_THROW_ON_ERROR);
    }
}

/** Captures the channel invocation and stderr without opening a socket. */
final class AnalyticsTestBrowserEntryCommandSpy extends AnalyticsTestBrowserEntryCommand
{
    /** @var list<array{string, array<string, mixed>, ?float}> Captured wire calls */
    public array $requests = [];

    /** @var list<string> Captured standard error lines */
    public array $stderr = [];

    /** @param CommandChannelResult|EnvException|null $outcome Channel outcome, or null when no send is expected */
    public function __construct(private readonly CommandChannelResult|EnvException|null $outcome = null)
    {
    }

    /**
     * @param string $command Wire name chosen by the command
     * @param array<string, mixed> $payload Data sent to the daemon
     * @param ?float $waitSeconds Command's wait override, or null for the standard window
     * @return CommandChannelResult Configured outcome
     */
    protected function sendCommand(string $command, array $payload, ?float $waitSeconds = null): CommandChannelResult
    {
        $this->requests[] = [$command, $payload, $waitSeconds];
        if ($this->outcome instanceof EnvException) {
            throw $this->outcome;
        }

        return $this->outcome ?? throw new LogicException('Unexpected command-channel send');
    }

    /** @param string $text Diagnostic captured in place of a stream write */
    protected function writeToStandardError(string $text): void
    {
        $this->stderr[] = $text;
    }
}
