<?php

declare(strict_types=1);

namespace Hilos\Core\CLI\Commands;

use Hilos\Cluster\ClusterCommandConstants;
use Hilos\Cluster\Consensus\VoterChangeOutcome;
use Hilos\Cluster\Consensus\VoterChangeRefusal;
use Hilos\Cluster\Consensus\VoterChangeResult;
use Hilos\Cluster\Consensus\VoterPair;
use Hilos\Cluster\Consensus\VoterSetRecord;
use Hilos\Constants\CommandChannelWindows;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\ExitCode;
use Hilos\Constants\TimeConstants;
use Hilos\Environment\Exception\EnvException;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Utils\Helpers\RandomHelper;
use InvalidArgumentException;

/**
 * Shared base of the commands that give one master a vote and take one away.
 *
 * Asks the current leader for that change of the voter set and tells how it ended. The request is sent once per
 * run. When its answer is lost or leaves the end open, the command reads the change by its identifier, which
 * starts nothing. The identifier only has to be unlikely to repeat and is no secret, so it comes from the tolerant
 * {@see RandomHelper::hex()}, like the correlation id of the channel. Subclasses declare whether the named master
 * is to have a vote, their command identity and the words of every outcome.
 */
abstract class AbstractClusterVoteCommand implements CommandInterface, DatabaseFreeCommand
{
    use CommandChannelClientTrait;

    /** @var list<string> Options accepted by this command */
    public const array OPTIONS = [self::CHANGE_OPTION];

    /** @var string Option that names the change an earlier run asked for */
    public const string CHANGE_OPTION = 'change';

    /** @var float Seconds all readings of a lost or open outcome take together; the help of each command names them */
    protected const float RECHECK_TOTAL_SECONDS = 30.0;

    /** @var string Between the voter set number a change starts from and its identifier */
    private const string CHANGE_SEPARATOR = '-';

    private const int CHANGE_ID_BYTES = 8;

    private const float RECHECK_PAUSE_SECONDS = 1.0;

    /** @var string Node ids the repeat line prints without shell quotes */
    private const string UNQUOTED_NODE_ID_PATTERN = '/\A[\p{L}\p{N}._:-]+\z/u';

    private const array REPLY_FIELDS = [
        ClusterCommandConstants::FIELD_NODE_ID,
        ClusterCommandConstants::FIELD_RESULT,
        ClusterCommandConstants::FIELD_VOTER_SET,
        ClusterCommandConstants::FIELD_QUORUM_SIZE,
    ];

    /** @return CommandExecution Leader-owned change of the voter set */
    public function execution(): CommandExecution
    {
        return CommandExecution::daemon();
    }

    /**
     * @param array<string, mixed> $options Parsed options, with the change of an earlier run if it is repeated
     * @param list<string> $args Positional node identifier
     * @return int Success only for a voter set of the leader that has the named master as asked for
     */
    public function execute(array $options, array $args): int
    {
        if (count($args) !== 1 || ($nodeId = trim($args[0])) === '') {
            $this->writeToStandardError("Usage: php cli.php {$this->getName()} <nodeId> [--change=<number>-<identifier>]");

            return ExitCode::INVALID_ARGUMENT;
        }

        $change = null;
        if (array_key_exists(self::CHANGE_OPTION, $options)) {
            $change = self::parseChange($options[self::CHANGE_OPTION]);
            if ($change === null) {
                $this->writeToStandardError('Use --change=<number>-<identifier> as an earlier run printed it');

                return ExitCode::INVALID_ARGUMENT;
            }
        }

        try {
            return $change === null ? $this->startChange($nodeId) : $this->requestChange($nodeId, $change[0], $change[1], repeated: true);
        } catch (EnvException) {
            $this->writeToStandardError('Missing or invalid daemon command channel configuration');

            return ExitCode::CONFIG_ERROR;
        }
    }

    /**
     * Waits between two readings of one change.
     *
     * @param float $seconds Seconds to wait
     */
    protected function pauseBeforeReading(float $seconds): void
    {
        usleep((int)($seconds * TimeConstants::US_PER_SECOND));
    }

    /** @return bool True to give the named master a vote, false to take its vote away */
    abstract protected function targetVote(): bool;

    /** @return string What was not asked for because the voter set could not be read */
    abstract protected function unrequestedText(): string;

