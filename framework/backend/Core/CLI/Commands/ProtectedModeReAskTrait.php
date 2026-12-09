<?php

declare(strict_types=1);

namespace Hilos\Core\CLI\Commands;

use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandChannelWindows;
use Hilos\Environment\Exception\EnvException;
use Hilos\ProtectedMode\ProtectedModeCommandConstants;
use Hilos\ProtectedMode\ProtectedModeReAskVerdict;

/**
 * One state re-ask shared by the unrelated protected-mode operator commands.
 */
trait ProtectedModeReAskTrait
{
    use CommandChannelClientTrait;

    /**
     * @param string $command Drive command whose reply was lost
     * @param ?string $operation Operation the drive named, or null
     * @param list<string> $takenPhases Phases that mean the drive happened
     * @return ProtectedModeReAskOutcome Verdict plus the snapshot it was read from
     * @throws EnvException When daemon host/port env values are missing or invalid
     */
    protected function reAskProtectedMode(
        string $command,
        ?string $operation,
        array $takenPhases,
    ): ProtectedModeReAskOutcome {
        $snapshot = $this->protectedModeSnapshot();
        if ($snapshot === null) {
            return new ProtectedModeReAskOutcome(ProtectedModeReAskVerdict::UNKNOWN, [], $command);
        }

        return new ProtectedModeReAskOutcome(
            ProtectedModeReAskVerdict::read($snapshot, $operation, $takenPhases),
            $snapshot,
            $command,
        );
    }

    /**
     * @param CommandChannelResult $result Round-trip that lost its reply
     * @param string $command Command that went unanswered
     * @return int Exit code for an unconfirmed command
     * @throws EnvException When daemon host/port env values are missing or invalid
     */
    protected function reportUnconfirmedProtectedModeCommand(CommandChannelResult $result, string $command): int
    {
        $snapshot = $this->protectedModeSnapshot();
        $phase = $snapshot[ProtectedModeCommandConstants::FIELD_PHASE] ?? null;
        $operation = $snapshot[ProtectedModeCommandConstants::FIELD_OPERATION] ?? null;
        $observation = is_string($phase)
            ? " The node reports phase '{$phase}'" . (is_string($operation) ? " for '{$operation}'." : '.')
            : ' ' . CliCommands::PROTECTED_MODE_INSPECT . ' returned no phase.';

        return $this->printToStandardError(
            $this->channelFailureText($result, $command) . '. The maintenance mode may already have changed.'
            . $observation . ' Check the current maintenance state before trying again.',
        );
    }

    /**
     * @return ?array<string, mixed> Local status reported by the master
     * @throws EnvException When daemon host/port env values are missing or invalid
     */
    private function protectedModeSnapshot(): ?array
    {
        $reply = $this->sendCommand(CliCommands::PROTECTED_MODE_INSPECT, [], CommandChannelWindows::RE_ASK_WAIT_SECONDS)->reply;

        return $reply !== null && $reply->isOk() ? $reply->payload : null;
    }
}
