<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Core\CLI\Commands;

use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\ExitCode;
use Hilos\Core\CLI\Commands\ClusterTestAgentCancelCommand;
use Hilos\Core\CLI\Commands\CommandChannelResult;
use Hilos\Core\CLI\Exception\TestOnlyCommandOnProductionException;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\TestOnlyCommandRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests the CLI half of test:cluster:agent:cancel.
 *
 * The CLI sends the agent's address to the master and prints the node its reply names. The
 * master's checks and the cancellation are covered by CommandClientAgentCancelTest.
 */
final class ClusterTestAgentCancelCommandTest extends TestCase
{
    private ?EnvAccessor $previousEnv = null;

    /** @var string|false APP_ENV the suite ran under, restored for the next case */
    private string|false $previousAppEnv = false;

    /** Prepares a non-production command environment. */
    protected function setUp(): void
    {
        $this->previousAppEnv = getenv('APP_ENV');
        $this->previousEnv = isset(Hilos::$env) ? Hilos::$env : null;
        putenv('APP_ENV=test');
        Hilos::$env = new EnvAccessor();
    }

    /** Restores the environment the next unit test will read. */
    protected function tearDown(): void
    {
        Hilos::$env = $this->previousEnv;
        $this->previousAppEnv === false ? putenv('APP_ENV') : putenv('APP_ENV=' . $this->previousAppEnv);
    }

    /** Confirms the registry name and terminal command name share the test-only prefix. */
    public function testTheNameIsTestOnly(): void
    {
        self::assertSame('test:cluster:agent:cancel', CliCommands::CLUSTER_TEST_AGENT_CANCEL);
        self::assertTrue(TestOnlyCommandRegistry::isTestOnly(CliCommands::CLUSTER_TEST_AGENT_CANCEL));
        self::assertSame(CliCommands::CLUSTER_TEST_AGENT_CANCEL, new ClusterTestAgentCancelCommand()->getName());
    }

    /** @return array<string, array{list<string>, ?string, ?string, string}> Arguments, index sent, node replied, line printed */
    public static function cancellations(): array
    {
        return [
            'indexed agent on a node' => [
                ['render', '7'], '7', 'node-b', "Canceled the placement of render:7 on node-b\n",
            ],
            'indexed agent still waiting' => [
                ['render', '7'], '7', null, "Canceled the placement of render:7: no node held it\n",
            ],
            'singleton agent' => [
                ['render'], null, 'node-b', "Canceled the placement of render on node-b\n",
            ],
        ];
    }

    /**
     * @param list<string> $args Positional arguments as the terminal hands them over
     * @param ?string $agentIndex Index the master receives
     * @param ?string $nodeId Node the master read off the canceled placement
     * @param string $printed Line the operator sees
     */
    #[DataProvider('cancellations')]
    public function testTheAddressIsSentAndTheNodeOfTheReplyIsPrinted(
        array $args,
        ?string $agentIndex,
        ?string $nodeId,
        string $printed,
    ): void {
        $command = new ClusterTestAgentCancelCommandSpy();
        $command->reply = CommandReplyDTO::ok('cid', [
            CommandConstants::FIELD_AGENT_TYPE => 'render',
            CommandConstants::FIELD_AGENT_INDEX => $agentIndex,
            CommandConstants::FIELD_NODE_ID => $nodeId,
        ]);

        $this->expectOutputString($printed);
        self::assertSame(ExitCode::SUCCESS, $command->execute([], $args));
        self::assertSame(CliCommands::CLUSTER_TEST_AGENT_CANCEL, $command->sentCommand);
        self::assertSame([
            CommandConstants::FIELD_AGENT_TYPE => 'render',
            CommandConstants::FIELD_AGENT_INDEX => $agentIndex,
        ], $command->sentPayload);
        self::assertSame('', $command->standardError);
    }

    /** Confirms the master refusal travels through the shared command-channel error printer. */
    public function testAMasterRefusalIsRelayed(): void
    {
        $command = new ClusterTestAgentCancelCommandSpy();
        $command->reply = CommandReplyDTO::error('cid', 'Not the leader');

        $this->expectOutputString('');
        self::assertSame(ExitCode::ERROR, $command->execute([], ['render', '7']));
        self::assertSame('Refused: Not the leader', trim($command->standardError));
    }

    /** @return array<string, array{list<string>}> Command lines that name no agent type */
    public static function argumentsWithoutAType(): array
    {
        return [
            'nothing' => [[]],
            'empty type' => [['', '7']],
        ];
    }

    /** @param list<string> $args Positional arguments without an agent type */
    #[DataProvider('argumentsWithoutAType')]
    public function testAMissingTypeIsRefusedBeforeSending(array $args): void
    {
        $command = new ClusterTestAgentCancelCommandSpy();

        $this->expectOutputString("Error: the agentType argument is required\n");
        self::assertSame(ExitCode::ERROR, $command->execute([], $args));
        self::assertNull($command->sentCommand);
    }

    /** Confirms TestOnlyCommand refuses before the command channel is called. */
    public function testTheCliProductionGateRefusesBeforeTheRoundTrip(): void
    {
        putenv('APP_ENV=prod');
        Hilos::$env = new EnvAccessor();
        $command = new ClusterTestAgentCancelCommandSpy();

        try {
            $command->execute([], ['render', '7']);
            self::fail('A production-like node must refuse the command');
        } catch (TestOnlyCommandOnProductionException) {
            self::assertNull($command->sentCommand);
        }
    }
}

/** Captures the command-channel exchange instead of opening a socket. */
final class ClusterTestAgentCancelCommandSpy extends ClusterTestAgentCancelCommand
{
    /** @var ?string Wire name sent, or null when the command was refused first */
    public ?string $sentCommand = null;

    /** @var ?array<string, mixed> Payload sent, or null when the command was refused first */
    public ?array $sentPayload = null;

    /** @var ?CommandReplyDTO Canned master reply */
    public ?CommandReplyDTO $reply = null;

    /** @var string Text sent to stderr by the shared refusal printer */
    public string $standardError = '';

    /**
     * Captures the request and returns a canned reply.
     *
     * @param string $command Command-channel wire name
     * @param array<string, mixed> $payload Request payload
     * @param ?float $waitSeconds Wait budget (ignored)
     * @return CommandChannelResult Canned reply
     */
    protected function sendCommand(string $command, array $payload, ?float $waitSeconds = null): CommandChannelResult
    {
        $this->sentCommand = $command;
        $this->sentPayload = $payload;

        return CommandChannelResult::replied($this->reply ?? CommandReplyDTO::ok('cid', $payload), '127.0.0.1:8094');
    }

    /** Captures stderr output instead of writing it during the suite. */
    protected function writeToStandardError(string $text): void
    {
        $this->standardError .= $text;
    }
}
