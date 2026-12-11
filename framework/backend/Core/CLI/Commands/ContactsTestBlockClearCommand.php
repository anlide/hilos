<?php

declare(strict_types=1);

namespace Hilos\Core\CLI\Commands;

use Hilos\Constants\CliCommands;
use Hilos\Constants\ExitCode;
use Hilos\Contacts\ContactsTestCommandConstants;
use Hilos\Contacts\DTO\ContactsTestBlockClearCommandData;
use Hilos\Core\CLI\Exception\CommandException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Environment\Exception\EnvException;
use JsonException;

/** Clear a contact block fixture and its contacts through the live contacts library (test-only). */
class ContactsTestBlockClearCommand extends AbstractCommandChannelTestCommand implements DatabaseFreeCommand
{
    public const array OPTIONS = ['title'];

    /** @return string Command name */
    public function getName(): string
    {
        return CliCommands::CONTACTS_TEST_BLOCK_CLEAR;
    }

    /** @return string One-line description */
    public function getDescription(): string
    {
        return 'Clear a contact block fixture and its contacts (test-only)';
    }

    /** @return string Terminal syntax and defaults */
    public function getHelp(): string
    {
        return <<<HELP
Command: test:contacts:block:clear <id> | --title=<title>

Description:
  Clear a contact block and its contacts by id or by exact title through the live contacts library.
  Idempotent when no matching block exists.
  Refuses on a production-like environment.
HELP;
    }

    /**
     * @param array<string, mixed> $options Declared clear options
     * @param list<string> $args Positional clear arguments
     * @return int Exit code
     * @throws CommandException When the command name is not test-only
     * @throws InvalidFormatException When the clear selector is invalid
     * @throws JsonException When the cleared block ids reply cannot be encoded
     */
    protected function run(array $options, array $args): int
    {
        $hasTitle = array_key_exists('title', $options);
        $title = $hasTitle ? $options['title'] : null;
        $id = $args[0] ?? null;

        $byId = !$hasTitle
            && count($args) === 1
            && is_string($id)
            && preg_match('/^[1-9][0-9]*$/D', $id) === 1
            && filter_var($id, FILTER_VALIDATE_INT) !== false;
        $byTitle = $hasTitle
            && count($args) === 0
            && is_string($title)
            && trim($title) !== '';

        if (!$byId && !$byTitle) {
            echo "Usage: test:contacts:block:clear <id> | --title=<title>\n";

            return ExitCode::INVALID_ARGUMENT;
        }

        $request = $byId
            ? new ContactsTestBlockClearCommandData(id: (int)$id)
            : new ContactsTestBlockClearCommandData(title: $title);

        try {
            $result = $this->sendCommand($this->getName(), $request->toArray());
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

        $deletedIds = $result->reply->payload[ContactsTestCommandConstants::FIELD_DELETED_IDS] ?? null;
        $validIds = is_array($deletedIds) && array_is_list($deletedIds);
        if ($validIds) {
            foreach ($deletedIds as $deletedId) {
                if (!is_int($deletedId) || $deletedId <= 0) {
                    $validIds = false;
                    break;
                }
            }
        }
        if (!$validIds) {
            echo "Command failed: the reply carries no deleted contact block ids\n";

            return ExitCode::ERROR;
        }

        echo json_encode([
            ContactsTestCommandConstants::FIELD_DELETED_IDS => $deletedIds,
        ], JSON_THROW_ON_ERROR) . "\n";

        return ExitCode::SUCCESS;
    }
}
