<?php

declare(strict_types=1);

namespace Hilos\Core\CLI\Commands;

use Hilos\Cluster\ClusterCommandConstants;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeResult;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandChannelWindows;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\ExitCode;
use Hilos\Environment\Exception\EnvException;
use Hilos\Socket\Command\DTO\CommandReplyDTO;

/** Asks the current cluster leader to block new placements on one node. */
class ClusterCordonCommand implements CommandInterface, DatabaseFreeCommand
{
    use CommandChannelClientTrait;

    /** @var list<string> This command takes no options */
    public const array OPTIONS = [];

    private const int FIRST_BLOCKED_REVISION = 1;

    private const array PLACEMENT_REPLY_FIELDS = [
        ClusterCommandConstants::FIELD_NODE_ID,
        ClusterCommandConstants::FIELD_RESULT,
        ClusterCommandConstants::FIELD_MODE,
        ClusterCommandConstants::FIELD_REVISION,
        ClusterCommandConstants::FIELD_CONFIRMED,
    ];

    /** @return string Command name */
    public function getName(): string
    {
        return CliCommands::CLUSTER_CORDON;
    }

    /** @return string Help-list description */
    public function getDescription(): string
    {
        return 'Block new placements on one cluster node';
    }

    /** @return string Operator help with arguments, output and exit codes */
    public function getHelp(): string
    {
        $waitSeconds = (int)CommandChannelWindows::CALLER_WAIT_SECONDS;

        return <<<HELP
Command: {$this->getName()} <nodeId>

Description:
  Ask the current cluster leader to block new placements on one node.
  Running work stays in place. The command uses the closed daemon command port.

Arguments:
  <nodeId>  Exact node identifier, with its original case

Output:
  On success stdout shows the confirmed block and its revision.
  Diagnostics go to stderr. The CLI waits up to {$waitSeconds} seconds.
  If the outcome is unknown and the block is still needed, repeat the same command.

Exit codes:
  0  the placement block is confirmed
  1  the daemon refused or the outcome could not be confirmed
  2  the node id is missing or blank, an extra argument or an option was supplied
  3  the daemon command channel configuration is missing or invalid

Usage:
  php cli.php {$this->getName()} s1
HELP;
    }

    /** @return CommandExecution Daemon-owned placement change */
    public function execution(): CommandExecution
    {
        return CommandExecution::daemon();
    }

    /**
     * @param array<string, mixed> $options Parsed options (unused)
     * @param list<string> $args Positional node identifier
     * @return int Exit code for the placement result or diagnostic
     */
    public function execute(array $options, array $args): int
    {
        if (count($args) !== 1 || ($nodeId = trim($args[0])) === '') {
            $this->writeToStandardError("Usage: php cli.php {$this->getName()} <nodeId>");

            return ExitCode::INVALID_ARGUMENT;
        }

        try {
            $channel = $this->sendCommand($this->getName(), [CommandConstants::FIELD_NODE_ID => $nodeId]);
        } catch (EnvException) {
            $this->writeToStandardError('Missing or invalid daemon command channel configuration');

            return ExitCode::CONFIG_ERROR;
        }

        if ($channel->reply === null) {
            $this->printChannelFailure($channel, $this->getName());

            return $this->printUnknownOutcome($nodeId);
        }

        return $this->printPlacementResult($channel->reply, $nodeId);
    }

    /**
     * @param CommandReplyDTO $reply Reply correlated with the command request
     * @param string $nodeId Requested node id
     * @return int Exit code for the reply
     */
    private function printPlacementResult(CommandReplyDTO $reply, string $nodeId): int
    {
        $payload = $reply->payload;
        $message = $payload[CommandConstants::FIELD_MESSAGE] ?? null;
        if ($reply->status === CommandConstants::STATUS_ERROR
            && array_keys($payload) === [CommandConstants::FIELD_MESSAGE]
            && is_string($message)
            && trim($message) !== '') {
            return $this->printRefusal($reply);
        }

        if (!$reply->isOk()
            || count($payload) !== count(self::PLACEMENT_REPLY_FIELDS)
            || array_diff(self::PLACEMENT_REPLY_FIELDS, array_keys($payload)) !== []
            || $payload[ClusterCommandConstants::FIELD_NODE_ID] !== $nodeId
            || $payload[ClusterCommandConstants::FIELD_RESULT] !== NodePlacementModeResult::Applied->value) {
            return $this->printUnknownOutcome($nodeId);
        }

        $confirmed = $payload[ClusterCommandConstants::FIELD_CONFIRMED];
        $mode = $payload[ClusterCommandConstants::FIELD_MODE];
        $revision = $payload[ClusterCommandConstants::FIELD_REVISION];
        if ($confirmed === false
            && in_array($mode, [null, NodePlacementMode::Open->value, NodePlacementMode::Blocked->value], true)
            && ($revision === null || (is_int($revision) && $revision >= 0))) {
            return $this->printToStandardError("Node {$nodeId}: placement block applied, placement mode unconfirmed");
        }

        if ($confirmed !== true
            || $mode !== NodePlacementMode::Blocked->value
            || !is_int($revision)
            || $revision < self::FIRST_BLOCKED_REVISION) {
            return $this->printUnknownOutcome($nodeId);
        }

        echo "Node {$nodeId}: placement blocked (revision {$revision})\n";

        return ExitCode::SUCCESS;
    }

    /**
     * @param string $nodeId Requested node id
     * @return int Exit code for an unknown outcome
     */
    private function printUnknownOutcome(string $nodeId): int
    {
        return $this->printToStandardError("Node {$nodeId}: placement outcome unknown");
    }
}
