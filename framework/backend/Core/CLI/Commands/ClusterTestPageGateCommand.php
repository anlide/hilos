<?php

declare(strict_types=1);

namespace Hilos\Core\CLI\Commands;

use Hilos\Cluster\Probe\ProbePageGate;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\ExitCode;
use Hilos\Core\CLI\Exception\CommandException;
use Hilos\Environment\Exception\EnvException;
use JsonException;

/** Controls the page probe on the master serving the test browser. */
class ClusterTestPageGateCommand extends AbstractCommandChannelTestCommand implements DatabaseFreeCommand
{
    private const string USAGE = 'Usage: php cli.php ' . CliCommands::CLUSTER_TEST_PAGE_GATE
        . ' arm <token> <sessionTokenHash> <page> <kind> <nodeId>'
        . "\n       php cli.php " . CliCommands::CLUSTER_TEST_PAGE_GATE . ' <status|release|cancel> <token>';

    private const int ARM_ARGUMENTS = 6;
    private const int CONTROL_ARGUMENTS = 2;

    /** @return string Command name for CLI routing */
    public function getName(): string
    {
        return CliCommands::CLUSTER_TEST_PAGE_GATE;
    }

    /** @return string One-line description for the help listing */
    public function getDescription(): string
    {
        return "Control one tab's remote page probe on the local master (test-only)";
    }

    /** @return string Usage and required kind for selecting a page attempt */
    public function getHelp(): string
    {
        return self::USAGE . "\n\nKind is page_subscribe or page_update_subscription. Successful operations print the phase as JSON.\n";
    }

    /**
     * @param array<string, mixed> $options Parsed options (unused)
     * @param list<string> $args Operation, token and arm coordinates
     * @return int CLI exit code
     * @throws CommandException When the command name does not carry the test-only prefix
     * @throws JsonException When the reply cannot be encoded to JSON
     */
    protected function run(array $options, array $args): int
    {
        $operation = $args[0] ?? null;
        $arm = $operation === ProbePageGate::ARM;
        if (count($args) !== ($arm ? self::ARM_ARGUMENTS : self::CONTROL_ARGUMENTS)
            || (!$arm && !in_array($operation, [ProbePageGate::STATUS, ProbePageGate::RELEASE, ProbePageGate::CANCEL], true))) {
            return $this->printToStandardError(self::USAGE);
        }

        $payload = [
            ProbePageGate::FIELD_OPERATION => $operation,
            ProbePageGate::FIELD_TOKEN => $args[1],
        ];
        if ($arm) {
            $payload += [
                ProbePageGate::FIELD_SESSION_TOKEN_HASH => $args[2],
                ProbePageGate::FIELD_PAGE => $args[3],
                ProbePageGate::FIELD_KIND => $args[4],
                CommandConstants::FIELD_NODE_ID => $args[5],
            ];
        }

        try {
            $result = $this->sendCommand(CliCommands::CLUSTER_TEST_PAGE_GATE, $payload);
        } catch (EnvException $failure) {
            $this->printToStandardError($failure->getMessage());
            return ExitCode::CONFIG_ERROR;
        }

        if ($result->reply === null) {
            return $this->printChannelFailure($result, CliCommands::CLUSTER_TEST_PAGE_GATE);
        }
        if (!$result->reply->isOk()) {
            return $this->printRefusal($result->reply);
        }

        echo json_encode($result->reply->payload, JSON_THROW_ON_ERROR) . "\n";

        return ExitCode::SUCCESS;
    }
}
