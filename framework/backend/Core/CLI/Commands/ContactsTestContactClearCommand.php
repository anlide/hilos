<?php

declare(strict_types=1);

namespace Hilos\Core\CLI\Commands;

use Hilos\Constants\CliCommands;
use Hilos\Constants\ExitCode;
use Hilos\Contacts\ContactsTestCommandConstants;
use Hilos\Contacts\DTO\ContactsTestContactClearCommandData;
use Hilos\Core\CLI\Exception\CommandException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Environment\Exception\EnvException;
use JsonException;

/** Clear a contact fixture through the live contacts library (test-only). */
class ContactsTestContactClearCommand extends AbstractCommandChannelTestCommand implements DatabaseFreeCommand
{
    public const array OPTIONS = [];

    /** @return string Command name */
    public function getName(): string
    {
        return CliCommands::CONTACTS_TEST_CONTACT_CLEAR;
    }

    /** @return string One-line description */
    public function getDescription(): string
    {
        return 'Clear a contact fixture (test-only)';
    }

    /** @return string Terminal syntax and defaults */
    public function getHelp(): string
    {
        return <<<HELP
Command: test:contacts:contact:clear <id>

Description:
  Clear a contact fixture by id through the live contacts library.
  Idempotent when the contact does not exist.
  Refuses on a production-like environment.
HELP;
    }

    /**
     * @param array<string, mixed> $options Parsed options (unused)
     * @param list<string> $args Positional clear arguments: one contact id
     * @return int Exit code
     * @throws CommandException When the command name is not test-only
     * @throws InvalidFormatException When the contact id is not positive
     * @throws JsonException When the cleared contact reply cannot be encoded
     */
    protected function run(array $options, array $args): int
    {
        $id = $args[0] ?? null;
        if (count($args) !== 1
            || !is_string($id)
            || preg_match('/^[1-9][0-9]*$/D', $id) !== 1
            || filter_var($id, FILTER_VALIDATE_INT) === false) {
            echo "Usage: test:contacts:contact:clear <id>\n";

            return ExitCode::INVALID_ARGUMENT;
        }

        $contactId = (int)$id;

        try {
            $result = $this->sendCommand(
                $this->getName(),
                new ContactsTestContactClearCommandData($contactId)->toArray(),
            );
        } catch (EnvException $failure) {
            echo "Error: {$failure->getMessage()}\n";

            return ExitCode::CONFIG_ERROR;
        }

        if ($result->reply === null) {
            return $this->printChannelFailure($result, $this->getName());
        }
        if (!$result->reply->isOk()) {
            return $this->printRefusal($result->reply);
        }

        $replyId = $result->reply->payload[ContactsTestCommandConstants::FIELD_ID] ?? null;
        $deleted = $result->reply->payload[ContactsTestCommandConstants::FIELD_DELETED] ?? null;
        if (!is_int($replyId) || $replyId !== $contactId || !is_bool($deleted)) {
            echo "Command failed: the reply carries no cleared contact result\n";

            return ExitCode::ERROR;
        }

        echo json_encode([
            ContactsTestCommandConstants::FIELD_ID => $replyId,
            ContactsTestCommandConstants::FIELD_DELETED => $deleted,
        ], JSON_THROW_ON_ERROR) . "\n";

        return ExitCode::SUCCESS;
    }
}
