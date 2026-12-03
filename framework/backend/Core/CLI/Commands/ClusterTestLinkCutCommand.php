<?php

declare(strict_types=1);

namespace Hilos\Core\CLI\Commands;

use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\ExitCode;
use Hilos\Core\CLI\Exception\CommandException;
use Hilos\Environment\Exception\EnvException;
use JsonException;

/** Asks the local master to cut its working link to one peer for a transport failure drill. */
class ClusterTestLinkCutCommand extends AbstractCommandChannelTestCommand implements DatabaseFreeCommand
{
    /** @return string Command name for CLI routing */
    public function getName(): string
    {
        return CliCommands::CLUSTER_TEST_LINK_CUT;
    }

    /** @return string One-line description for the help listing */
    public function getDescription(): string
    {
        return 'Cut the working link to one peer node (test-only)';
    }

    /** @return string Help text for the link cut command */
    public function getHelp(): string
    {
        return <<<HELP
Usage: php cli.php test:cluster:link:cut <node>

Cut this node's working link to the named peer as a transport failure would.
A successful JSON reply identifies the peer and session whose link closure
has been scheduled. Check the outcome with test:cluster:inspect.
Refuses on a production-like environment.
HELP;
    }

    /**
     * Asks the master to schedule the link cut and prints its reply payload as JSON.
     *
     * @param array<string, mixed> $options Parsed options (unused)
     * @param list<string> $args Positional args containing the peer node id
     * @return int Exit code (0 on success)
     * @throws CommandException When the command name does not carry the test-only prefix
     * @throws JsonException When the reply payload cannot be encoded to JSON
     */
    protected function run(array $options, array $args): int
    {
        $nodeId = $args[0] ?? null;
        if ($nodeId === null || $nodeId === '') {
            echo "Error: the node argument is required\n";
            return ExitCode::ERROR;
        }

        try {
            $result = $this->sendCommand(CliCommands::CLUSTER_TEST_LINK_CUT, [
                CommandConstants::FIELD_NODE_ID => $nodeId,
            ]);
        } catch (EnvException $e) {
            echo "Error: {$e->getMessage()}\n";
            return ExitCode::CONFIG_ERROR;
        }

        if ($result->reply === null) {
            return $this->printChannelFailure($result, CliCommands::CLUSTER_TEST_LINK_CUT);
        }

        $reply = $result->reply;
        if (!$reply->isOk()) {
            return $this->printRefusal($reply);
        }

        echo json_encode($reply->payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";

        return ExitCode::SUCCESS;
    }
}
