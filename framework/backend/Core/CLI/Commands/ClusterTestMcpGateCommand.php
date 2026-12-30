<?php

declare(strict_types=1);

namespace Hilos\Core\CLI\Commands;

use Hilos\Cluster\Probe\ProbeMcpGate;
use Hilos\Constants\CliCommands;
use Hilos\Constants\ExitCode;
use Hilos\Core\CLI\Exception\CommandException;
use Hilos\Environment\Exception\EnvException;
use JsonException;

/** Controls the local peer server's one pending Site MCP read reply. */
final class ClusterTestMcpGateCommand extends AbstractCommandChannelTestCommand implements DatabaseFreeCommand
{
    private const string USAGE = 'Usage: php cli.php ' . CliCommands::CLUSTER_TEST_MCP_GATE . ' <arm|status|release|cancel> <token> [target]';

    /** @return string Command name for CLI routing */
    public function getName(): string
    {
        return CliCommands::CLUSTER_TEST_MCP_GATE;
    }

    /** @return string One-line description for the help listing */
    public function getDescription(): string
    {
        return 'Hold one Site MCP read reply before peer admission (test-only)';
    }

    /** @return string Usage and the meaning of the target argument */
    public function getHelp(): string
    {
        return self::USAGE . "\n\nSupply a declared application Site read operation as target when arming the gate.\n";
    }

    /**
     * @param array<string, mixed> $options Parsed options (unused)
     * @param list<string> $args Operation, token and target on arm
     * @return int CLI exit code
     * @throws CommandException When the command name does not carry the test-only prefix
     * @throws JsonException When the reply cannot be encoded to JSON
     */
    protected function run(array $options, array $args): int
    {
        $requiredArgs = ($args[0] ?? null) === ProbeMcpGate::ARM ? 3 : 2;
        if (count($args) !== $requiredArgs) {
            return $this->printToStandardError(self::USAGE);
        }
        $payload = [
            ProbeMcpGate::FIELD_OPERATION => $args[0],
            ProbeMcpGate::FIELD_TOKEN => $args[1],
        ];
        if ($args[0] === ProbeMcpGate::ARM) {
            $payload[ProbeMcpGate::FIELD_TARGET] = $args[2];
        }

        try {
            $result = $this->sendCommand(CliCommands::CLUSTER_TEST_MCP_GATE, $payload);
        } catch (EnvException $failure) {
            $this->printToStandardError($failure->getMessage());
            return ExitCode::CONFIG_ERROR;
        }

        if ($result->reply === null) {
            return $this->printChannelFailure($result, CliCommands::CLUSTER_TEST_MCP_GATE);
        }
        if (!$result->reply->isOk()) {
            return $this->printRefusal($result->reply);
        }

        echo json_encode($result->reply->payload, JSON_THROW_ON_ERROR) . "\n";

        return ExitCode::SUCCESS;
    }
}