    /** @return string Outcome of an accepted change */
    abstract protected function doneText(): string;

    /** @return string Outcome of a change that was not started */
    abstract protected function undoneText(): string;

    /** @return string Outcome for a master that is as asked for without this change */
    abstract protected function needlessText(): string;

    /** @return string Outcome of a change that could not be read */
    abstract protected function unknownText(): string;

    /** @return string How the accepted voter set differs from what was asked for; its number and voters follow */
    abstract protected function mismatchText(): string;

    /**
     * @param mixed $value Option value, or true for the option without one
     * @return ?array{int, string} Voter set number the change starts from and its identifier, null for another form
     */
    private static function parseChange(mixed $value): ?array
    {
        if (!is_string($value) || !str_contains($value, self::CHANGE_SEPARATOR)) {
            return null;
        }

        [$number, $changeId] = explode(self::CHANGE_SEPARATOR, $value, 2);
        if ((string)(int)$number !== $number || (int)$number < VoterSetRecord::FIRST_RECORD_NUMBER
            || preg_match(ClusterCommandConstants::CHANGE_ID_PATTERN, $changeId) !== 1) {
            return null;
        }

        return [(int)$number, $changeId];
    }

    /**
     * @param string $nodeId Master named by the operator
     * @param ?int $number Voter set number the change starts from, null while it is not chosen
     * @param string $changeId Identifier of the change
     * @return array<string, mixed> Payload of the request for a change or of its reading
     */
    private static function request(string $nodeId, ?int $number, string $changeId): array
    {
        return [
            CommandConstants::FIELD_NODE_ID => $nodeId,
            ClusterCommandConstants::FIELD_VOTER_SET_NUMBER => $number,
            ClusterCommandConstants::FIELD_CHANGE_ID => $changeId,
        ];
    }

    /**
     * @param CommandChannelResult $channel End of one round-trip
     * @return ?CommandReplyDTO Refusal with its reason, or null for any other end
     */
    private static function refusal(CommandChannelResult $channel): ?CommandReplyDTO
    {
        $reply = $channel->reply;
        $message = $reply?->payload[CommandConstants::FIELD_MESSAGE] ?? null;

        return $reply?->status === CommandConstants::STATUS_ERROR
            && array_keys($reply->payload) === [CommandConstants::FIELD_MESSAGE]
            && is_string($message)
            && trim($message) !== '' ? $reply : null;
    }

    /**
     * @param VoterSetRecord $record Accepted voter set
     * @param string $nodeId Master to look for
     * @return bool Whether the voter set holds its name
     */
    private static function hasVoter(VoterSetRecord $record, string $nodeId): bool
    {
        return in_array($nodeId, array_column($record->voters, VoterPair::FIELD_NODE_ID), true);
    }

    /**
     * @param VoterSetRecord $record Accepted voter set
     * @return string Its number, voters and majority
     */
    private static function describe(VoterSetRecord $record): string
    {
        $voters = implode(', ', array_column($record->voters, VoterPair::FIELD_NODE_ID));

        return "{$record->number}: {$voters} (majority {$record->quorumSize()})";
    }

    /** @return VoterChangeRefusal Refusal that finds the named master as asked for already */
    private function needlessRefusal(): VoterChangeRefusal
    {
        return $this->targetVote() ? VoterChangeRefusal::AlreadyVoter : VoterChangeRefusal::NotVoter;
    }

