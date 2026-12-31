<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Core\CLI\Commands;

use Hilos\Cluster\Probe\ProbePageGate;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\ExitCode;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\CLI\Commands\ClusterTestPageGateCommand;
use Hilos\Core\CLI\Commands\CommandChannelResult;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ClusterTestPageGateCommandTest extends TestCase
{
    private const string TOKEN = 'stock-run';

    private ?EnvAccessor $previousEnv;
    private string|false $previousAppEnv;

    protected function setUp(): void
    {
        $this->previousEnv = Hilos::$env;
        $this->previousAppEnv = getenv('APP_ENV');
        putenv('APP_ENV=test');
        Hilos::$env = new EnvAccessor();
    }

    protected function tearDown(): void
    {
        Hilos::$env = $this->previousEnv;
        $this->previousAppEnv === false ? putenv('APP_ENV') : putenv('APP_ENV=' . $this->previousAppEnv);
    }

    public function testSendsLongAndShortFormsAndPrintsTheJsonReply(): void
    {
        $command = new ClusterTestPageGateCommandSpy();
        $hash = hash('sha256', 'test-browser-session');
        $this->expectOutputString(
            "{\"phase\":\"armed\",\"token\":\"stock-run\"}\n" . str_repeat("{\"phase\":\"released\",\"token\":\"stock-run\"}\n", 3),
        );

        self::assertSame(ExitCode::SUCCESS, $command->execute([], [
            'arm', self::TOKEN, $hash, 'stock-page', SignalTypeConstants::PAGE_SUBSCRIBE, 'source-node',
        ]));
        self::assertSame(CliCommands::CLUSTER_TEST_PAGE_GATE, $command->sentCommand);
        self::assertSame([
            ProbePageGate::FIELD_OPERATION => 'arm',
            ProbePageGate::FIELD_TOKEN => self::TOKEN,
            ProbePageGate::FIELD_SESSION_TOKEN_HASH => $hash,
            ProbePageGate::FIELD_PAGE => 'stock-page',
            ProbePageGate::FIELD_KIND => SignalTypeConstants::PAGE_SUBSCRIBE,
            CommandConstants::FIELD_NODE_ID => 'source-node',
        ], $command->sentPayload);

        $command->phase = 'released';
        foreach (['status', 'release', 'cancel'] as $operation) {
            self::assertSame(ExitCode::SUCCESS, $command->execute([], [$operation, self::TOKEN]));
            self::assertSame(CliCommands::CLUSTER_TEST_PAGE_GATE, $command->sentCommand);
            self::assertSame([ProbePageGate::FIELD_OPERATION => $operation, ProbePageGate::FIELD_TOKEN => self::TOKEN], $command->sentPayload);
        }
        self::assertSame('', $command->standardError);
    }

    /** @param list<string> $args Incorrect operator argument list */
    #[TestWith([[]])]
    #[TestWith([['arm', self::TOKEN]])]
    #[TestWith([['arm', self::TOKEN, 'hash', 'stock-page', SignalTypeConstants::PAGE_SUBSCRIBE, 'source-node', 'extra']])]
    #[TestWith([['release']])]
    #[TestWith([['status', self::TOKEN, 'extra']])]
    #[TestWith([['unknown', self::TOKEN]])]
    public function testInvalidArgumentListsPrintUsageWithoutOpeningTheChannel(array $args): void
    {
        $command = new ClusterTestPageGateCommandSpy();

        $this->expectOutputString('');
        self::assertSame(ExitCode::ERROR, $command->execute([], $args));
        self::assertSame(
            "Usage: php cli.php test:cluster:page:gate arm <token> <sessionTokenHash> <page> <kind> <nodeId>\n"
            . '       php cli.php test:cluster:page:gate <status|release|cancel> <token>',
            $command->standardError,
        );
        self::assertNull($command->sentCommand);
    }
}

/** Captures the CLI request and stderr without opening a command connection. */
final class ClusterTestPageGateCommandSpy extends ClusterTestPageGateCommand
{
    public ?string $sentCommand = null;

    /** @var array<string, mixed> Payload captured from the CLI */
    public array $sentPayload = [];

    public string $phase = 'armed';
    public string $standardError = '';

    /**
     * @param string $command Command-channel wire name
     * @param array<string, mixed> $payload Local gate request
     * @param ?float $waitSeconds Wait budget (unused)
     * @return CommandChannelResult Canned reply
     */
    protected function sendCommand(string $command, array $payload, ?float $waitSeconds = null): CommandChannelResult
    {
        $this->sentCommand = $command;
        $this->sentPayload = $payload;
        return CommandChannelResult::replied(CommandReplyDTO::ok('page-gate', [
            ProbePageGate::FIELD_PHASE => $this->phase,
            ProbePageGate::FIELD_TOKEN => $payload[ProbePageGate::FIELD_TOKEN],
        ]), 'test:1');
    }

    /** @param string $text Text written to stderr */
    protected function writeToStandardError(string $text): void
    {
        $this->standardError .= $text;
    }
}
