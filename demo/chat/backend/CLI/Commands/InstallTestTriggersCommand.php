<?php

declare(strict_types=1);

namespace Demo\Chat\CLI\Commands;

use Hilos\Constants\ExitCode;
use Hilos\Core\CLI\Commands\CommandExecution;
use Hilos\Core\CLI\Commands\TestOnlyCommand;
use Hilos\Database\ChangeLog\JournalTriggerInstaller;
use Hilos\Database\DatabaseException;
use Hilos\Database\Exception\MigrationMarkedFailedException;
use Hilos\Database\Exception\MigrationNumberTakenTwiceException;
use Hilos\Database\Exception\MigrationSkippedBelowLevelException;
use Hilos\Database\Migration;
use Hilos\Environment\Exception\EnvException;
use Hilos\HilosException;

/** Installs the Chat stand's trigger catalog before the offline account seed writes through the ORM. */
final class InstallTestTriggersCommand extends TestOnlyCommand
{
    /** @return string Chat test command name */
    public function getName(): string
    {
        return 'test:chat:install-triggers';
    }

    /** @return CommandExecution Offline schema installation site */
    public function execution(): CommandExecution
    {
        return CommandExecution::cliOfflineWrite('installs the test catalog after the stand reset and before the daemon starts');
    }

    /** @return string Trigger preparation help listing */
    public function getDescription(): string
    {
        return 'Install the Chat test stand trigger catalog before seeding fixture accounts';
    }

    /** @return string Invocation for the Chat test stand */
    public function getHelp(): string
    {
        return 'Usage: php cli.php ' . $this->getName() . "\n" . $this->getDescription();
    }

    /**
     * @param array<string, mixed> $options Parsed options
     * @param list<string> $args Positional arguments
     * @return int Command exit code
     * @throws DatabaseException When the rollout or trigger installation fails
     * @throws HilosException When a migration receipt fails
     * @throws EnvException When the rollout holder cannot resolve its node
     * @throws MigrationMarkedFailedException When the next migration previously failed
     * @throws MigrationNumberTakenTwiceException When migrations share an index
     * @throws MigrationSkippedBelowLevelException When the applied track skips a migration
     */
    protected function run(array $options, array $args): int
    {
        if ($args !== []) {
            echo $this->getHelp() . "\n";
            return ExitCode::INVALID_ARGUMENT;
        }

        Migration::migrateUp(afterRollout: JournalTriggerInstaller::apply(...));
        return ExitCode::SUCCESS;
    }
}
