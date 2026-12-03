<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Core\CLI\Commands;

use Hilos\Cluster\ClusterCommandConstants;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\ExitCode;
use Hilos\Core\CLI\Commands\ClusterTestLinkCutCommand;
use Hilos\Core\CLI\Commands\CommandChannelResult;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use PHPUnit\Framework\TestCase;

/** Covers the positional argument, request payload and CLI output for a link cut. */
final class ClusterTestLinkCutCommandTest extends TestCase
{
    private ?EnvAccessor $previousEnv = null;

    private string|false $previousAppEnv = false;

    /** Prepares an admitted test command environment. */
    protected function setUp(): void
    {
        $this->previousEnv = Hilos::$env;
        $this->previousAppEnv = getenv('APP_ENV');
        putenv('APP_ENV=test');
        Hilos::$env = new EnvAccessor();
    }

    /** Restores the process environment. */
    protected function tearDown(): void
    {
        Hilos::$env = $this->previousEnv;
        $this->previousAppEnv === false ? putenv('APP_ENV') : putenv('APP_ENV=' . $this->previousAppEnv);
    }

    /** A missing node argument stops the command before any round-trip. */
    public function testMissingNodeIsRefusedBeforeSending(): void
    {
        $command = new ClusterTestLinkCutCommandSpy();

        $this->expectOutputString("Error: the node argument is required\n");
        self::assertSame(ExitCode::ERROR, $command->execute([], []));
        self::assertNull($command->sentCommand);
    }

    /** A positional node becomes the request's nodeId and success prints the master's payload. */
    public function testSendsNodeIdAndPrintsTheScheduledCutAsJson(): void
    {
        $command = new ClusterTestLinkCutCommandSpy();
        $command->reply = CommandReplyDTO::ok('cid', [
            CommandConstants::FIELD_NODE_ID => 'm2',
            ClusterCommandConstants::FIELD_SESSION_ID => '0123456789abcdef',
        ]);

        $this->expectOutputString(<<<'JSON'
{
    "nodeId": "m2",
    "sessionId": "0123456789abcdef"
}

JSON);
        self::assertSame(ExitCode::SUCCESS, $command->execute([], ['m2']));
        self::assertSame(CliCommands::CLUSTER_TEST_LINK_CUT, $command->sentCommand);
        self::assertSame([CommandConstants::FIELD_NODE_ID => 'm2'], $command->sentPayload);
    }

    /** A refused cut exits with an error and relays the master's message on stderr. */
    public function testMasterRefusalIsRelayed(): void
    {
        $command = new ClusterTestLinkCutCommandSpy();
        $command->reply = CommandReplyDTO::error('cid', 'No working link to m2');

        $this->expectOutputString('');
        self::assertSame(ExitCode::ERROR, $command->execute([], ['m2']));
        self::assertSame('Refused: No working link to m2', $command->standardError);
    }
}

/** Captures the CLI request and stderr without opening a command connection. */
final class ClusterTestLinkCutCommandSpy extends ClusterTestLinkCutCommand
{
    public ?string $sentCommand = null;

    /** @var array<string, mixed> Payload captured from the CLI */
    public array $sentPayload = [];

    public ?CommandReplyDTO $reply = null;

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

        return CommandChannelResult::replied($this->reply ?? CommandReplyDTO::ok('cid'), '127.0.0.1:8094');
    }

    /** @param string $text Refusal text written to stderr */
    protected function writeToStandardError(string $text): void
    {
        $this->standardError .= $text;
    }
}
