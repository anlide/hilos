<?php

declare(strict_types=1);

namespace Hilos\Core\CLI\Commands;

use Hilos\Cluster\Probe\DTO\ProbePingSignalData;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\ExitCode;
use Hilos\Core\CLI\Exception\CommandException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Environment\Exception\EnvException;

/** Asks the local node's sender probe to queue a ping. */
class ClusterTestSignalSendCommand extends AbstractCommandChannelTestCommand implements DatabaseFreeCommand
{
    private const string USAGE = 'Usage: php cli.php ' . CliCommands::CLUSTER_TEST_SIGNAL_SEND . ' <index> <token> [holdMs]';

    /** @return string Command name for CLI routing */
    public function getName(): string
    {
        return CliCommands::CLUSTER_TEST_SIGNAL_SEND;
    }

    /** @return string One-line description for the help listing */
    public function getDescription(): string
    {
        return 'Send the probe ping from this node to a numbered addressee (test-only)';
    }

    /** @return string Usage and the meaning of the reply */
    public function getHelp(): string
    {
        return self::USAGE . "\n\n"
            . "holdMs defaults to 0. The command reports when the ping is queued.\n"
            . 'The sender probe logs the delivery outcome.';
    }

    /**
     * @param array<string, mixed> $options Parsed options (unused)
     * @param list<string> $args Addressee index, correlation token and optional hold time in milliseconds
     * @return int Exit code for queuing the ping
     * @throws CommandException When the command name does not carry the test-only prefix
     */
    protected function run(array $options, array $args): int
    {
        if (!isset($args[0], $args[1]) || $args[0] === '' || count($args) > 3) {
            return $this->printToStandardError(self::USAGE);
        }

        $holdMs = isset($args[2]) ? filter_var($args[2], FILTER_VALIDATE_INT) : 0;
        if ($holdMs === false) {
            return $this->printToStandardError('Error: holdMs must be an integer');
        }

        try {
            $ping = new ProbePingSignalData($args[0], $args[1], $holdMs);
            $result = $this->sendCommand(CliCommands::CLUSTER_TEST_SIGNAL_SEND, $ping->toArray());
        } catch (InvalidFormatException $exception) {
            return $this->printToStandardError("Error: {$exception->getMessage()}");
        } catch (EnvException $exception) {
            $this->writeToStandardError("Error: {$exception->getMessage()}");
            return ExitCode::CONFIG_ERROR;
        }

        $reply = $result->reply;
        if ($reply === null) {
            return $this->printChannelFailure($result, CliCommands::CLUSTER_TEST_SIGNAL_SEND);
        }
        if (!$reply->isOk()) {
            return $this->printRefusal($reply);
        }

        echo (string)$reply->payload[CommandConstants::FIELD_MESSAGE] . "\n";

        return ExitCode::SUCCESS;
    }
}
