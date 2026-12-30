<?php

declare(strict_types=1);

namespace Hilos\Core\CLI\Commands;

use Hilos\Constants\CommandConstants;
use Hilos\Core\CLI\CliManager;
use Hilos\Core\CLI\Exception\CommandException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Command\TestOnlyCommandRegistry;

/**
 * Base for test-only CLI commands that use a running daemon's command channel.
 *
 * Inherits the environment check from {@see TestOnlyCommand} and uses
 * {@see CommandChannelClientTrait} to send a {@see CommandRequestDTO} and await the reply.
 * The daemon can answer directly or pass the command to the owning agent.
 *
 * The round-trip itself lives in the trait because operator commands need it too, and they
 * must not inherit the test-only refusal.
 */
abstract class AbstractCommandChannelTestCommand extends TestOnlyCommand
{
    use CommandChannelClientTrait {
        sendCommand as private sendChannelCommand;
    }

    /**
     * Declares daemon execution for commands answered locally or routed to an agent.
     *
     * @return CommandExecution Daemon execution site
     */
    final public function execution(): CommandExecution
    {
        return CommandExecution::daemon();
    }

    /**
     * Sends one command over the channel, refusing a name that does not carry the test-only prefix.
     *
     * This check covers every send in the family, including wire-only names absent from
     * {@see CliManager}. The socket uses the same prefix through {@see TestOnlyCommandRegistry}
     * to check the environment before either route.
     *
     * @param string $command Test-only command-channel wire name
     * @param array<string, mixed> $payload Request payload for the daemon or owning agent
     * @param ?float $waitSeconds Wait budget, or the standard caller window when null
     * @return CommandChannelResult Reply, or why none arrived
     * @throws CommandException When the command name does not carry the test-only prefix
     * @throws EnvException When command-channel settings are missing or invalid
     */
    protected function sendCommand(
        string $command,
        array $payload,
        ?float $waitSeconds = null,
    ): CommandChannelResult {
        if (!str_starts_with($command, CommandConstants::TEST_ONLY_PREFIX)) {
            throw new CommandException(
                "Command {$command} is sent by a test-only CLI command but is not named "
                . CommandConstants::TEST_ONLY_PREFIX . '*',
            );
        }

        return $this->sendChannelCommand($command, $payload, $waitSeconds);
    }
}
