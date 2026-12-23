<?php

declare(strict_types=1);

namespace Hilos\Core\CLI\Commands;

use Hilos\Constants\AgentConstants;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\ExitCode;
use Hilos\Core\CLI\Exception\CommandException;
use Hilos\Environment\Exception\EnvException;

/**
 * ClusterTestAgentCancelCommand - Cancel one placement on the leader (HIL-2795)
 *
 * A test-only driver (extends {@see TestOnlyCommand} via
 * {@see AbstractCommandChannelTestCommand}, so it refuses on a production-like env) and the pair of
 * {@see ClusterTestAgentPlaceCommand}: it takes back a placement a scenario asked for, whether its
 * agent runs or still waits for room, through the cancellation the placement coordinator already has.
 *
 * What it exists for is a scenario that frees room or cleans up after itself without restarting the
 * stand: it names one agent, and everybody else's placements stay as they are. Unlike the placement
 * request, it has to be asked of the leader: any other node refuses and forwards nothing.
 *
 * Database-free by contract: it talks to nothing but the local command socket.
 */
class ClusterTestAgentCancelCommand extends AbstractCommandChannelTestCommand implements DatabaseFreeCommand
{
    /**
     * Returns command name for CLI routing.
     *
     * @return string Command name (test:cluster:agent:cancel)
     */
    public function getName(): string
    {
        return CliCommands::CLUSTER_TEST_AGENT_CANCEL;
    }

    /**
     * Returns short command description for help listing.
     *
     * @return string One-line description
     */
    public function getDescription(): string
    {
        return 'Cancel one agent placement on the leader (test-only)';
    }

    /**
     * Returns full help text with usage and examples.
     *
     * @return string Multi-line help text
     */
    public function getHelp(): string
    {
        return <<<HELP
Command: test:cluster:agent:cancel

Description:
  Cancel the placement of one agent, whether it runs on a node or still waits for one,
  and print the node it was taken off. Ask the leader: any other node refuses. Repeating
  the command for the same agent is safe. Omit the index for a singleton agent.
  Refuses on a production-like environment.

Usage:
  php cli.php test:cluster:agent:cancel <agentType> [<agentIndex>]

Examples:
  php cli.php test:cluster:agent:cancel hilos_probe_ballast 0
HELP;
    }

    /**
     * Sends the cancellation and prints the node the master read off the canceled placement.
     *
     * @param array<string, mixed> $options Parsed options (unused)
     * @param list<string> $args Positional args; the agent type, then an optional agent index
     * @return int Exit code (0 on success)
     * @throws CommandException When the command name is not registered as test-only
     */
    protected function run(array $options, array $args): int
    {
        // external-boundary: the harness's command line, checked two lines below
        $agentType = $args[0] ?? '';
        // external-boundary: the same command line; absent means a singleton agent
        $agentIndex = $args[1] ?? null;
        if ($agentType === '') {
            echo "Error: the agentType argument is required\n";
            return ExitCode::ERROR;
        }

        try {
            $result = $this->sendCommand(CliCommands::CLUSTER_TEST_AGENT_CANCEL, [
                CommandConstants::FIELD_AGENT_TYPE => $agentType,
                CommandConstants::FIELD_AGENT_INDEX => $agentIndex,
            ]);
        } catch (EnvException $e) {
            echo "Error: {$e->getMessage()}\n";
            return ExitCode::CONFIG_ERROR;
        }

        if ($result->reply === null) {
            return $this->printChannelFailure($result, CliCommands::CLUSTER_TEST_AGENT_CANCEL);
        }

        $reply = $result->reply;

        if (!$reply->isOk()) {
            return $this->printRefusal($reply);
        }

        $agentId = $agentIndex === null ? $agentType : $agentType . AgentConstants::ID_SEPARATOR . $agentIndex;
        $nodeId = $reply->payload[CommandConstants::FIELD_NODE_ID] ?? null;
        echo $nodeId === null
            ? "Canceled the placement of {$agentId}: no node held it\n"
            : "Canceled the placement of {$agentId} on {$nodeId}\n";

        return ExitCode::SUCCESS;
    }
}
