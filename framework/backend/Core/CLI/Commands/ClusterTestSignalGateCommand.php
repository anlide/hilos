<?php

declare(strict_types=1);

namespace Hilos\Core\CLI\Commands;

use Hilos\Cluster\Probe\DTO\ProbePingSignalData;
use Hilos\Cluster\Probe\ProbeSignalGate;
use Hilos\Constants\CliCommands;
use Hilos\Constants\ExitCode;
use Hilos\Core\CLI\Exception\CommandException;
use Hilos\Environment\Exception\EnvException;
use JsonException;

/** Controls the local peer server's one pending probe ping. */
final class ClusterTestSignalGateCommand extends AbstractCommandChannelTestCommand implements DatabaseFreeCommand
{
    private const string USAGE = 'Usage: php cli.php ' . CliCommands::CLUSTER_TEST_SIGNAL_GATE . ' <arm|status|release|cancel> <token>';

    /** @return string Command name for CLI routing */
    public function getName(): string
    {
        return CliCommands::CLUSTER_TEST_SIGNAL_GATE;
    }

    /** @return string One-line description for the help listing */
    public function getDescription(): string
    {
        return 'Hold one resolved probe ping before peer admission (test-only)';
    }

    /** @return string Usage and effect of releasing the probe */
    public function getHelp(): string
    {
        return self::USAGE . "\n\nRelease submits the held ping to the peer transport and returns the selected session id as JSON.\n";
    }

    /**
     * @param array<string, mixed> $options Parsed options (unused)
     * @param list<string> $args Operation and probe token
     * @return int CLI exit code
     * @throws CommandException When the command name does not carry the test-only prefix
     * @throws JsonException When the reply cannot be encoded to JSON
     */
    protected function run(array $options, array $args): int
    {
        if (count($args) !== 2) {
            return $this->printToStandardError(self::USAGE);
        }

        try {
            $result = $this->sendCommand(CliCommands::CLUSTER_TEST_SIGNAL_GATE, [
                ProbeSignalGate::FIELD_OPERATION => $args[0],
                ProbePingSignalData::token => $args[1],
            ]);
        } catch (EnvException $failure) {
            $this->printToStandardError($failure->getMessage());
            return ExitCode::CONFIG_ERROR;
        }

        if ($result->reply === null) {
            return $this->printChannelFailure($result, CliCommands::CLUSTER_TEST_SIGNAL_GATE);
        }
        if (!$result->reply->isOk()) {
            return $this->printRefusal($result->reply);
        }

        echo json_encode($result->reply->payload, JSON_THROW_ON_ERROR) . "\n";

        return ExitCode::SUCCESS;
    }
}
