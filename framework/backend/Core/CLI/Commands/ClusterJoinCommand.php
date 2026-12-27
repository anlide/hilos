<?php

declare(strict_types=1);

namespace Hilos\Core\CLI\Commands;

use Hilos\Cluster\Admission\NodeAdmissionResult;
use Hilos\Cluster\Admission\NodeWorkReadiness;
use Hilos\Cluster\ClusterCommandConstants;
use Hilos\Cluster\NodeName;
use Hilos\Cluster\NodeRole;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandChannelWindows;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\ExitCode;
use Hilos\Environment\Exception\EnvException;
use Hilos\Socket\Command\DTO\CommandReplyDTO;

/** Asks the current leader to admit a prepared node and report its readiness for work. */
class ClusterJoinCommand implements CommandInterface, DatabaseFreeCommand
{
    use CommandChannelClientTrait;

    /** @var list<string> This command takes no options */
    public const array OPTIONS = [];

    private const int PENDING_FIELD_COUNT = 2;
    private const int ACCEPTANCE_FIELD_COUNT = 7;

    /** @return string Command name */
    public function getName(): string
    {
        return CliCommands::CLUSTER_JOIN;
    }

    /** @return string Help-list description */
    public function getDescription(): string
    {
        return 'Admit a prepared cluster node and report work readiness';
    }

    /** @return string Operator help with the completion and retry conditions */
    public function getHelp(): string
    {
        $waitSeconds = (int)CommandChannelWindows::CALLER_WAIT_SECONDS;

        return <<<HELP
Command: {$this->getName()} <nodeId>

Description:
  Ask the current leader to admit a running node through any cluster node,
  including the target itself. Admission leaves votes and placement blocks unchanged.

Arguments:
  <nodeId>  Exact node identifier, with its original case

Usage:
  php cli.php {$this->getName()} s1
  Node East (s1): admitted start=S1 role=slave vote=no work=ready

Exit codes:
  0  admitted, already_admitted or rejoined with work=ready (stdout)
  1  accepted but not ready, pending, unknown or refused (stderr)
  2  missing, blank or extra node id, or an unexpected option
  3  missing or invalid daemon command channel configuration

Readiness:
  ready means the node can participate in placement with its declared capacity.
  A particular agent may still have no free slot. With waiting_placement_mode,
  placement_blocked or no_declared_capacity the node remains admitted.

Retry:
  The CLI waits up to {$waitSeconds} seconds for one reply. After pending or unknown,
  repeat the same command manually. Check nodeId and acceptedStart (start)
  against the target's current run. A repeat checks readiness again.
  After a refusal, correct the reported problem first. For unknown_node or
  node_offline, check the target node's log for a handshake reason.
HELP;
    }

    /** @return CommandExecution Leader-owned admission */
    public function execution(): CommandExecution
    {
        return CommandExecution::daemon();
    }

    /**
     * @param array<string, mixed> $options Parsed options (unused)
     * @param list<string> $args Positional node identifier
     * @return int Success only for an accepted run ready for placement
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

        return $this->printAdmissionResult($channel->reply, $nodeId);
    }

    /**
     * @param CommandReplyDTO $reply Reply correlated with this request
     * @param string $nodeId Requested node id
     * @return int Exit code for the admission and its work readiness
     */
    private function printAdmissionResult(CommandReplyDTO $reply, string $nodeId): int
    {
        $payload = $reply->payload;
        $message = $payload[CommandConstants::FIELD_MESSAGE] ?? null;
        if ($reply->status === CommandConstants::STATUS_ERROR
            && array_keys($payload) === [CommandConstants::FIELD_MESSAGE]
            && is_string($message)
            && trim($message) !== '') {
            return $this->printRefusal($reply);
        }

        if (!$reply->isOk() || ($payload[ClusterCommandConstants::FIELD_NODE_ID] ?? null) !== $nodeId) {
            return $this->printUnknownOutcome($nodeId);
        }

        $result = $payload[ClusterCommandConstants::FIELD_RESULT] ?? null;
        if ($result === NodeAdmissionResult::Pending->value && count($payload) === self::PENDING_FIELD_COUNT) {
            return $this->printToStandardError("Node {$nodeId}: admission pending. Repeat the same command.");
        }

        $name = $payload[ClusterCommandConstants::FIELD_NODE_NAME] ?? null;
        $role = $payload[ClusterCommandConstants::FIELD_NODE_ROLE] ?? null;
        $start = $payload[ClusterCommandConstants::FIELD_ACCEPTED_START] ?? null;
        $hasVote = $payload[ClusterCommandConstants::FIELD_HAS_VOTE] ?? null;
        $work = $payload[ClusterCommandConstants::FIELD_WORK_READINESS] ?? null;
        if (count($payload) !== self::ACCEPTANCE_FIELD_COUNT
            || !in_array($result, [
                NodeAdmissionResult::Admitted->value,
                NodeAdmissionResult::AlreadyAdmitted->value,
                NodeAdmissionResult::Rejoined->value,
            ], true)
            || !is_string($name) || trim($name) === ''
            || !is_string($role) || NodeRole::tryFrom($role) === null
            || !is_string($start) || trim($start) === ''
            || !is_bool($hasVote)
            || !is_string($work) || NodeWorkReadiness::tryFrom($work) === null) {
            return $this->printUnknownOutcome($nodeId);
        }

        $node = NodeName::label($nodeId, $name);
        $vote = $hasVote ? 'yes' : 'no';
        $line = "Node {$node}: {$result} start={$start} role={$role} vote={$vote} work={$work}";
        if ($work !== NodeWorkReadiness::Ready->value) {
            return $this->printToStandardError($line);
        }

        echo $line . "\n";

        return ExitCode::SUCCESS;
    }

    /**
     * @param string $nodeId Requested node id
     * @return int Exit code for an unconfirmed admission
     */
    private function printUnknownOutcome(string $nodeId): int
    {
        return $this->printToStandardError("Node {$nodeId}: admission outcome unknown");
    }
}
