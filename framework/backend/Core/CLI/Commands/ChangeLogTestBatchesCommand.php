<?php

declare(strict_types=1);

namespace Hilos\Core\CLI\Commands;

use Hilos\Constants\CliCommands;
use Hilos\Constants\ExitCode;
use Hilos\Core\CLI\Exception\CommandException;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReport;
use Hilos\Environment\Exception\EnvException;
use JsonException;

/**
 * ChangeLogTestBatchesCommand - print every change-log archive batch as the archive owner sees it (test-only).
 *
 * The read happens in the archive owner and not here: the batch rows are the archive owner's to hold.
 * This half rejects any arguments, asks the owner over the command channel, and prints the reply as
 * one JSON line. Test-only ({@see AbstractCommandChannelTestCommand}).
 */
class ChangeLogTestBatchesCommand extends AbstractCommandChannelTestCommand
{
    /** @var list<string> Option names this command reads, without the leading dashes */
    public const array OPTIONS = [];

    /**
     * Returns command name for CLI routing.
     *
     * @return string Command name (test:change-log:batches)
     */
    public function getName(): string
    {
        return CliCommands::CHANGE_LOG_TEST_BATCHES;
    }

    /**
     * Returns short command description for help listing.
     *
     * @return string One-line description
     */
    public function getDescription(): string
    {
        return 'Print every change-log archive batch as the archive owner sees it (test-only)';
    }

    /**
     * Returns full help text with usage and output example.
     *
     * @return string Multi-line help text
     */
    public function getHelp(): string
    {
        return <<<HELP
Command: test:change-log:batches

Description:
  Ask the running change-log archive owner for every archive batch and print the
  result as one JSON line, ordered by month ascending. Refuses on a
  production-like environment.

Usage:
  php cli.php test:change-log:batches

Output:
  {"batches":[{"month":"2026-08","state":"archived","protectedFromNight":false,"file":"2026-08.v1.jsonl.gz"}]}
HELP;
    }

    /**
     * Asks the archive owner for every batch and prints the JSON reply on one line.
     *
     * A reply that is ok without a batches list or that cannot be encoded as JSON is a broken
     * channel answer.
     *
     * @param array<string, mixed> $options Parsed options (none)
     * @param list<string> $args Positional arguments (none)
     * @return int Exit code (0 on success)
     * @throws CommandException When the command name is not registered as test-only
     */
    protected function run(array $options, array $args): int
    {
        if ($args !== []) {
            echo "Usage: test:change-log:batches\n";

            return ExitCode::INVALID_ARGUMENT;
        }

        try {
            $result = $this->sendCommand(CliCommands::CHANGE_LOG_TEST_BATCHES, []);
        } catch (EnvException $e) {
            echo "Error: {$e->getMessage()}\n";

            return ExitCode::CONFIG_ERROR;
        }

        if ($result->reply === null) {
            return $this->printChannelFailure($result, CliCommands::CHANGE_LOG_TEST_BATCHES);
        }

        if (!$result->reply->isOk()) {
            return $this->printRefusal($result->reply);
        }

        $batches = $result->reply->payload[ChangeLogBatchReport::batches] ?? null;
        if (!is_array($batches) || !array_is_list($batches)) {
            return self::missingReplyField();
        }

        try {
            echo json_encode($result->reply->payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        } catch (JsonException) {
            return self::missingReplyField();
        }

        return ExitCode::SUCCESS;
    }

    /**
     * @return int Exit code for an ok reply that cannot be printed
     */
    private static function missingReplyField(): int
    {
        echo "Command failed: the reply is missing a field\n";

        return ExitCode::ERROR;
    }
}
