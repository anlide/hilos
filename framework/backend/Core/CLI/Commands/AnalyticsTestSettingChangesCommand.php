<?php

declare(strict_types=1);

namespace Hilos\Core\CLI\Commands;

use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\ExitCode;
use Hilos\Core\Analytics\AnalyticsCommandConstants;
use Hilos\Core\Analytics\DTO\AnalyticsSettingChangesCommandData;
use Hilos\Core\CLI\Exception\CommandException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Environment\Exception\EnvException;
use JsonException;

/** Test-only CLI for the analytics section agent's count of loaded setting changes. */
class AnalyticsTestSettingChangesCommand extends AbstractCommandChannelTestCommand implements DatabaseFreeCommand
{
    private const string INVALID_REPLY = 'Invalid analytics setting changes reply';

    /** @return string Command name */
    public function getName(): string
    {
        return CliCommands::ANALYTICS_TEST_SETTING_CHANGES;
    }

    /** @return string One-line description */
    public function getDescription(): string
    {
        return 'Count loaded analytics changes for one test setting (test-only)';
    }

    /** @return string Help text with arguments, output and exit codes */
    public function getHelp(): string
    {
        return <<<HELP
Command: {$this->getName()} <settingKey>

Description:
  Ask the live analytics section agent to count loaded changes for one test setting.
  Available in test, dev and local environments.

Arguments:
  <settingKey>  Exact catalog key accepted by test:settings:write

Output:
  On success stdout contains one JSON line, for example {"count":0}.
  Diagnostics go to stderr.

Exit codes:
  0  the daemon returned a count
  1  the command was refused, no reply arrived, or the reply was invalid
  2  the positional argument is missing, extra or invalid, or an option is undeclared
  3  the command channel configuration is missing or invalid
HELP;
    }

    /**
     * @param array<string, mixed> $options Parsed options (unused)
     * @param list<string> $args Setting key
     * @return int Exit code for the count or diagnostic
     * @throws CommandException When the command name does not carry the test-only prefix
     * @throws JsonException When the count cannot be encoded
     */
    protected function run(array $options, array $args): int
    {
        if (count($args) !== 1) {
            $this->writeToStandardError("Usage: {$this->getName()} <settingKey>");

            return ExitCode::INVALID_ARGUMENT;
        }

        try {
            $probe = AnalyticsSettingChangesCommandData::fromArray([
                CommandConstants::FIELD_SETTING_KEY => $args[0],
            ]);
        } catch (InvalidFormatException) {
            $this->writeToStandardError('Invalid test setting key');

            return ExitCode::INVALID_ARGUMENT;
        }

        try {
            $result = $this->sendCommand($this->getName(), $probe->toArray());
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

        $count = $payload[AnalyticsCommandConstants::FIELD_COUNT] ?? null;
        if (array_keys($payload) !== [AnalyticsCommandConstants::FIELD_COUNT] || !is_int($count) || $count < 0) {
            return $this->printToStandardError(self::INVALID_REPLY);
        }

        echo json_encode([AnalyticsCommandConstants::FIELD_COUNT => $count], JSON_THROW_ON_ERROR) . "\n";

        return ExitCode::SUCCESS;
    }
}
