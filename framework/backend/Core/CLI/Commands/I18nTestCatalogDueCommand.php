<?php

declare(strict_types=1);

namespace Hilos\Core\CLI\Commands;

use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\ExitCode;
use Hilos\Core\CLI\Exception\CommandException;
use Hilos\Environment\Exception\EnvException;
use Hilos\I18n\I18nTestCommandConstants;
use JsonException;

/** Test-only CLI that brings the catalog update agent's due moment to now. */
class I18nTestCatalogDueCommand extends AbstractCommandChannelTestCommand implements DatabaseFreeCommand
{
    private const string INVALID_REPLY = 'Invalid catalog due reply';

    /** @return string Command name */
    public function getName(): string
    {
        return CliCommands::I18N_TEST_CATALOG_DUE;
    }

    /** @return string One-line description */
    public function getDescription(): string
    {
        return 'Bring the catalog update due moment to now (test-only)';
    }

    /** @return string Help text with output and exit codes */
    public function getHelp(): string
    {
        return <<<HELP
Command: {$this->getName()}

Description:
  Ask the live catalog update agent to bring its due moment to now.
  A missing or future moment moves to now; one that has already arrived stays.
  The command does not start an update. Available in test, dev and local environments.

Output:
  On success stdout contains one JSON line with previousDueAt and nextDueAt
  in epoch milliseconds. previousDueAt is null when no due moment was set.
  Diagnostics go to stderr.

Exit codes:
  0  the daemon returned both due moments
  1  the command was refused, no reply arrived, or the reply was invalid
  2  an argument was given or an option is undeclared
  3  the command channel configuration is missing or invalid

Usage:
  php cli.php {$this->getName()}
HELP;
    }

    /**
     * Asks the catalog update agent to bring its due moment to now and prints both moments.
     *
     * @param array<string, mixed> $options Parsed options (unused)
     * @param list<string> $args Positional arguments; there are none
     * @return int Exit code for the due moments or diagnostic
     * @throws CommandException When the command name does not carry the test-only prefix
     * @throws JsonException When the due moments cannot be encoded
     */
    protected function run(array $options, array $args): int
    {
        if ($args !== []) {
            $this->writeToStandardError("Usage: {$this->getName()}");

            return ExitCode::INVALID_ARGUMENT;
        }

        try {
            $result = $this->sendCommand($this->getName(), []);
        } catch (EnvException) {
            $this->writeToStandardError('Missing or invalid daemon command channel configuration');

            return ExitCode::CONFIG_ERROR;
        }

        $reply = $result->reply;
        if ($reply === null) {
            return $this->printChannelFailure($result, $this->getName());
        }
        $payload = $reply->payload;
        if (!$reply->isOk()) {
            if ($reply->status !== CommandConstants::STATUS_ERROR
                || array_keys($payload) !== [CommandConstants::FIELD_MESSAGE]
                || !is_string($payload[CommandConstants::FIELD_MESSAGE])) {
                return $this->printToStandardError(self::INVALID_REPLY);
            }

            return $this->printRefusal($reply);
        }

        if (!$this->dueReplyAccepted($payload)) {
            return $this->printToStandardError(self::INVALID_REPLY);
        }

        echo json_encode([
            I18nTestCommandConstants::FIELD_PREVIOUS_DUE_AT => $payload[I18nTestCommandConstants::FIELD_PREVIOUS_DUE_AT],
            I18nTestCommandConstants::FIELD_NEXT_DUE_AT => $payload[I18nTestCommandConstants::FIELD_NEXT_DUE_AT],
        ], JSON_THROW_ON_ERROR) . "\n";

        return ExitCode::SUCCESS;
    }

    /**
     * @param array<string, mixed> $payload Ok reply payload returned by the catalog update agent
     * @return bool Whether both due keys are present with the contract types and order
     */
    private function dueReplyAccepted(array $payload): bool
    {
        if (array_keys($payload) !== [
            I18nTestCommandConstants::FIELD_PREVIOUS_DUE_AT,
            I18nTestCommandConstants::FIELD_NEXT_DUE_AT,
        ]) {
            return false;
        }

        $previousDueAt = $payload[I18nTestCommandConstants::FIELD_PREVIOUS_DUE_AT];
        $nextDueAt = $payload[I18nTestCommandConstants::FIELD_NEXT_DUE_AT];
        if (($previousDueAt !== null && !is_int($previousDueAt)) || !is_int($nextDueAt)) {
            return false;
        }

        return $previousDueAt === null || $nextDueAt <= $previousDueAt;
    }
}
