<?php

declare(strict_types=1);

namespace Hilos\Core\CLI\Commands;

use Hilos\Constants\CliCommands;
use Hilos\Constants\ExitCode;
use Hilos\Core\Analytics\AnalyticsCommandConstants;
use Hilos\Core\Analytics\DTO\AnalyticsBrowserEntryCommandData;
use Hilos\Core\CLI\Exception\CommandException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Environment\Exception\EnvException;

/** Count stored browser entries with the expected source through the live daemon. */
class AnalyticsTestBrowserEntryCommand extends AbstractCommandChannelTestCommand implements DatabaseFreeCommand
{
    public const array OPTIONS = [];

    /** @return string CLI and command-channel name */
    public function getName(): string
    {
        return CliCommands::ANALYTICS_TEST_BROWSER_ENTRY;
    }

    /** @return string One-line help description */
    public function getDescription(): string
    {
        return 'Count stored browser entries matching their expected source through the live daemon (test-only)';
    }

    /** @return string Help text for the JSON argument and result */
    public function getHelp(): string
    {
        $usage = $this->invocation();

        return <<<HELP
Command: {$this->getName()}

Description:
  Counts stored entries matching entryKeys and the exact expected source.
  Supply a JSON object with entryKeys, referrerDomain, utmSource, utmMedium,
  utmCampaign, utmTerm and utmContent. Use null for an absent source value.
  Available in test, dev and local environments. Prints one JSON line, {"count":N}.

Usage:
  php cli.php {$usage}
HELP;
    }

    /**
     * @param array<string, mixed> $options Parsed options (none)
     * @param list<string> $args One JSON request object
     * @return int Exit code (0 on success)
     * @throws CommandException If the command name lacks the test-only prefix
     */
    protected function run(array $options, array $args): int
    {
        if (count($args) !== 1) {
            return $this->printUsage();
        }

        try {
            $probe = AnalyticsBrowserEntryCommandData::fromJson($args[0]);
        } catch (InvalidFormatException) {
            return $this->printUsage();
        }

        try {
            $result = $this->sendCommand($this->getName(), $probe->toArray());
        } catch (EnvException) {
            $this->writeToStandardError('Invalid daemon command channel configuration');

            return ExitCode::CONFIG_ERROR;
        }

        if ($result->reply === null) {
            return $this->printChannelFailure($result, $this->getName());
        }
        if (!$result->reply->isOk()) {
            return $this->printRefusal($result->reply);
        }

        $count = $result->reply->payload[AnalyticsCommandConstants::FIELD_COUNT] ?? null;
        if (count($result->reply->payload) !== 1 || !is_int($count) || $count < 0 || $count > count(array_unique($probe->entryKeys))) {
            return $this->printToStandardError('Invalid analytics browser entry reply');
        }

        echo json_encode([AnalyticsCommandConstants::FIELD_COUNT => $count]) . "\n";

        return ExitCode::SUCCESS;
    }

    /** @return string Command invocation with its positional argument placeholder */
    private function invocation(): string
    {
        return "{$this->getName()} '<request JSON>'";
    }

    /** @return int Invalid argument exit code */
    private function printUsage(): int
    {
        echo "Usage: {$this->invocation()}\n";

        return ExitCode::INVALID_ARGUMENT;
    }
}