    /**
     * Reads an answer that names the accepted voter set and agrees with the request and with itself.
     *
     * @param string $command Vote command that was sent
     * @param CommandChannelResult $channel End of its round-trip
     * @param string $nodeId Master named in the request
     * @param ?int $number Voter set number named in the request
     * @param string $changeId Identifier named in the request
     * @param bool $repeated Whether the identifier came from an earlier run, and so could belong to a change for another master
     * @return ?VoterChangeOutcome Answer of the leader, null when it did not arrive, leaves the end open or cannot be relied on
     */
    private function readAnswer(
        string $command, CommandChannelResult $channel, string $nodeId, ?int $number, string $changeId, bool $repeated,
    ): ?VoterChangeOutcome {
        $payload = $channel->reply?->isOk() === true ? $channel->reply->payload : [];
        if (count($payload) !== count(self::REPLY_FIELDS)
            || array_diff(self::REPLY_FIELDS, array_keys($payload)) !== []
            || $payload[ClusterCommandConstants::FIELD_NODE_ID] !== $nodeId
            || !is_array($payload[ClusterCommandConstants::FIELD_VOTER_SET])) {
            return null;
        }

        try {
            $record = VoterSetRecord::fromArray($payload[ClusterCommandConstants::FIELD_VOTER_SET]);
        } catch (InvalidArgumentException) {
            return null;
        }
        if ($payload[ClusterCommandConstants::FIELD_QUORUM_SIZE] !== $record->quorumSize()) {
            return null;
        }

        $result = $payload[ClusterCommandConstants::FIELD_RESULT];
        $carriesChange = $record->changeId === $changeId;
        $isAsAsked = self::hasVoter($record, $nodeId) === $this->targetVote();
        if ($result === VoterChangeResult::Accepted->value) {
            return $carriesChange && ($repeated || $isAsAsked)
                ? VoterChangeOutcome::of(VoterChangeResult::Accepted, $record) : null;
        }
        if ($command === $this->getName()) {
            $needless = $this->needlessRefusal();

            return $result === $needless->value && $isAsAsked
                ? VoterChangeOutcome::of(VoterChangeResult::Refused, $record, $needless) : null;
        }

        return match (true) {
            $carriesChange => null,
            $result === VoterChangeResult::NotStarted->value && ($number === null || $record->number === $number) =>
                VoterChangeOutcome::of(VoterChangeResult::NotStarted, $record),
            $result === VoterChangeRefusal::StaleNumber->value && $number !== null && $record->number !== $number =>
                VoterChangeOutcome::of(VoterChangeResult::Refused, $record, VoterChangeRefusal::StaleNumber),
            default => null,
        };
    }

    /**
     * Reads the current voter set and asks for the change under an identifier of its own.
     *
     * @param string $nodeId Master named by the operator
     * @return int Exit code of the command
     * @throws EnvException When the daemon host or port setting is missing or invalid
     */
    private function startChange(string $nodeId): int
    {
        $changeId = RandomHelper::hex(self::CHANGE_ID_BYTES);
        $command = ClusterCommandConstants::VOTE_STATUS_COMMAND;
        $channel = $this->sendCommand($command, self::request($nodeId, null, $changeId));
        $refusal = self::refusal($channel);
        if ($refusal !== null) {
            return $this->printRefusal($refusal);
        }

        $current = $this->readAnswer($command, $channel, $nodeId, null, $changeId, repeated: false);
        if ($current?->result !== VoterChangeResult::NotStarted) {
            if ($channel->reply === null) {
                $this->printChannelFailure($channel, $command);
            }

            return $this->printToStandardError("Node {$nodeId}: the voter set could not be read, {$this->unrequestedText()}");
        }

        return $this->requestChange($nodeId, $current->record->number, $changeId, repeated: false);
    }

