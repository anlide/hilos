<?php

declare(strict_types=1);

namespace Hilos\Core\CLI\Commands;

use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\ExitCode;
use Hilos\Core\Analytics\AnalyticsCommandConstants;
use Hilos\Core\Analytics\AnalyticsSessionlessRequestResult;
use Hilos\Core\Analytics\DTO\AnalyticsSessionlessRequestCommandData;
use Hilos\Core\CLI\Exception\CommandException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Environment\Exception\EnvException;
use JsonException;

/** Test-only CLI for the analytics section agent's comparison of a loaded HTTP request. */
class AnalyticsTestSessionlessRequestCommand extends AbstractCommandChannelTestCommand implements DatabaseFreeCommand
{
    private const string INVALID_REPLY = 'Invalid analytics sessionless request reply';

    /** @return string Command name */
    public function getName(): string
    {
        return CliCommands::ANALYTICS_TEST_SESSIONLESS_REQUEST;
    }

    /** @return string One-line description */
    public function getDescription(): string
    {
        return 'Compare a loaded sessionless HTTP request with an expected client address digest (test-only)';
    }

    /** @return string Help text with arguments, output and exit codes */
    public function getHelp(): string
    {
        return <<<HELP
Command: {$this->getName()} <probeId> <expectedIpSha256>

Description:
  Ask the live analytics section agent to compare a loaded sessionless HTTP request.
  Available in test, dev and local environments.

Arguments:
  <probeId>           Probe identifier (32 lowercase hex characters)
  <expectedIpSha256>  Probe-bound client address SHA-256 digest (64 lowercase hex characters)

Output:
  On success stdout contains one JSON line, for example {"result":"match"}.
  The result is absent, match, mismatch or duplicate. Only match satisfies the probe.
  Diagnostics go to stderr.

Exit codes:
  0  the daemon returned a recognized observation
  1  the command was refused, no reply arrived, or the reply was invalid
  2  the positional arguments are missing, extra or invalid, or an option is undeclared
  3  the command channel configuration is missing or invalid
HELP;
    }

    /**
     * @param array<string, mixed> $options Parsed options (unused)
     * @param list<string> $args Probe identifier and expected address digest
     * @return int Exit code for the observation or diagnostic
     * @throws CommandException When the command name does not carry the test-only prefix
     * @throws JsonException When the observation cannot be encoded
     */
    protected function run(array $options, array $args): int
    {
        if (count($args) !== 2) {
            $this->writeToStandardError("Usage: {$this->getName()} <probeId> <expectedIpSha256>");

            return ExitCode::INVALID_ARGUMENT;
        }

        try {
            $probe = AnalyticsSessionlessRequestCommandData::fromArray([
                AnalyticsCommandConstants::FIELD_PROBE_ID => $args[0],
                AnalyticsCommandConstants::FIELD_EXPECTED_IP_SHA256 => $args[1],
            ]);
        } catch (InvalidFormatException) {
            $this->writeToStandardError('Invalid probe id or expected address digest');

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

        $outcome = $payload[AnalyticsCommandConstants::FIELD_RESULT] ?? null;
        if (array_keys($payload) !== [AnalyticsCommandConstants::FIELD_RESULT]
            || !is_string($outcome)
            || AnalyticsSessionlessRequestResult::tryFrom($outcome) === null) {
            return $this->printToStandardError(self::INVALID_REPLY);
        }

        echo json_encode([AnalyticsCommandConstants::FIELD_RESULT => $outcome], JSON_THROW_ON_ERROR) . "\n";

        return ExitCode::SUCCESS;
    }
}
