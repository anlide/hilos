<?php

declare(strict_types=1);

namespace Hilos\Core\CLI\Commands;

use Hilos\Cluster\ClusterCommandConstants;
use Hilos\Cluster\Probe\ProbeHostedGate;
use Hilos\Constants\CliCommands;
use Hilos\Constants\ExitCode;
use Hilos\Core\CLI\Exception\CommandException;
use Hilos\Environment\Exception\EnvException;
use JsonException;

/** Controls the local peer server's hosted reader probe. */
final class ClusterTestHostedGateCommand extends AbstractCommandChannelTestCommand implements DatabaseFreeCommand
{
    private const string USAGE = 'Usage: php cli.php ' . CliCommands::CLUSTER_TEST_HOSTED_GATE . ' <arm|status|release|cancel> <nodeId> <token>';

    /** @return string Command name for CLI routing */
    public function getName(): string
    {
        return CliCommands::CLUSTER_TEST_HOSTED_GATE;
    }

    /** @return string One-line description for the help listing */
    public function getDescription(): string
    {
        return 'Hold hosted reader recovery from one peer session (test-only)';
    }

    /** @return string Usage and the meaning of the JSON freshness field */
    public function getHelp(): string
    {
        return self::USAGE . "\n\nStatus reports the live peer session and whether the hosted reader has a fresh copy.\n";
    }

    /**
     * @param array<string, mixed> $options Parsed options (unused)
     * @param list<string> $args Operation, source node and probe token
     * @return int CLI exit code
     * @throws CommandException When the command name does not carry the test-only prefix
     * @throws JsonException When the reply cannot be encoded to JSON
     */
    protected function run(array $options, array $args): int
    {
        if (count($args) !== 3) {
            return $this->printToStandardError(self::USAGE);
        }

        try {
            $result = $this->sendCommand(CliCommands::CLUSTER_TEST_HOSTED_GATE, [
                ProbeHostedGate::FIELD_OPERATION => $args[0],
                ClusterCommandConstants::FIELD_NODE_ID => $args[1],
                ProbeHostedGate::FIELD_TOKEN => $args[2],
            ]);
        } catch (EnvException $failure) {
            $this->printToStandardError($failure->getMessage());
            return ExitCode::CONFIG_ERROR;
        }

        if ($result->reply === null) {
            return $this->printChannelFailure($result, CliCommands::CLUSTER_TEST_HOSTED_GATE);
        }
        if (!$result->reply->isOk()) {
            return $this->printRefusal($result->reply);
        }

        echo json_encode($result->reply->payload, JSON_THROW_ON_ERROR) . "\n";

        return ExitCode::SUCCESS;
    }
}
