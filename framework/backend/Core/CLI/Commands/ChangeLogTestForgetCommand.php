<?php

declare(strict_types=1);

namespace Hilos\Core\CLI\Commands;

use Hilos\Constants\CliCommands;
use Hilos\Constants\ExitCode;
use Hilos\Core\CLI\Exception\CommandException;
use Hilos\Database\ChangeLog\ChangeLogForgetCommandData;
use Hilos\Environment\Exception\EnvException;

/** Asks the archive owner to forget a past change log month on a test installation. */
class ChangeLogTestForgetCommand extends AbstractCommandChannelTestCommand
{
    /** @var list<string> Option names this command reads, without leading dashes */
    public const array OPTIONS = [];

    /** @return string Command name for CLI routing */
    public function getName(): string
    {
        return CliCommands::CHANGE_LOG_TEST_FORGET;
    }

    /** @return string One-line help description */
    public function getDescription(): string
    {
        return 'Forget one past month of the change log archive and journal (test-only)';
    }

    /** @return string Full help text with usage and output */
    public function getHelp(): string
    {
        return <<<'HELP'
Command: test:change-log:forget <YYYY-MM>

Description:
  Ask the running change log archive owner to delete the journal rows, archive
  files and batch for one past UTC month on a test installation.

Usage:
  php cli.php test:change-log:forget 2026-08

Output:
  Forgot 2026-08: 4 entries, 2 files, batch removed
HELP;
    }

    /**
     * @param array<string, mixed> $options Parsed options (none)
     * @param list<string> $args Positional month argument
     * @return int CLI exit code
     * @throws CommandException When the command name is not registered as test-only
     */
    protected function run(array $options, array $args): int
    {
        if (count($args) !== 1) {
            echo "Usage: test:change-log:forget <YYYY-MM>\n";

            return ExitCode::INVALID_ARGUMENT;
        }

        try {
            $result = $this->sendCommand(
                CliCommands::CHANGE_LOG_TEST_FORGET,
                new ChangeLogForgetCommandData($args[0])->toArray(),
            );
        } catch (EnvException $failure) {
            echo "Error: {$failure->getMessage()}\n";

            return ExitCode::CONFIG_ERROR;
        }

        if ($result->reply === null) {
            return $this->printChannelFailure($result, CliCommands::CHANGE_LOG_TEST_FORGET);
        }
        if (!$result->reply->isOk()) {
            return $this->printRefusal($result->reply);
        }

        $payload = $result->reply->payload;
        $month = $payload[ChangeLogForgetCommandData::month] ?? null;
        $entries = $payload[ChangeLogForgetCommandData::entries] ?? null;
        $files = $payload[ChangeLogForgetCommandData::files] ?? null;
        $batch = $payload[ChangeLogForgetCommandData::batch] ?? null;
        if (!is_string($month) || !is_int($entries) || !is_int($files) || !is_bool($batch)) {
            return $this->printToStandardError('Command failed: the reply is missing a field');
        }

        $batchStatus = $batch ? 'removed' : 'absent';
        echo "Forgot {$month}: {$entries} entries, {$files} files, batch {$batchStatus}\n";

        return ExitCode::SUCCESS;
    }
}
