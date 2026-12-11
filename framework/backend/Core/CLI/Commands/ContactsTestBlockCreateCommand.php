<?php

declare(strict_types=1);

namespace Hilos\Core\CLI\Commands;

use Hilos\Constants\CliCommands;
use Hilos\Constants\ExitCode;
use Hilos\Contacts\ContactsTestCommandConstants;
use Hilos\Contacts\DTO\ContactsTestBlockCreateCommandData;
use Hilos\Core\CLI\Exception\CommandException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Environment\Exception\EnvException;
use JsonException;

/** Create a contact block fixture through the live contacts library (test-only). */
class ContactsTestBlockCreateCommand extends AbstractCommandChannelTestCommand implements DatabaseFreeCommand
{
    public const array OPTIONS = ['description', 'position'];

    /** @return string Command name */
    public function getName(): string
    {
        return CliCommands::CONTACTS_TEST_BLOCK_CREATE;
    }

    /** @return string One-line description */
    public function getDescription(): string
    {
        return 'Create a contact block fixture (test-only)';
    }

    /** @return string Terminal syntax and defaults */
    public function getHelp(): string
    {
        return <<<HELP
Command: test:contacts:block:create <title> [--description=<text>] [--position=<N>]

Description:
  Create a contact block through the live contacts library.
  When position is omitted, the block is placed after the current last block.
  Refuses on a production-like environment.
HELP;
    }

    /**
     * @param array<string, mixed> $options Declared creation options
     * @param list<string> $args Positional creation arguments
     * @return int Exit code
     * @throws CommandException When the command name is not test-only
     * @throws InvalidFormatException When the block position is not positive
     * @throws JsonException When the created block reply cannot be encoded
     */
    protected function run(array $options, array $args): int
    {
        $title = $args[0] ?? null;
        $hasDescription = array_key_exists('description', $options);
        $description = $hasDescription ? $options['description'] : null;
        $hasPosition = array_key_exists('position', $options);
        $position = $hasPosition ? $options['position'] : null;
        if (count($args) !== 1
            || !is_string($title) || trim($title) === ''
            || ($hasDescription && !is_string($description))
            || ($hasPosition && (!is_string($position)
                || preg_match('/^[1-9][0-9]*$/D', $position) !== 1
                || filter_var($position, FILTER_VALIDATE_INT) === false))) {
            echo "Usage: test:contacts:block:create <title> [--description=<text>] [--position=<N>]\n";

            return ExitCode::INVALID_ARGUMENT;
        }

        try {
            $result = $this->sendCommand(
                $this->getName(),
                new ContactsTestBlockCreateCommandData(
                    $title,
                    $hasDescription ? $description : null,
                    $hasPosition ? (int)$position : null,
                )->toArray(),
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

        $id = $result->reply->payload[ContactsTestCommandConstants::FIELD_ID] ?? null;
        $replyTitle = $result->reply->payload[ContactsTestCommandConstants::FIELD_TITLE] ?? null;
        $hasReplyDescription = array_key_exists(ContactsTestCommandConstants::FIELD_DESCRIPTION, $result->reply->payload);
        $replyDescription = $result->reply->payload[ContactsTestCommandConstants::FIELD_DESCRIPTION] ?? null;
        $replyPosition = $result->reply->payload[ContactsTestCommandConstants::FIELD_POSITION] ?? null;
        if (!is_int($id) || $id <= 0
            || !is_string($replyTitle)
            || !$hasReplyDescription
            || ($replyDescription !== null && !is_string($replyDescription))
            || !is_int($replyPosition) || $replyPosition < 1) {
            echo "Command failed: the reply carries no created contact block\n";

            return ExitCode::ERROR;
        }

        echo json_encode([
            ContactsTestCommandConstants::FIELD_ID => $id,
            ContactsTestCommandConstants::FIELD_TITLE => $replyTitle,
            ContactsTestCommandConstants::FIELD_DESCRIPTION => $replyDescription,
            ContactsTestCommandConstants::FIELD_POSITION => $replyPosition,
        ], JSON_THROW_ON_ERROR) . "\n";

        return ExitCode::SUCCESS;
    }
}
