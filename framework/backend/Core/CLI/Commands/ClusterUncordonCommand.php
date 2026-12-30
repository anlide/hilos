<?php

declare(strict_types=1);

namespace Hilos\Core\CLI\Commands;

use Hilos\Cluster\Admission\NodeWorkReadiness;
use Hilos\Cluster\BrowserEntranceState;
use Hilos\Cluster\ClusterCommandConstants;
use Hilos\Cluster\Placement\NodeDrainReport;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeResult;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandChannelWindows;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\ExitCode;
use Hilos\Environment\Exception\EnvException;
use Hilos\Socket\Command\DTO\CommandReplyDTO;

/** Asks the current cluster leader to lift the placement block on one node. */
class ClusterUncordonCommand implements CommandInterface, DatabaseFreeCommand
{
    use CommandChannelClientTrait;

    /** @var list<string> Flags accepted by this command */
    public const array OPTIONS = [self::CANCEL_DRAIN_OPTION];

    /** @var string Consent flag name as recognized by the CLI parser */
    public const string CANCEL_DRAIN_OPTION = 'cancel-drain';

    private const array PLACEMENT_REPLY_FIELDS = [
        ClusterCommandConstants::FIELD_NODE_ID,
        ClusterCommandConstants::FIELD_RESULT,
        ClusterCommandConstants::FIELD_MODE,
        ClusterCommandConstants::FIELD_REVISION,
        ClusterCommandConstants::FIELD_CONFIRMED,
        ClusterCommandConstants::FIELD_DRAIN,
        ClusterCommandConstants::FIELD_WORK_READINESS,
        ClusterCommandConstants::FIELD_NODE_BROWSER_ENTRANCE,
    ];

    /** @return string Command name */
    public function getName(): string
    {
        return CliCommands::CLUSTER_UNCORDON;
    }

    /** @return string Help-list description */
    public function getDescription(): string
    {
        return 'Lift the placement block on one cluster node';
    }

    /** @return string Operator help with arguments, consent, readiness and exit codes */
    public function getHelp(): string
    {
        $waitSeconds = (int)CommandChannelWindows::CALLER_WAIT_SECONDS;

        return <<<HELP
Command: {$this->getName()} <nodeId> [--cancel-drain]

Description:
  Ask the current cluster leader to lift the placement block through the closed
  daemon command port of any cluster node, including in production.

Arguments:
  <nodeId>        Exact node identifier, with its original case
  --cancel-drain  Consent to end an unfinished drain or one whose record cannot be read.
                  Supply the flag without a value.

Usage:
  php cli.php {$this->getName()} s1
  Node s1: placement open (revision 8) drain=none work=ready browsers=open

Exit codes:
  0  placement is confirmed open and browsers=open or browsers=none (stdout)
  1  browser entrance still unavailable, refusal or unconfirmed outcome (stderr)
  2  missing, blank or extra node id, an unknown option or a flag with a value
  3  missing or invalid daemon command channel configuration

Readiness:
  browsers=none means the node has no browser entrance. A node with
  work=no_declared_capacity can still be open. The drain field reports none,
  complete, canceled by this command, or unknown if the record was not read.

Retry:
  The CLI waits up to {$waitSeconds} seconds for one reply. Repeat the command manually
  after an unknown outcome or while the browser entrance is unavailable. A repeat
  checks the current state again. Disconnecting leaves accepted work in progress.
HELP;
    }

    /** @return CommandExecution Daemon-owned placement change */
    public function execution(): CommandExecution
    {
        return CommandExecution::daemon();
    }

    /**
     * @param array<string, mixed> $options Parsed options, with true for the bare consent flag
     * @param list<string> $args Positional node identifier
     * @return int Exit code for the placement and browser entrance result
     */
    public function execute(array $options, array $args): int
    {
        if (count($args) !== 1 || ($nodeId = trim($args[0])) === '') {
            $this->writeToStandardError("Usage: php cli.php {$this->getName()} <nodeId> [--cancel-drain]");

            return ExitCode::INVALID_ARGUMENT;
        }

        $cancelDrain = array_key_exists(self::CANCEL_DRAIN_OPTION, $options);
        if ($cancelDrain && $options[self::CANCEL_DRAIN_OPTION] !== true) {
            $this->writeToStandardError('Use --cancel-drain without a value');

            return ExitCode::INVALID_ARGUMENT;
        }

        try {
            $channel = $this->sendCommand($this->getName(), [
                CommandConstants::FIELD_NODE_ID => $nodeId,
                ClusterCommandConstants::FIELD_CANCEL_DRAIN => $cancelDrain,
            ]);
        } catch (EnvException) {
            $this->writeToStandardError('Missing or invalid daemon command channel configuration');

            return ExitCode::CONFIG_ERROR;
        }

        if ($channel->reply === null) {
            $this->printChannelFailure($channel, $this->getName());

            return $this->printUnknownOutcome($nodeId);
        }

        return $this->printPlacementResult($channel->reply, $nodeId, $cancelDrain);
    }

    /**
     * @param CommandReplyDTO $reply Reply correlated with the command request
     * @param string $nodeId Requested node id
     * @param bool $cancelDrain Whether this request consented to ending a drain
     * @return int Exit code for the reply
     */
    private function printPlacementResult(CommandReplyDTO $reply, string $nodeId, bool $cancelDrain): int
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

        $drain = match ($payload[ClusterCommandConstants::FIELD_DRAIN]) {
            NodeDrainReport::NONE => NodeDrainReport::NONE,
            NodeDrainReport::COMPLETE => NodeDrainReport::COMPLETE,
            NodeDrainReport::IN_PROGRESS, NodeDrainReport::PARTIAL => $cancelDrain ? 'canceled' : null,
            null => $cancelDrain ? 'unknown' : null,
            default => null,
        };
        $work = $payload[ClusterCommandConstants::FIELD_WORK_READINESS];
        $entrance = $payload[ClusterCommandConstants::FIELD_NODE_BROWSER_ENTRANCE];
        $mode = $payload[ClusterCommandConstants::FIELD_MODE];
        $revision = $payload[ClusterCommandConstants::FIELD_REVISION];
        $confirmed = $payload[ClusterCommandConstants::FIELD_CONFIRMED];
        if ($drain === null
            || ($entrance !== null && (!is_string($entrance) || BrowserEntranceState::tryFrom($entrance) === null))
            || ($revision !== null && (!is_int($revision) || $revision < 0))) {
            return $this->printUnknownOutcome($nodeId);
        }

        if ($confirmed === false && $work === NodeWorkReadiness::WaitingPlacementMode->value
            && in_array($mode, [null, NodePlacementMode::Open->value, NodePlacementMode::Blocked->value], true)) {
            return $this->printToStandardError("Node {$nodeId}: placement block lifted, placement mode unconfirmed");
        }

        if ($confirmed !== true || $mode !== NodePlacementMode::Open->value || $revision === null
            || !in_array($work, [NodeWorkReadiness::Ready->value, NodeWorkReadiness::NoDeclaredCapacity->value], true)) {
            return $this->printUnknownOutcome($nodeId);
        }

        $browsers = $entrance ?? 'none';
        $line = "Node {$nodeId}: placement open (revision {$revision}) drain={$drain} work={$work} browsers={$browsers}";
        if ($entrance !== null && $entrance !== BrowserEntranceState::Open->value) {
            return $this->printToStandardError($line);
        }

        echo $line . "\n";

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