    /**
     * Sends the request once, reads a lost or open outcome, and prints how the change ended.
     *
     * @param string $nodeId Master named by the operator
     * @param int $number Voter set number the change starts from
     * @param string $changeId Identifier of the change
     * @param bool $repeated Whether an earlier run has asked for this change already
     * @return int Exit code of the command
     * @throws EnvException When the daemon host or port setting is missing or invalid
     */
    private function requestChange(string $nodeId, int $number, string $changeId, bool $repeated): int
    {
        $command = $this->getName();
        $channel = $this->sendCommand($command, self::request($nodeId, $number, $changeId));
        $refusal = self::refusal($channel);
        // A refusal of the first request is final. Refusing a repeat says nothing of the request before it.
        if ($refusal !== null && !$repeated) {
            return $this->printRefusal($refusal);
        }

        $answer = $this->readAnswer($command, $channel, $nodeId, $number, $changeId, $repeated)
            ?? $this->readOutcome($nodeId, $number, $changeId, $repeated);
        if ($answer === null) {
            if ($refusal !== null) {
                $this->printRefusal($refusal);
            } elseif ($channel->reply === null) {
                $this->printChannelFailure($channel, $command);
            }
            $this->writeToStandardError("Node {$nodeId}: {$this->unknownText()}");

            return $this->printRepeatLine($nodeId, $number, $changeId);
        }

        $voterSet = self::describe($answer->record);
        $needless = "Node {$nodeId}: {$this->needlessText()}. Voter set {$voterSet}";
        if ($answer->refusal === $this->needlessRefusal()) {
            return $this->printSuccess($needless);
        }
        if ($answer->refusal === VoterChangeRefusal::StaleNumber) {
            return $this->printToStandardError("Node {$nodeId}: the voter set has changed since this command. Voter set {$voterSet}");
        }
        if ($answer->result === VoterChangeResult::NotStarted) {
            if ($refusal !== null) {
                return $this->printRefusal($refusal);
            }
            // A removal finds its reason in the voter set: the name is not there. A grant does not: a name that is there can have a former file.
            if (!$this->targetVote() && !self::hasVoter($answer->record, $nodeId)) {
                return $this->printSuccess($needless);
            }
            $this->writeToStandardError("Node {$nodeId}: {$this->undoneText()}. Voter set {$voterSet}."
                . ' The reason did not reach this command, repeat it to see the reason.');

            return $this->printRepeatLine($nodeId, $number, $changeId);
        }
        if (!$repeated) {
            return $this->printSuccess("Node {$nodeId}: {$this->doneText()}. Voter set {$voterSet}");
        }

        $accepted = "Node {$nodeId}: change {$number}" . self::CHANGE_SEPARATOR . "{$changeId} is accepted";

        return self::hasVoter($answer->record, $nodeId) === $this->targetVote()
            ? $this->printSuccess("{$accepted}. Voter set {$voterSet}")
            : $this->printToStandardError("{$accepted}, but {$this->mismatchText()} voter set {$voterSet}");
    }

    /**
     * Reads how the change stands until the leader gives an end of it or the time is out. It starts nothing.
     *
     * One answer that the change is not there decides nothing: the request and the first reading could have
     * waited for the same busy master, so the request may be carried out right after that reading.
     *
     * @param string $nodeId Master named by the operator
     * @param int $number Voter set number the change starts from
     * @param string $changeId Identifier of the change
     * @param bool $repeated Whether an earlier run has asked for this change already
     * @return ?VoterChangeOutcome Accepted, not there twice in a row, or a voter set that has moved on; null when the time is out
     * @throws EnvException When the daemon host or port setting is missing or invalid
     */
    private function readOutcome(string $nodeId, int $number, string $changeId, bool $repeated): ?VoterChangeOutcome
    {
        $command = ClusterCommandConstants::VOTE_STATUS_COMMAND;
        $deadline = $this->commandChannelSeconds() + self::RECHECK_TOTAL_SECONDS;
        $wasNotStarted = false;
        while (($left = $deadline - $this->commandChannelSeconds()) > 0.0) {
            $channel = $this->sendCommand(
                $command, self::request($nodeId, $number, $changeId), min($left, CommandChannelWindows::CALLER_WAIT_SECONDS),
            );
            $answer = $this->readAnswer($command, $channel, $nodeId, $number, $changeId, $repeated);
            $isNotStarted = $answer?->result === VoterChangeResult::NotStarted;
            if ($answer !== null && (!$isNotStarted || $wasNotStarted)) {
                return $answer;
            }
            $wasNotStarted = $isNotStarted;
            $this->pauseBeforeReading(max(0.0, min(self::RECHECK_PAUSE_SECONDS, $deadline - $this->commandChannelSeconds())));
        }

        return null;
    }

    /**
     * @param string $text Result of the command, without its line break
     * @return int Exit code of a success
     */
    private function printSuccess(string $text): int
    {
        echo $text . "\n";

        return ExitCode::SUCCESS;
    }

    /**
     * @param string $nodeId Master named by the operator
     * @param int $number Voter set number the change starts from
     * @param string $changeId Identifier of the change
     * @return int Exit code of a change that is not confirmed
     */
    private function printRepeatLine(string $nodeId, int $number, string $changeId): int
    {
        $argument = preg_match(self::UNQUOTED_NODE_ID_PATTERN, $nodeId) === 1 ? $nodeId : "'" . str_replace("'", "'\\''", $nodeId) . "'";

        return $this->printToStandardError("To check or finish this change: php cli.php {$this->getName()} {$argument}"
            . ' --' . self::CHANGE_OPTION . "={$number}" . self::CHANGE_SEPARATOR . $changeId);
    }
}
