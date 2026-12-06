<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Core\CLI\Commands;

use Hilos\Cluster\Probe\DTO\ProbePingSignalData;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\ExitCode;
use Hilos\Core\CLI\Commands\ClusterTestSignalSendCommand;
use Hilos\Core\CLI\Commands\CommandChannelResult;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ClusterTestSignalSendCommandTest extends TestCase
{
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

    /**
     * @param list<string> $args Ping arguments with or without a hold time
     * @param int $holdMs Expected numeric hold time
     */
    #[TestWith([['1', 's1-cut', '125'], 125])]
    #[TestWith([['1', 's1-cut'], 0])]
    public function testSendsThePingArgumentsAndPrintsTheReply(array $args, int $holdMs): void
    {
        $command = new ClusterTestSignalSendCommandSpy();

        $this->expectOutputString("sent s1-cut\n");
        self::assertSame(ExitCode::SUCCESS, $command->execute([], $args));
        self::assertSame(CliCommands::CLUSTER_TEST_SIGNAL_SEND, $command->sentCommand);
        self::assertSame([
            ProbePingSignalData::index => '1',
            ProbePingSignalData::token => 's1-cut',
            ProbePingSignalData::holdMs => $holdMs,
        ], $command->sentPayload);
        self::assertSame('', $command->standardError);
    }

    public function testMissingArgumentsPrintUsageWithoutSending(): void
    {
        $command = new ClusterTestSignalSendCommandSpy();

        $this->expectOutputString('');
        self::assertSame(ExitCode::ERROR, $command->execute([], []));
        self::assertSame('Usage: php cli.php test:cluster:signal:send <index> <token> [holdMs]', $command->standardError);
        self::assertNull($command->sentCommand);
    }
}

/** Captures the CLI request and stderr without opening a command connection. */
final class ClusterTestSignalSendCommandSpy extends ClusterTestSignalSendCommand
{
    public ?string $sentCommand = null;

    /** @var array<string, mixed> Payload captured from the CLI */
    public array $sentPayload = [];

    public string $standardError = '';

    /**
     * @param string $command Command-channel wire name
     * @param array<string, mixed> $payload Request payload
     * @param ?float $waitSeconds Wait budget (unused)
     * @return CommandChannelResult Canned reply
     */
    protected function sendCommand(string $command, array $payload, ?float $waitSeconds = null): CommandChannelResult
    {
        $this->sentCommand = $command;
        $this->sentPayload = $payload;

        return CommandChannelResult::replied(CommandReplyDTO::ok('cid', [CommandConstants::FIELD_MESSAGE => 'sent s1-cut']), 'test:1');
    }

    /** @param string $text Text written to stderr */
    protected function writeToStandardError(string $text): void
    {
        $this->standardError .= $text;
    }
}
