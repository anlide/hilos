<?php

declare(strict_types=1);

namespace Hilos\Core\CLI\Commands;

use Hilos\Constants\CliCommands;
use Hilos\Constants\ExitCode;
use Hilos\Core\Agent\Hilos\AbstractHilosIndexAgent;
use Hilos\Environment\Exception\EnvException;
use Hilos\ProtectedMode\ProtectedModeCommandConstants;

/**
 * MaintenanceEnableCommand - close the system to visitors with the manual maintenance screen.
 *
 * An operator command that enters manual maintenance mode without a browser initiator.
 * The system immediately closes to visitors and enters the verification window.
 *
 * Answered by {@see AbstractHilosIndexAgent} over the command channel; database-free,
 * because the CLI process only sends a request to the daemon.
 */
class MaintenanceEnableCommand implements CommandInterface, DatabaseFreeCommand
{
    use ProtectedModeReAskTrait;

    /**
     * Returns command name for CLI routing.
     *
     * @return string Command name (maintenance:enable)
     */
    public function getName(): string
    {
        return CliCommands::MAINTENANCE_ENABLE;
    }

    /**
     * Declares the rule: the daemon does the work and this process only initiates it and prints.
     *
     * @return CommandExecution Where this command's work happens
     */
    public function execution(): CommandExecution
    {
        return CommandExecution::daemon();
    }

    /**
     * Returns short command description for help listing.
     *
     * @return string One-line description
     */
    public function getDescription(): string
    {
        return 'Close the system to visitors with the manual maintenance screen';
    }

    /**
     * Returns full help text with usage and examples.
     *
     * @return string Multi-line help text
     */
    public function getHelp(): string
    {
        $pass = CliCommands::MAINTENANCE_PASS;
        $disable = CliCommands::MAINTENANCE_DISABLE;

        return <<<HELP
Command: {$this->getName()}

Description:
  Close the system to visitors by entering the manual maintenance window.
  Visitors see the maintenance screen immediately.

  Answered by the index agent (agent type hilos_index). Neighboring commands:
  {$pass} lets a person in by minting a one-time pass code;
  {$disable} lifts manual maintenance and opens the system to everyone again.

  Pass codes are stored only as hashes and printed exactly once when minted.
  On a cluster every master closes, and this command works from any node.
  Database restore uses its own protected-mode:* operator ladder instead.

Usage:
  php cli.php {$this->getName()}
HELP;
    }

    /**
     * Asks the index agent to enable manual maintenance and prints the outcome.
     *
     * @param array<string, mixed> $options Parsed options (unused)
     * @param list<string> $args Positional args (unused)
     * @return int Exit code (0 on success)
     */
    public function execute(array $options, array $args): int
    {
        try {
            $result = $this->sendCommand($this->getName(), []);
            if ($result->reply === null) {
                return $this->reportUnconfirmedProtectedModeCommand($result, $this->getName());
            }
        } catch (EnvException $e) {
            echo "Error: {$e->getMessage()}\n";

            return ExitCode::CONFIG_ERROR;
        }

        $reply = $result->reply;

        if (!$reply->isOk()) {
            return $this->printRefusal($reply);
        }

        $phase = (string)($reply->payload[ProtectedModeCommandConstants::FIELD_PHASE] ?? 'unknown');
        $pass = CliCommands::MAINTENANCE_PASS;
        $disable = CliCommands::MAINTENANCE_DISABLE;
        echo "Manual maintenance is on: visitors see the maintenance screen (phase: {$phase})\n";
        echo "Let someone in with {$pass}; open the system again with {$disable}.\n";

        return ExitCode::SUCCESS;
    }
}
